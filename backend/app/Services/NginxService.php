<?php

namespace App\Services;

use App\Models\Application;
use App\Models\Domain;
use App\Models\Server;
use App\Rules\DomainName;
use App\Support\RemoteSudo;
use Illuminate\Support\Str;
use RuntimeException;

class NginxService
{
    /**
     * Canonical webroot every template serves ACME challenges from and
     * certbot writes them to. A fixed path works for all app types; document
     * roots do not (Node.js proxies everything to the app process).
     */
    public const ACME_WEBROOT = '/var/www/letsencrypt';

    public function __construct(
        private SSHService $sshService,
        private PhpFpmPoolService $phpFpmPoolService,
    ) {}

    public function generateConfig(Application $app): string
    {
        return match ($app->type) {
            'laravel' => $this->laravelTemplate($app),
            'nodejs' => $this->nodejsTemplate($app),
            'static' => $this->staticTemplate($app),
            default => throw new RuntimeException("Unknown application type: {$app->type}"),
        };
    }

    /**
     * Immutable config file name for an application. Never derived from the
     * domain: domains are mutable, and a renamed primary domain used to leave
     * the old file enabled (serving stale config) forever.
     */
    public function configName(Application $app): string
    {
        return "shipyard-app-{$app->id}";
    }

    /**
     * Config file names this app may have been deployed under before the
     * app-id naming convention (its domain names), plus any extra names the
     * caller knows about (e.g. a just-renamed domain).
     *
     * These names become file paths in an rm run as root, and rows saved
     * before domains were validated can hold anything, so names that are not
     * hostnames are dropped, and so are names that belong to another app.
     *
     * @param  array<int, string>  $extraNames
     * @return array<int, string>
     */
    private function legacyConfigNames(Application $app, array $extraNames = []): array
    {
        $names = array_merge($app->allDomainNames(), [$app->domain], $extraNames);
        $names = array_unique(array_filter($names, fn ($name) => is_string($name) && DomainName::isServerName($name)));

        // Unscoped: the other app may belong to another organization.
        $takenDomains = Domain::withoutGlobalScopes()
            ->where('application_id', '!=', $app->id)
            ->whereIn('domain', $names)
            ->pluck('domain');
        $takenApplications = Application::withoutGlobalScopes()
            ->where('server_id', $app->server_id)
            ->whereKeyNot($app->id)
            ->whereIn('domain', $names)
            ->pluck('domain');
        $taken = $takenDomains->merge($takenApplications)->map(fn ($name) => strtolower($name))->all();

        return array_values(array_filter($names, fn ($name) => ! in_array(strtolower($name), $taken, true)));
    }

    /**
     * Remove config files deployed under the given legacy (domain-based)
     * names. A file goes only if its own server_name lists that name, as every
     * ShipYard template did; a file that merely shares the name is not ours.
     * Assumes an open SSH connection; does not reload nginx.
     *
     * @param  array<int, string>  $names
     */
    private function removeLegacyConfigs(Server $server, array $names): void
    {
        foreach ($names as $name) {
            $enabled = escapeshellarg("/etc/nginx/sites-enabled/{$name}");
            $available = escapeshellarg("/etc/nginx/sites-available/{$name}");

            $pattern = escapeshellarg(
                '^[[:space:]]*server_name[[:space:]]([^;#]*[[:space:]])?'.str_replace(['.', '*'], ['\\.', '\\*'], $name).'[[:space:];]'
            );
            $ours = $this->sshService->execute(RemoteSudo::wrap($server, "grep -qsiE -e {$pattern} {$enabled} {$available}"));

            if ($ours['success']) {
                $this->sshService->execute(RemoteSudo::wrap($server, "rm -f {$enabled} {$available}"));
            }
        }
    }

    /**
     * Write a config file into /etc/nginx. SFTP writes run as the SSH user
     * and cannot create files there for non-root users, so the content is
     * staged in /tmp and moved into place as root. Assumes an open SSH
     * connection.
     */
    private function uploadConfig(Server $server, string $content, string $destination): void
    {
        $temp = '/tmp/shipyard-nginx-'.Str::random(16);

        try {
            if (! $this->sshService->uploadContent($content, $temp)) {
                throw new RuntimeException('The Nginx config could not be uploaded to the server.');
            }

            // Readable before it takes the place of the current one
            $this->mustRun($server, "chmod 644 {$temp}", 'The permissions of the Nginx config could not be set');
            $this->mustRun($server, "mv -f {$temp} {$destination}", 'The Nginx config could not be moved into place');
        } catch (RuntimeException $e) {
            $this->sshService->execute("rm -f {$temp}");

            throw $e;
        }
    }

