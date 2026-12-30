<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganizationThroughParent;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Application extends Model
{
    use BelongsToOrganizationThroughParent, HasFactory;

    /** Whether the server confirmed the last Nginx config sent to it. */
    public const NGINX_PUBLISHED = 'published';

    public const NGINX_FAILED = 'failed';

    protected static function organizationParentRelation(): string
    {
        return 'server';
    }

    protected $fillable = [
        'server_id',
        'git_provider_id',
        'name',
        'type',
        'node_version',
        'port',
        'php_version',
        'domain',
        'repository_url',
        'branch',
        'deploy_path',
        'build_command',
        'post_deploy_commands',
        'env_layout',
        'deploy_script',
        'ssl_enabled',
        'status',
        'webhook_secret',
        'deployment_strategy',
        'releases_to_keep',
        'shared_paths',
        'writable_paths',
    ];

    protected $hidden = [
        'webhook_secret',
        // Verbatim .env lines, which may hold commented-out or multi-line secrets
        'env_layout',
    ];

    protected function casts(): array
    {
        return [
            'post_deploy_commands' => 'array',
            'env_layout' => 'array',
            'ssl_enabled' => 'boolean',
            'shared_paths' => 'array',
            'writable_paths' => 'array',
            'releases_to_keep' => 'integer',
            'port' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Application $application) {
            if (empty($application->webhook_secret)) {
                $application->webhook_secret = Str::random(40);
            }

            // Auto-generate deploy path if not set
            if (empty($application->deploy_path)) {
                $application->deploy_path = self::generateDeployPath($application->name, $application->server);
            }

            // Don't set a default deploy script - use the dynamic default based on strategy
            // This allows the script to adapt if strategy changes
        });
    }

    public static function generateDeployPath(string $name, ?Server $server = null): string
    {
        $safeName = strtolower(preg_replace('/[^a-zA-Z0-9\-]/', '-', $name));
        $safeName = preg_replace('/-+/', '-', $safeName); // collapse multiple dashes
        $safeName = trim($safeName, '-');

        if ($safeName === '') {
            $safeName = 'app';
        }

        $base = $server?->default_deploy_base ?? Server::LEGACY_DEPLOY_BASE;

        return "{$base}/{$safeName}";
    }

    public static function getDefaultDeployScript(string $type, string $strategy = 'in_place'): string
    {
        if ($strategy === 'atomic') {
            return match ($type) {
                'laravel' => self::getAtomicLaravelScript(),
                'nodejs' => self::getAtomicNodejsScript(),
                'static' => self::getAtomicStaticScript(),
                default => "# Custom deployment script\ncd \$DEPLOY_PATH\n",
            };
        }

        return match ($type) {
            'laravel' => self::getDefaultLaravelScript(),
            'nodejs' => self::getDefaultNodejsScript(),
            'static' => self::getDefaultStaticScript(),
            default => "# Custom deployment script\ncd \$DEPLOY_PATH\n",
        };
    }

    private static function getDefaultLaravelScript(): string
    {
        return <<<'SCRIPT'
#!/bin/bash
set -e

# Source profile to ensure node/npm are in PATH (nvm, etc.)
export NVM_DIR="$HOME/.nvm"
[ -s "$NVM_DIR/nvm.sh" ] && \. "$NVM_DIR/nvm.sh"
[ -s "/usr/local/nvm/nvm.sh" ] && \. "/usr/local/nvm/nvm.sh"

cd $DEPLOY_PATH

# Pull latest changes
git pull origin $BRANCH

# Install PHP dependencies
composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader

# Install NPM dependencies and build assets (if needed)
if [ -f "package.json" ]; then
    npm install
    npm run build
fi

# Only the config cache is cleared before migrating. optimize:clear also runs
# cache:clear, which talks to the cache store, and with Laravel's default
# database driver the cache table does not exist until migrate has run.
php artisan config:clear

# Run migrations, then rebuild the caches
php artisan migrate --force
php artisan optimize
php artisan view:cache
php artisan event:cache

# Flush the application cache now that its store exists. Non-fatal: an
# unreachable cache store should not fail an otherwise good deployment.
php artisan cache:clear || true

# Set permissions for the PHP runtime user (deploy user on home-layout servers)
sudo chown -R $DEPLOY_OWNER:www-data storage bootstrap/cache 2>/dev/null || chown -R $DEPLOY_OWNER:www-data storage bootstrap/cache 2>/dev/null || true
sudo chmod -R 775 storage bootstrap/cache 2>/dev/null || chmod -R 775 storage bootstrap/cache

# Restart queue workers (if using)
php artisan queue:restart

echo "Deployment completed successfully!"
SCRIPT;
    }

    private static function getDefaultNodejsScript(): string
    {
        return <<<'SCRIPT'
#!/bin/bash
set -e

# Source profile to ensure node/npm are in PATH (nvm, etc.)
export NVM_DIR="$HOME/.nvm"
[ -s "$NVM_DIR/nvm.sh" ] && \. "$NVM_DIR/nvm.sh"
[ -s "/usr/local/nvm/nvm.sh" ] && \. "/usr/local/nvm/nvm.sh"

# Use specific Node.js version if specified
if [ -n "$NODE_VERSION" ]; then
    echo "Using Node.js version $NODE_VERSION..."
    nvm use $NODE_VERSION || nvm install $NODE_VERSION
fi

cd $DEPLOY_PATH

# Pull latest changes
git pull origin $BRANCH

# Install dependencies
npm install

# Build the application
npm run build

# Restart the application with PM2
pm2 restart $APP_NAME || pm2 start npm --name "$APP_NAME" -- start

echo "Deployment completed successfully!"
SCRIPT;
    }

    private static function getDefaultStaticScript(): string
    {
        return <<<'SCRIPT'
#!/bin/bash
set -e

# Source profile to ensure node/npm are in PATH (nvm, etc.)
export NVM_DIR="$HOME/.nvm"
[ -s "$NVM_DIR/nvm.sh" ] && \. "$NVM_DIR/nvm.sh"
[ -s "/usr/local/nvm/nvm.sh" ] && \. "/usr/local/nvm/nvm.sh"

# Use specific Node.js version if specified
if [ -n "$NODE_VERSION" ]; then
    echo "Using Node.js version $NODE_VERSION..."
    nvm use $NODE_VERSION || nvm install $NODE_VERSION
fi

cd $DEPLOY_PATH

# Pull latest changes
git pull origin $BRANCH

# Install dependencies and build (if needed)
if [ -f "package.json" ]; then
    echo "Installing dependencies..."
    npm install
    echo "Building project..."
    npm run build
fi

echo "Deployment completed successfully!"
SCRIPT;
    }

    /**
     * Atomic deployment script for Laravel.
     * No git pull needed - repository is already cloned into release directory.
     * Shared paths (storage, .env) are symlinked by AtomicDeploymentService.
     */
    private static function getAtomicLaravelScript(): string
    {
        return <<<'SCRIPT'
#!/bin/bash
set -e

# Source profile to ensure node/npm are in PATH (nvm, etc.)
export NVM_DIR="$HOME/.nvm"
[ -s "$NVM_DIR/nvm.sh" ] && \. "$NVM_DIR/nvm.sh"
[ -s "/usr/local/nvm/nvm.sh" ] && \. "/usr/local/nvm/nvm.sh"

cd $DEPLOY_PATH

# Install PHP dependencies
composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader

# Install NPM dependencies and build assets (if needed)
if [ -f "package.json" ]; then
    npm install
    npm run build
fi

# Create public/storage symlink (points to storage/app/public which is in shared)
php artisan storage:link --force

# Only the config cache is cleared before migrating. optimize:clear also runs
# cache:clear, which talks to the cache store, and with Laravel's default
# database driver the cache table does not exist until migrate has run.
php artisan config:clear

# Run migrations, then rebuild the caches
php artisan migrate --force
php artisan optimize
php artisan view:cache
php artisan event:cache

# Flush the application cache now that its store exists. Non-fatal: an
# unreachable cache store should not fail an otherwise good deployment.
php artisan cache:clear || true

# Restart queue workers (if using)
php artisan queue:restart

echo "Deployment completed successfully!"
SCRIPT;
    }

    /**
     * Atomic deployment script for Node.js.
     * No git pull needed - repository is already cloned into release directory.
     */
    private static function getAtomicNodejsScript(): string
    {
        return <<<'SCRIPT'
#!/bin/bash
set -e

# Source profile to ensure node/npm are in PATH (nvm, etc.)
export NVM_DIR="$HOME/.nvm"
[ -s "$NVM_DIR/nvm.sh" ] && \. "$NVM_DIR/nvm.sh"
[ -s "/usr/local/nvm/nvm.sh" ] && \. "/usr/local/nvm/nvm.sh"

# Use specific Node.js version if specified
if [ -n "$NODE_VERSION" ]; then
    echo "Using Node.js version $NODE_VERSION..."
    nvm use $NODE_VERSION || nvm install $NODE_VERSION
fi

cd $DEPLOY_PATH

# Install dependencies
npm install

# Build the application
npm run build

# Note: PM2 restart is handled after symlink activation
echo "Deployment completed successfully!"
SCRIPT;
    }

    /**
     * Atomic deployment script for static sites.
     * No git pull needed - repository is already cloned into release directory.
     */
    private static function getAtomicStaticScript(): string
    {
        return <<<'SCRIPT'
#!/bin/bash
set -e

# Source profile to ensure node/npm are in PATH (nvm, etc.)
export NVM_DIR="$HOME/.nvm"
[ -s "$NVM_DIR/nvm.sh" ] && \. "$NVM_DIR/nvm.sh"
[ -s "/usr/local/nvm/nvm.sh" ] && \. "/usr/local/nvm/nvm.sh"

# Use specific Node.js version if specified
if [ -n "$NODE_VERSION" ]; then
    echo "Using Node.js version $NODE_VERSION..."
    nvm use $NODE_VERSION || nvm install $NODE_VERSION
fi

cd $DEPLOY_PATH

# Install dependencies and build (if needed)
if [ -f "package.json" ]; then
    echo "Installing dependencies..."
    npm install
    echo "Building project..."
    npm run build
fi

echo "Deployment completed successfully!"
SCRIPT;
    }

    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    public function gitProvider(): BelongsTo
    {
        return $this->belongsTo(GitProvider::class);
    }

    public function environmentVariables(): HasMany
    {
        return $this->hasMany(EnvironmentVariable::class);
    }

    public function deployments(): HasMany
    {
        return $this->hasMany(Deployment::class)->orderByDesc('created_at');
    }

    /**
     * Run the "is something in progress?" check and the creation of the
     * deployment as one step. Every entry point (panel, webhook, rollback)
     * goes through here, so a second request waits and then sees the first.
     * Jobs must be dispatched with afterCommit(), or a worker could start
     * before the record is visible.
     */
    public function lockForDeployment(\Closure $callback): mixed
    {
        return DB::transaction(function () use ($callback) {
            static::whereKey($this->id)->lockForUpdate()->firstOrFail();

            return $callback();
        });
    }

    /**
     * Whether a deployment or rollback is already queued or running for this
     * application. Used to reject concurrent pipeline runs.
     */
    public function hasDeploymentInProgress(): bool
    {
        return $this->deployments()
            ->whereIn('status', ['pending', 'running'])
            ->exists();
    }

    public function scheduledTasks(): HasMany
    {
        return $this->hasMany(ScheduledTask::class);
    }

    public function daemons(): HasMany
    {
        return $this->hasMany(Daemon::class);
    }

    public function domains(): HasMany
    {
        return $this->hasMany(Domain::class);
    }

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class, 'application_tag')
            ->withTimestamps();
    }

    public function latestDeployment(): ?Deployment
    {
        return $this->deployments()->first();
    }

    /**
     * Get the primary domain for this application.
     */
    public function primaryDomain(): ?Domain
    {
        return $this->domains()->where('is_primary', true)->first();
    }

    /**
     * Get all domain names as an array of strings (for nginx server_name).
     */
    public function allDomainNames(): array
    {
        return $this->domains()->pluck('domain')->toArray();
    }

    public function isLaravel(): bool
    {
        return $this->type === 'laravel';
    }

    public function isNodejs(): bool
    {
        return $this->type === 'nodejs';
    }

    public function isStatic(): bool
    {
        return $this->type === 'static';
    }

    /**
     * TCP port the app process listens on (Node.js). Nginx proxies to this
     * port and PM2 starts the process with it in the environment.
     */
    public function getPort(): int
    {
        return $this->port ?? 3000;
    }

    /**
     * PHP-FPM version for the nginx fastcgi socket. Per-app value first,
     * then the version detected on the server, then 8.3.
     */
    public function getPhpVersion(): string
    {
        return $this->php_version ?? $this->server?->php_version ?? '8.3';
    }

    /**
     * pm2 is typically installed via nvm and is not on the PATH of a
     * non-interactive SSH session. Must run in the same command as pm2.
     */
    private const NVM_SETUP = [
        'export NVM_DIR="$HOME/.nvm"',
        '[ -s "$NVM_DIR/nvm.sh" ] && \\. "$NVM_DIR/nvm.sh"',
        '[ -s "/usr/local/nvm/nvm.sh" ] && \\. "/usr/local/nvm/nvm.sh"',
    ];

    /**
     * Build the command that stops a PM2 process and forgets it. A process
     * that is not there is not an error.
     */
    public function buildPm2DeleteCommand(string $processName): string
    {
        $parts = self::NVM_SETUP;

        if (! empty($this->node_version)) {
            $parts[] = 'nvm use '.escapeshellarg($this->node_version).' >/dev/null 2>&1';
        }

        $parts[] = 'pm2 delete '.escapeshellarg($processName).' 2>/dev/null';
        $parts[] = 'pm2 save 2>/dev/null || true';

        return implode('; ', $parts);
    }

    /**
     * Build the command that restarts (or starts) the PM2 process for this app.
     * Used after atomic release activation and after rollbacks.
     */
    public function buildPm2RestartCommand(): string
    {
        $appName = Str::slug($this->name);
        $workingDir = $this->usesAtomicDeployments() ? $this->getCurrentPath() : $this->deploy_path;

        $parts = self::NVM_SETUP;

        if (! empty($this->node_version)) {
            $parts[] = "nvm use {$this->node_version} || nvm install {$this->node_version}";
        }

        $parts[] = "cd {$workingDir}";
        // Nginx proxies to getPort(), so the process must bind the same port.
        // --update-env makes an already-running process pick up a changed PORT.
        $parts[] = 'export PORT='.$this->getPort();
        $parts[] = "pm2 restart {$appName} --update-env || pm2 start npm --name \"{$appName}\" -- start";

        return implode('; ', $parts);
    }

    public function getWebhookUrl(): string
    {
        return secure_url("/api/webhook/{$this->id}");
    }

    public function getDeployScriptWithVariables(?string $releasePath = null): string
    {
        // Use custom script if set, otherwise get default based on type and strategy
        $script = $this->deploy_script ?? self::getDefaultDeployScript(
            $this->type,
            $this->deployment_strategy ?? 'atomic'
        );

        $appName = Str::slug($this->name);

        // For atomic deployments, use the release path; otherwise use deploy_path
        $deployPath = $releasePath ?? $this->deploy_path;

        // Replace variables
        $replacements = [
            '$DEPLOY_PATH' => $deployPath,
            '$BRANCH' => $this->branch,
            '$APP_NAME' => $appName,
            '$DOMAIN' => $this->domain,
            '$NODE_VERSION' => $this->node_version ?? '',
            '$DEPLOY_OWNER' => $this->server?->phpRuntimeUser() ?? 'www-data',
        ];

        return str_replace(array_keys($replacements), array_values($replacements), $script);
    }

    /**
     * Check if this application uses atomic deployments.
     */
    public function usesAtomicDeployments(): bool
    {
        return $this->deployment_strategy === 'atomic';
    }

    /**
     * Get the base path for atomic deployments (same as deploy_path).
     */
    public function getBasePath(): string
    {
        return $this->deploy_path;
    }

    /**
     * Get the releases directory path.
     */
    public function getReleasesPath(): string
    {
        return "{$this->deploy_path}/releases";
    }

    /**
     * Get the current symlink path.
     */
    public function getCurrentPath(): string
    {
        return "{$this->deploy_path}/current";
    }

    /**
     * Get the shared directory path.
     */
    public function getSharedPath(): string
    {
        return "{$this->deploy_path}/shared";
    }

    /**
     * Get the document root for nginx configuration.
     * For atomic deployments, points to /current/public (Laravel) or /current/dist (static).
     * For in-place deployments, uses the traditional path.
     */
    public function getDocumentRoot(): string
    {
        if ($this->usesAtomicDeployments()) {
            return match ($this->type) {
                'laravel' => "{$this->getCurrentPath()}/public",
                'static' => "{$this->getCurrentPath()}/dist",
                'nodejs' => $this->getCurrentPath(),
                default => $this->getCurrentPath(),
            };
        }

        return match ($this->type) {
            'laravel' => "{$this->deploy_path}/public",
            'static' => "{$this->deploy_path}/dist",
            'nodejs' => $this->deploy_path,
            default => $this->deploy_path,
        };
    }

    /**
     * Get default shared paths based on application type.
     * Only Laravel apps need shared paths.
     */
    public static function getDefaultSharedPaths(string $type): array
    {
        if ($type === 'laravel') {
            return [
                'storage',
                '.env',
            ];
        }

        return [];
    }

    /**
     * Get default writable paths based on application type.
     * Only Laravel apps need writable paths.
     */
    public static function getDefaultWritablePaths(string $type): array
    {
        if ($type === 'laravel') {
            return [
                'storage',
                'bootstrap/cache',
            ];
        }

        return [];
    }

    /**
     * Get the effective shared paths for this application.
     */
    public function getEffectiveSharedPaths(): array
    {
        return $this->shared_paths ?? self::getDefaultSharedPaths($this->type);
    }

    /**
     * Get the effective writable paths for this application.
     */
    public function getEffectiveWritablePaths(): array
    {
        return $this->writable_paths ?? self::getDefaultWritablePaths($this->type);
    }

    /**
     * Get the currently active deployment.
     */
    public function activeDeployment(): ?Deployment
    {
        return $this->deployments()
            ->where('is_active', true)
            ->first();
    }

    /**
     * The newest successful deployment that is older than the given live
     * release: what "roll back to previous" means. Picking the newest one
     * that is not active would jump forward again after a first rollback.
     *
     * reorder() matters: deployments() is already sorted newest first, and a
     * further orderBy() would only break ties.
     */
    public function deploymentBefore(?string $liveReleasePath): ?Deployment
    {
        // Rollbacks reuse the path of the release they activate, so the
        // earliest record of the path is the deploy that built it.
        $builtBy = $liveReleasePath
            ? $this->deployments()->where('release_path', $liveReleasePath)->reorder('id')->first()
            : null;

        return $this->deployments()
            ->where('status', 'success')
            ->whereNotNull('release_path')
            ->when($liveReleasePath, fn ($query) => $query->where('release_path', '!=', $liveReleasePath))
            ->when($builtBy, fn ($query) => $query->where('id', '<', $builtBy->id))
            ->reorder('id', 'desc')
            ->first();
    }

    /**
     * Get deployments available for rollback (successful, with existing release directories).
     */
    public function rollbackableDeployments()
    {
        return $this->deployments()
            ->where('status', 'success')
            ->whereNotNull('release_path')
            ->where('is_active', false)
            ->orderByDesc('created_at');
    }

    /**
     * Get the storage path for logs.
     * For atomic deployments, logs are in shared/storage/logs.
     * For in-place deployments, logs are in deploy_path/storage/logs.
     */
    public function getLogsPath(): string
    {
        if ($this->usesAtomicDeployments() && $this->isLaravel()) {
            return "{$this->getSharedPath()}/storage/logs";
        }

        return "{$this->deploy_path}/storage/logs";
    }
}