    /**
     * @param  array<int, string>  $extraLegacyNames  domain-based config names
     *                                                to clean up besides the app's current domains
     */
    public function deploy(Application $app, array $extraLegacyNames = []): bool
    {
        // Pessimistic: a worker killed halfway must not leave "published"
        $this->recordStatus($app, Application::NGINX_FAILED);

        $this->publish(
            $app,
            $this->generateConfig($app),
            // Clean up files deployed under the old domain-based naming so
            // they stop serving (stale server_name, stale cert paths). Only
            // after a successful test, so a failed deploy leaves the
            // previously serving files untouched, and before the reload so
            // one reload covers both changes.
            fn () => $this->removeLegacyConfigs($app->server, $this->legacyConfigNames($app, $extraLegacyNames)),
        );

        $this->recordStatus($app, Application::NGINX_PUBLISHED);

        return true;
    }

    public function remove(Application $app): bool
    {
        $server = $app->server;
        $configName = $this->configName($app);
        $configPath = "/etc/nginx/sites-available/{$configName}";
        $enabledPath = "/etc/nginx/sites-enabled/{$configName}";

        $this->sshService->connect($server);

        $removed = $this->sshService->execute(RemoteSudo::wrap($server, "rm -f {$enabledPath} {$configPath}"));
        if (! $removed['success']) {
            $this->sshService->disconnect();
            throw new RuntimeException('The Nginx config could not be removed: '.trim($removed['output']));
        }

        // Also remove files deployed under the old domain-based naming so a
        // deleted app cannot keep serving through an orphaned config.
        $this->removeLegacyConfigs($server, $this->legacyConfigNames($app));

        // Removing this app's files cannot break the config, but another
        // site's config may already be broken; reloading then would take
        // every site down. Test first and surface the problem instead.
        $test = $this->sshService->execute(RemoteSudo::wrap($server, 'nginx -t 2>&1'));
        if (! $test['success']) {
            $this->sshService->disconnect();
            throw new RuntimeException("Nginx config test failed after removing the app config, reload skipped: {$test['output']}");
        }

        $result = $this->sshService->execute(RemoteSudo::wrap($server, 'systemctl reload nginx'));

        $this->sshService->disconnect();

        return $result['success'];
    }

    /**
     * Get the current nginx configuration content from the server.
     */
    public function getConfigContent(Application $app): string
    {
        $configPath = "/etc/nginx/sites-available/{$this->configName($app)}";

        $this->sshService->connect($app->server);

        $result = $this->sshService->execute("cat {$configPath} 2>/dev/null");

        $this->sshService->disconnect();

        if (! $result['success'] || empty($result['output'])) {
            // Return a generated config if no config file exists
            return $this->generateConfig($app);
        }

        return $result['output'];
    }

    /**
     * Update nginx configuration with custom content.
     */
    public function updateConfigContent(Application $app, string $content): bool
    {
        // A refused edit is reported to the person making it and leaves the
        // status alone: publishing the generated config again, which is what
        // a failed status asks for, would discard earlier manual changes.
        $this->publish($app, $content);
        $this->recordStatus($app, Application::NGINX_PUBLISHED);

        return true;
    }

    /**
     * Put a config in place and confirm every step. On failure the previous
     * config is put back and an exception says what went wrong; publishing
     * again is always safe.
     *
     * @param  (\Closure(): void)|null  $afterTest
     */
    private function publish(Application $app, string $config, ?\Closure $afterTest = null): void
    {
        $this->ensureFpmPool($app);

        try {
            $this->sshService->connect($app->server);
            $this->replaceConfig($app, $config, $afterTest);
        } finally {
            $this->sshService->disconnect();
        }
    }

    private function replaceConfig(Application $app, string $config, ?\Closure $afterTest): void
    {
        $server = $app->server;
        $configName = $this->configName($app);
        $configPath = "/etc/nginx/sites-available/{$configName}";
        $enabledPath = "/etc/nginx/sites-enabled/{$configName}";

        // Snapshot the current config so a failure can put it back. Leaving a
        // broken config enabled would make every later nginx -t on this
        // server fail and break nginx restarts for all sites.
        $existing = $this->sshService->execute("cat {$configPath} 2>/dev/null");
        if ($existing['exit_code'] < 0) {
            throw new RuntimeException('The current Nginx config could not be read, so nothing was changed.');
        }
        $previousConfig = ($existing['success'] && ! empty($existing['output'])) ? $existing['output'] : null;

        try {
            $this->uploadConfig($server, $config, $configPath);
            $this->mustRun($server, "ln -sf {$configPath} {$enabledPath}", 'The Nginx config could not be enabled');
            $this->mustRun($server, 'nginx -t 2>&1', 'Nginx config test failed');
        } catch (RuntimeException $e) {
            $this->restoreConfig($server, $previousConfig, $configPath, $enabledPath, $e);

            throw $e;
        }

        if ($afterTest) {
            $afterTest();
        }

        try {
            $this->mustRun($server, 'systemctl reload nginx', 'Nginx could not be reloaded');
        } catch (RuntimeException $e) {
            // Nginx still serves what it had in memory. Keep the files equal
            // to that; a first config passed the test and has nothing to go
            // back to, so it stays for the next attempt.
            if ($previousConfig !== null) {
                $this->restoreConfig($server, $previousConfig, $configPath, $enabledPath, $e);
            }

            throw $e;
        }
    }

    private function restoreConfig(Server $server, ?string $previousConfig, string $configPath, string $enabledPath, RuntimeException $cause): void
    {
        try {
            if ($previousConfig !== null) {
                $this->uploadConfig($server, $previousConfig, $configPath);
            } else {
                // No previous config: remove the broken one entirely
                $this->mustRun($server, "rm -f {$enabledPath} {$configPath}", 'The new Nginx config could not be removed');
            }
        } catch (\Throwable $e) {
            throw new RuntimeException("{$cause->getMessage()} The previous configuration could not be restored either: {$e->getMessage()}", 0, $cause);
        }
    }

    private function mustRun(Server $server, string $command, string $failure): void
    {
        $result = $this->sshService->execute(RemoteSudo::wrap($server, $command));

        if (! $result['success']) {
            throw new RuntimeException(rtrim("{$failure}: ".trim($result['output']), ': '));
        }
    }

    /** Whether the served config matches the settings of the application. */
    private function recordStatus(Application $app, string $status): void
    {
        $app->forceFill(['nginx_status' => $status])->saveQuietly();
    }

    /**
     * Get server_name directive value with all domains.
     */
    private function getServerNames(Application $app): string
    {
        $domains = $app->allDomainNames();
        if (empty($domains)) {
            return $app->domain;
        }

        return implode(' ', $domains);
    }

    /**
     * Get all SSL-enabled domains.
     */
    private function getSslDomains(Application $app): array
    {
        return $app->domains()
            ->where('ssl_enabled', true)
            ->get()
            ->all();
    }

    /**
     * Get domain names that do NOT have SSL enabled.
     */
    private function getNonSslDomainNames(Application $app): array
    {
        $nonSslDomains = $app->domains()
            ->where('ssl_enabled', false)
            ->pluck('domain')
            ->toArray();

        // Include legacy app domain if no domains exist
        if (empty($nonSslDomains) && $app->domains()->count() === 0 && $app->domain) {
            $nonSslDomains[] = $app->domain;
        }

        return $nonSslDomains;
    }

    /**
     * Laravel vhosts on provisioned servers reference the ShipYard pool
     * socket, so the pool must exist before any config referencing it is
     * written. Idempotent. Owns its own SSH session on its own SSHService
     * instance (see PhpFpmPoolService); SSHService is transient, so this
     * does not depend on session sharing, but calling it before this
     * service opens its own connection is kept as the convention for
     * hygiene.
     */
    private function ensureFpmPool(Application $app): void
    {
        if ($this->usesShipyardPool($app)) {
            $this->phpFpmPoolService->ensurePool($app->server, $app->getPhpVersion());
        }
    }

    private function usesShipyardPool(Application $app): bool
    {
        return $app->type === 'laravel' && $app->server?->deploy_user !== null;
    }

    /**
     * Servers with a deploy user serve PHP through the ShipYard managed
     * pool (owned by that user); legacy servers keep the distro default
     * pool socket. Decided per server so one server never mixes layouts.
     *
     * Only reachable from laravelTemplate() (non-laravel templates never
     * call it), so this check and usesShipyardPool()'s `type === 'laravel'`
     * check cannot observably drift even though this one omits the type
     * guard.
     */
    private function phpSocketPath(Application $app): string
    {
        $version = $app->getPhpVersion();

        if ($app->server?->deploy_user !== null) {
            return PhpFpmPoolService::socketPath($version);
        }

        return "/var/run/php/php{$version}-fpm.sock";
    }

    private function laravelTemplate(Application $app): string
    {
        $serverName = $this->getServerNames($app);
        $root = $app->getDocumentRoot();
        $phpSocket = 'unix:'.$this->phpSocketPath($app);
        $acme = $this->acmeLocationBlock();

        // SSL blocks are emitted per SSL-enabled Domain row only. The legacy
        // app-level ssl_enabled flag without such a row used to produce an
        // invalid config (empty server_name, no 443 block).
        $sslDomains = $this->getSslDomains($app);

        if (! empty($sslDomains)) {
            $nonSslDomains = $this->getNonSslDomainNames($app);

            $blocks = [];

            // Port 80 block: redirect SSL domains, serve non-SSL domains
            $blocks[] = <<<NGINX
server {
    listen 80;
    listen [::]:80;
    server_name {$serverName};
    root {$root};

    # Allow Let's Encrypt ACME challenge
    {$acme}

    location / {
        return 301 https://\$host\$request_uri;
    }
}
NGINX;

            // If there are non-SSL domains, add a separate port 80 block that serves them
            if (! empty($nonSslDomains)) {
                $nonSslServerName = implode(' ', $nonSslDomains);
                $blocks[0] = <<<NGINX
server {
    listen 80;
    listen [::]:80;
    server_name {$nonSslServerName};
    root {$root};

    # Allow Let's Encrypt ACME challenge
    {$acme}

    add_header X-Frame-Options "SAMEORIGIN";
    add_header X-Content-Type-Options "nosniff";

    index index.php;

    charset utf-8;

    location / {
        try_files \$uri \$uri/ /index.php?\$query_string;
    }

    location = /favicon.ico { access_log off; log_not_found off; }
    location = /robots.txt  { access_log off; log_not_found off; }

    error_page 404 /index.php;

    location ~ \.php$ {
        fastcgi_pass {$phpSocket};
        fastcgi_param SCRIPT_FILENAME \$realpath_root\$fastcgi_script_name;
        include fastcgi_params;
    }

    location ~ /\.(?!well-known).* {
        deny all;
    }
}
NGINX;

                // Redirect block for SSL domains only
                $sslDomainNames = implode(' ', array_map(fn ($d) => $d->domain, $sslDomains));
                $blocks[] = <<<NGINX
server {
    listen 80;
    listen [::]:80;
    server_name {$sslDomainNames};
    root {$root};

    # Allow Let's Encrypt ACME challenge
    {$acme}

    location / {
        return 301 https://\$host\$request_uri;
    }
}
NGINX;
            }

            // One port 443 block per SSL domain
            foreach ($sslDomains as $sslDomain) {
                $ssl = $this->sslBlockForDomain($sslDomain);
                $blocks[] = <<<NGINX
server {
    listen 443 ssl http2;
    listen [::]:443 ssl http2;
    server_name {$sslDomain->domain};
    root {$root};

    {$ssl}

    # ACME challenges over HTTPS too: behind a proxy that forces HTTPS
    # (Cloudflare "Always Use HTTPS"), renewal requests arrive here.
    {$acme}

    add_header X-Frame-Options "SAMEORIGIN";
    add_header X-Content-Type-Options "nosniff";

    index index.php;

    charset utf-8;

    location / {
        try_files \$uri \$uri/ /index.php?\$query_string;
    }

    location = /favicon.ico { access_log off; log_not_found off; }
    location = /robots.txt  { access_log off; log_not_found off; }

    error_page 404 /index.php;

    location ~ \.php$ {
        fastcgi_pass {$phpSocket};
        fastcgi_param SCRIPT_FILENAME \$realpath_root\$fastcgi_script_name;
        include fastcgi_params;
    }

    location ~ /\.(?!well-known).* {
        deny all;
    }
}
NGINX;
            }

            return implode("\n\n", $blocks);
        }

        return <<<NGINX
server {
    listen 80;
    listen [::]:80;
    server_name {$serverName};
    root {$root};

    # Allow Let's Encrypt ACME challenge
    {$acme}

    add_header X-Frame-Options "SAMEORIGIN";
    add_header X-Content-Type-Options "nosniff";

    index index.php;

    charset utf-8;

    location / {
        try_files \$uri \$uri/ /index.php?\$query_string;
    }

    location = /favicon.ico { access_log off; log_not_found off; }
    location = /robots.txt  { access_log off; log_not_found off; }

    error_page 404 /index.php;

    location ~ \.php$ {
        fastcgi_pass {$phpSocket};
        fastcgi_param SCRIPT_FILENAME \$realpath_root\$fastcgi_script_name;
        include fastcgi_params;
    }

    location ~ /\.(?!well-known).* {
        deny all;
    }
}
NGINX;
    }

    private function nodejsTemplate(Application $app): string
    {
        $serverName = $this->getServerNames($app);
        $port = $app->getPort();
        $acme = $this->acmeLocationBlock();

        // See laravelTemplate: SSL blocks only for SSL-enabled Domain rows.
        $sslDomains = $this->getSslDomains($app);

        if (! empty($sslDomains)) {
            $nonSslDomains = $this->getNonSslDomainNames($app);

            $blocks = [];

            // Port 80: redirect all to HTTPS
            $blocks[] = <<<NGINX
server {
    listen 80;
    listen [::]:80;
    server_name {$serverName};

    # Allow Let's Encrypt ACME challenge
    {$acme}

    location / {
        return 301 https://\$host\$request_uri;
    }
}
NGINX;

            // If there are non-SSL domains, serve them on port 80 instead of redirecting
            if (! empty($nonSslDomains)) {
                $nonSslServerName = implode(' ', $nonSslDomains);
                $blocks[0] = <<<NGINX
server {
    listen 80;
    listen [::]:80;
    server_name {$nonSslServerName};

    # Allow Let's Encrypt ACME challenge
    {$acme}

    location / {
        proxy_pass http://localhost:{$port};
        proxy_http_version 1.1;
        proxy_set_header Upgrade \$http_upgrade;
        proxy_set_header Connection 'upgrade';
        proxy_set_header Host \$host;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto \$scheme;
        proxy_cache_bypass \$http_upgrade;
    }
}
NGINX;

                $sslDomainNames = implode(' ', array_map(fn ($d) => $d->domain, $sslDomains));
                $blocks[] = <<<NGINX
server {
    listen 80;
    listen [::]:80;
    server_name {$sslDomainNames};

    # Allow Let's Encrypt ACME challenge
    {$acme}

    location / {
        return 301 https://\$host\$request_uri;
    }
}
NGINX;
            }

            // One port 443 block per SSL domain
            foreach ($sslDomains as $sslDomain) {
                $ssl = $this->sslBlockForDomain($sslDomain);
                $blocks[] = <<<NGINX
server {
    listen 443 ssl http2;
    listen [::]:443 ssl http2;
    server_name {$sslDomain->domain};

    {$ssl}

    # ACME challenges over HTTPS too: behind a proxy that forces HTTPS
    # (Cloudflare "Always Use HTTPS"), renewal requests arrive here.
    {$acme}

    location / {
        proxy_pass http://localhost:{$port};
        proxy_http_version 1.1;
        proxy_set_header Upgrade \$http_upgrade;
        proxy_set_header Connection 'upgrade';
        proxy_set_header Host \$host;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto \$scheme;
        proxy_cache_bypass \$http_upgrade;
    }
}
NGINX;
            }

            return implode("\n\n", $blocks);
        }

        return <<<NGINX
server {
    listen 80;
    listen [::]:80;
    server_name {$serverName};

    # Allow Let's Encrypt ACME challenge
    {$acme}

    location / {
        proxy_pass http://localhost:{$port};
        proxy_http_version 1.1;
        proxy_set_header Upgrade \$http_upgrade;
        proxy_set_header Connection 'upgrade';
        proxy_set_header Host \$host;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto \$scheme;
        proxy_cache_bypass \$http_upgrade;
    }
}
NGINX;
    }

    private function staticTemplate(Application $app): string
    {
        $serverName = $this->getServerNames($app);
        $root = $app->getDocumentRoot();
        $acme = $this->acmeLocationBlock();

        // See laravelTemplate: SSL blocks only for SSL-enabled Domain rows.
        $sslDomains = $this->getSslDomains($app);

        if (! empty($sslDomains)) {
            $nonSslDomains = $this->getNonSslDomainNames($app);

            $blocks = [];

            // Port 80: redirect all to HTTPS
            $blocks[] = <<<NGINX
server {
    listen 80;
    listen [::]:80;
    server_name {$serverName};
    root {$root};

    # Allow Let's Encrypt ACME challenge
    {$acme}

    location / {
        return 301 https://\$host\$request_uri;
    }
}
NGINX;

            // If there are non-SSL domains, serve them on port 80 instead of redirecting
            if (! empty($nonSslDomains)) {
                $nonSslServerName = implode(' ', $nonSslDomains);
                $blocks[0] = <<<NGINX
server {
    listen 80;
    listen [::]:80;
    server_name {$nonSslServerName};
    root {$root};

    # Allow Let's Encrypt ACME challenge
    {$acme}

    index index.html;

    location / {
        try_files \$uri \$uri/ /index.html;
    }

    location ~* \.(js|css|png|jpg|jpeg|gif|ico|svg|woff|woff2|ttf|eot)$ {
        expires 1y;
        add_header Cache-Control "public, immutable";
    }

    # Deny access to dotfiles except .well-known
    location ~ /\.(?!well-known) {
        deny all;
    }
}
NGINX;

                $sslDomainNames = implode(' ', array_map(fn ($d) => $d->domain, $sslDomains));
                $blocks[] = <<<NGINX
server {
    listen 80;
    listen [::]:80;
    server_name {$sslDomainNames};
    root {$root};

    # Allow Let's Encrypt ACME challenge
    {$acme}

    location / {
        return 301 https://\$host\$request_uri;
    }
}
NGINX;
            }

            // One port 443 block per SSL domain
            foreach ($sslDomains as $sslDomain) {
                $ssl = $this->sslBlockForDomain($sslDomain);
                $blocks[] = <<<NGINX
server {
    listen 443 ssl http2;
    listen [::]:443 ssl http2;
    server_name {$sslDomain->domain};
    root {$root};

    {$ssl}

    # ACME challenges over HTTPS too: behind a proxy that forces HTTPS
    # (Cloudflare "Always Use HTTPS"), renewal requests arrive here.
    {$acme}

    index index.html;

    location / {
        try_files \$uri \$uri/ /index.html;
    }

    location ~* \.(js|css|png|jpg|jpeg|gif|ico|svg|woff|woff2|ttf|eot)$ {
        expires 1y;
        add_header Cache-Control "public, immutable";
    }

    # Deny access to dotfiles except .well-known
    location ~ /\.(?!well-known) {
        deny all;
    }
}
NGINX;
            }

            return implode("\n\n", $blocks);
        }

        return <<<NGINX
server {
    listen 80;
    listen [::]:80;
    server_name {$serverName};
    root {$root};

    # Allow Let's Encrypt ACME challenge
    {$acme}

    index index.html;

    location / {
        try_files \$uri \$uri/ /index.html;
    }

    location ~* \.(js|css|png|jpg|jpeg|gif|ico|svg|woff|woff2|ttf|eot)$ {
        expires 1y;
        add_header Cache-Control "public, immutable";
    }

    # Deny access to dotfiles except .well-known
    location ~ /\.(?!well-known) {
        deny all;
    }
}
NGINX;
    }

    /**
     * Location block serving ACME challenges from the canonical webroot.
     * `^~` keeps regex locations (like the dotfile deny rules) from
     * shadowing the challenge path. Rendered inside a server block, hence
     * the hardcoded indentation of the continuation lines.
     */
    private function acmeLocationBlock(): string
    {
        $webroot = self::ACME_WEBROOT;

        return "location ^~ /.well-known/acme-challenge/ {\n        root {$webroot};\n        allow all;\n    }";
    }

    private function sslBlockForDomain(Domain $domain): string
    {
        return <<<SSL
ssl_certificate /etc/letsencrypt/live/{$domain->domain}/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/{$domain->domain}/privkey.pem;
    ssl_session_timeout 1d;
    ssl_session_cache shared:SSL:50m;
    ssl_session_tickets off;
    ssl_protocols TLSv1.2 TLSv1.3;
    ssl_ciphers ECDHE-ECDSA-AES128-GCM-SHA256:ECDHE-RSA-AES128-GCM-SHA256:ECDHE-ECDSA-AES256-GCM-SHA384:ECDHE-RSA-AES256-GCM-SHA384;
    ssl_prefer_server_ciphers off;
SSL;
    }
}
