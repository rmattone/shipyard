<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Models\Server;
use App\Services\ApplicationImportService;
use App\Services\SSHService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Auto-import of projects that already live on a server (e.g. deployed
 * before the panel was connected): scan /var/www, /var/www/shipyard, and
 * (on home-layout servers) /home/{deploy_user}, classify each project, and
 * create Application records for them with git_provider_id left null
 * (surfaced as a flag in the UI).
 */
class ApplicationImportTest extends TestCase
{
    use RefreshDatabase;

    private const NGINX_SITES = <<<'NGINX'
server {
    listen 443 ssl;
    server_name blog.example.com www.blog.example.com;
    root /var/www/shipyard/blog/current/public;
    location / { try_files $uri /index.php?$query_string; }
}
server {
    listen 80;
    server_name blog.example.com www.blog.example.com staging.blog.example.com;
    root /var/www/shipyard/blog/current/public;
}
server {
    listen 80;
    server_name api.example.com;
    root /var/www/shipyard/api-service;
    location / { proxy_pass http://127.0.0.1:3001; }
}
NGINX;

    private function mockSsh(array $fakes): void
    {
        $this->mock(SSHService::class, function ($mock) use ($fakes) {
            $mock->shouldReceive('connect')->andReturnSelf();
            $mock->shouldReceive('disconnect');
            $mock->shouldReceive('execute')->andReturnUsing(function (string $command) use ($fakes) {
                foreach ($fakes as $needle => $output) {
                    if (str_contains($command, $needle)) {
                        return ['output' => $output, 'exit_code' => 0, 'success' => true];
                    }
                }

                return ['output' => '', 'exit_code' => 0, 'success' => true];
            });
        });
    }

    public function test_existing_projects_are_imported_as_applications(): void
    {
        $this->mockSsh([
            'find /var/www' => implode("\n", [
                '/var/www/html',
                '/var/www/shipyard',
                '/var/www/legacy-site',
                '/var/www/shipyard/blog',
                '/var/www/shipyard/api-service',
            ]),
            'sites-enabled' => self::NGINX_SITES,

            '/var/www/shipyard/blog/current" && test -d' => 'atomic',
            '/var/www/shipyard/blog/current/artisan' => 'laravel',
            'git -C "/var/www/shipyard/blog/current" config' => 'git@github.com:acme/blog.git',
            'git -C "/var/www/shipyard/blog/current" rev-parse' => 'production',

            '/var/www/shipyard/api-service/current" && test -d' => 'in_place',
            '/var/www/shipyard/api-service/artisan' => 'nodejs',

            '/var/www/legacy-site/current" && test -d' => 'in_place',
            '/var/www/legacy-site/artisan' => 'static',
        ]);

        $user = $this->createOrgUser();
        $server = Server::factory()->create(['php_version' => '8.4']);

        $response = $this->actingAs($user)
            ->postJson("/api/servers/{$server->id}/applications/import");

        $response->assertOk();
        $this->assertCount(3, $response->json('imported'));

        $blog = Application::where('deploy_path', '/var/www/shipyard/blog')->first();
        $this->assertNotNull($blog);
        $this->assertSame('laravel', $blog->type);
        $this->assertSame('atomic', $blog->deployment_strategy);
        $this->assertSame('git@github.com:acme/blog.git', $blog->repository_url);
        $this->assertSame('production', $blog->branch);
        $this->assertSame('blog.example.com', $blog->domain);
        $this->assertTrue($blog->ssl_enabled);
        $this->assertSame('8.4', $blog->php_version);
        $this->assertNull($blog->git_provider_id);

        $api = Application::where('deploy_path', '/var/www/shipyard/api-service')->first();
        $this->assertSame('nodejs', $api->type);
        $this->assertSame('in_place', $api->deployment_strategy);
        $this->assertNull($api->repository_url);
        $this->assertSame('main', $api->branch);
        $this->assertSame('api.example.com', $api->domain);
        $this->assertFalse($api->ssl_enabled);
        $this->assertSame(3001, $api->port);

        $legacy = Application::where('deploy_path', '/var/www/legacy-site')->first();
        $this->assertSame('static', $legacy->type);

        // Every server_name in the matching nginx blocks becomes a Domain
        // record; SSL is tracked per domain (443 vs 80-only blocks)
        $blogDomains = $blog->domains()->orderByDesc('is_primary')->orderBy('domain')->get();
        $this->assertSame(
            [
                ['blog.example.com', true, true],
                ['staging.blog.example.com', false, false],
                ['www.blog.example.com', false, true],
            ],
            $blogDomains->map(fn ($d) => [$d->domain, $d->is_primary, $d->ssl_enabled])->all()
        );

        $apiDomains = $api->domains()->get();
        $this->assertCount(1, $apiDomains);
        $this->assertSame('api.example.com', $apiDomains[0]->domain);
        $this->assertTrue($apiDomains[0]->is_primary);
        $this->assertFalse($apiDomains[0]->ssl_enabled);

        $this->assertSame(0, $legacy->domains()->count());

        // Container/base dirs must never import as apps
        $this->assertNull(Application::where('deploy_path', '/var/www/html')->first());
        $this->assertNull(Application::where('deploy_path', '/var/www/shipyard')->first());
    }

    public function test_project_env_files_are_imported_as_environment_variables(): void
    {
        $this->mockSsh([
            'find /var/www' => "/var/www/shipyard/blog\n/var/www/shipyard/api-service",

            '/var/www/shipyard/blog/current" && test -d' => 'atomic',
            '/var/www/shipyard/blog/current/artisan' => 'laravel',
            'cat "/var/www/shipyard/blog/shared/.env"' => "APP_NAME=\"My Blog\"\n# comment\nDB_PASSWORD=s3cret\n",

            '/var/www/shipyard/api-service/current" && test -d' => 'in_place',
            '/var/www/shipyard/api-service/artisan' => 'nodejs',
            'cat "/var/www/shipyard/api-service/.env"' => "PORT=3001\n",
        ]);

        $user = $this->createOrgUser();
        $server = Server::factory()->create();

        $this->actingAs($user)
            ->postJson("/api/servers/{$server->id}/applications/import")
            ->assertOk();

        $blog = Application::where('deploy_path', '/var/www/shipyard/blog')->first();
        $vars = $blog->environmentVariables()->get()->mapWithKeys(fn ($v) => [$v->key => $v->value]);
        $this->assertSame('My Blog', $vars['APP_NAME'] ?? null);
        $this->assertSame('s3cret', $vars['DB_PASSWORD'] ?? null);
        $this->assertCount(2, $vars);

        $api = Application::where('deploy_path', '/var/www/shipyard/api-service')->first();
        $this->assertSame('3001', $api->environmentVariables()->first()?->value);
    }

    // Apps imported before env support existed (or whose env was never
    // synced) get their variables backfilled on the next import run.
    public function test_rerunning_import_backfills_env_for_managed_apps_without_variables(): void
    {
        $user = $this->createOrgUser();
        $server = Server::factory()->create();
        $existing = Application::factory()->create([
            'server_id' => $server->id,
            'deploy_path' => '/var/www/shipyard/blog',
            'deployment_strategy' => 'in_place',
        ]);
        $existing->environmentVariables()->delete();

        $this->mockSsh([
            'find /var/www' => '/var/www/shipyard/blog',
            'cat "/var/www/shipyard/blog/.env"' => "APP_KEY=abc123\n",
        ]);

        $response = $this->actingAs($user)
            ->postJson("/api/servers/{$server->id}/applications/import");

        $response->assertOk();
        $this->assertSame([], $response->json('imported'));
        $this->assertSame('abc123', $existing->environmentVariables()->first()?->value);
    }

    // Apps imported before domain records existed get their domains
    // backfilled from the nginx config on the next import run.
    public function test_rerunning_import_backfills_domains_for_managed_apps_without_domains(): void
    {
        $user = $this->createOrgUser();
        $server = Server::factory()->create();
        $existing = Application::factory()->create([
            'server_id' => $server->id,
            'deploy_path' => '/var/www/shipyard/blog',
            'deployment_strategy' => 'atomic',
        ]);

        $this->mockSsh([
            'find /var/www' => '/var/www/shipyard/blog',
            'sites-enabled' => self::NGINX_SITES,
        ]);

        $response = $this->actingAs($user)
            ->postJson("/api/servers/{$server->id}/applications/import");

        $response->assertOk();
        $this->assertSame([], $response->json('imported'));

        $domains = $existing->domains()->orderByDesc('is_primary')->orderBy('domain')->get();
        $this->assertSame(
            ['blog.example.com', 'staging.blog.example.com', 'www.blog.example.com'],
            $domains->pluck('domain')->all()
        );
        $this->assertTrue($domains[0]->is_primary);
    }

    // An app that already has domain records is never touched by the
    // backfill, even when nginx knows about more names.
    public function test_backfill_never_touches_apps_that_already_have_domains(): void
    {
        $user = $this->createOrgUser();
        $server = Server::factory()->create();
        $existing = Application::factory()->create([
            'server_id' => $server->id,
            'deploy_path' => '/var/www/shipyard/blog',
            'deployment_strategy' => 'atomic',
        ]);
        $existing->domains()->create(['domain' => 'kept.example.com', 'is_primary' => true]);

        $this->mockSsh([
            'find /var/www' => '/var/www/shipyard/blog',
            'sites-enabled' => self::NGINX_SITES,
        ]);

        $this->actingAs($user)
            ->postJson("/api/servers/{$server->id}/applications/import")
            ->assertOk();

        $this->assertSame(['kept.example.com'], $existing->domains()->pluck('domain')->all());
    }

    public function test_managed_paths_and_unclassifiable_dirs_are_skipped(): void
    {
        $user = $this->createOrgUser();
        $server = Server::factory()->create();
        Application::factory()->create([
            'server_id' => $server->id,
            'deploy_path' => '/var/www/shipyard/blog',
        ]);

        $this->mockSsh([
            'find /var/www' => "/var/www/shipyard/blog\n/var/www/emptydir",
            '/var/www/emptydir/artisan' => 'unknown',
        ]);

        $response = $this->actingAs($user)
            ->postJson("/api/servers/{$server->id}/applications/import");

        $response->assertOk();
        $this->assertSame([], $response->json('imported'));
        $this->assertCount(2, $response->json('skipped'));
        $this->assertSame(1, Application::count());
    }

    public function test_import_scans_the_deploy_user_home_on_provisioned_servers(): void
    {
        $this->createOrgUser();
        $server = Server::factory()->create(['deploy_user' => 'shipyard']);

        $findCommands = [];

        $this->mock(SSHService::class, function ($mock) use (&$findCommands) {
            $mock->shouldReceive('connect')->andReturnSelf();
            $mock->shouldReceive('disconnect');
            $mock->shouldReceive('execute')->andReturnUsing(function (string $command) use (&$findCommands) {
                if (str_contains($command, 'find ')) {
                    $findCommands[] = $command;
                }

                return ['output' => '', 'exit_code' => 0, 'success' => true];
            });
        });

        app(ApplicationImportService::class)->import($server);

        $this->assertNotEmpty($findCommands);
        $this->assertStringContainsString('/home/shipyard', $findCommands[0]);
        $this->assertStringContainsString('/var/www', $findCommands[0]);
    }

    public function test_import_does_not_scan_home_on_legacy_servers(): void
    {
        $this->createOrgUser();
        $server = Server::factory()->create();

        $findCommands = [];

        $this->mock(SSHService::class, function ($mock) use (&$findCommands) {
            $mock->shouldReceive('connect')->andReturnSelf();
            $mock->shouldReceive('disconnect');
            $mock->shouldReceive('execute')->andReturnUsing(function (string $command) use (&$findCommands) {
                if (str_contains($command, 'find ')) {
                    $findCommands[] = $command;
                }

                return ['output' => '', 'exit_code' => 0, 'success' => true];
            });
        });

        app(ApplicationImportService::class)->import($server);

        $this->assertNotEmpty($findCommands);
        $this->assertStringNotContainsString('/home/', $findCommands[0]);
    }

    // /home/{deploy_user} is mode 711: a non-deploy connection user (e.g.
    // ubuntu) gets "Permission denied" from a plain find, silently swallowed
    // by 2>/dev/null, so import would miss every home app. The scan must try
    // sudo first and fall back to a plain find for legacy /var/www bases.
    public function test_import_scan_tries_sudo_before_falling_back_to_a_plain_find(): void
    {
        $this->createOrgUser();
        $server = Server::factory()->create(['deploy_user' => 'shipyard']);

        $findCommands = [];

        $this->mock(SSHService::class, function ($mock) use (&$findCommands) {
            $mock->shouldReceive('connect')->andReturnSelf();
            $mock->shouldReceive('disconnect');
            $mock->shouldReceive('execute')->andReturnUsing(function (string $command) use (&$findCommands) {
                if (str_contains($command, 'find ')) {
                    $findCommands[] = $command;
                }

                return ['output' => '', 'exit_code' => 0, 'success' => true];
            });
        });

        app(ApplicationImportService::class)->import($server);

        $this->assertNotEmpty($findCommands);
        $this->assertStringContainsString('sudo -n find', $findCommands[0]);
        $this->assertStringContainsString('|| find', $findCommands[0]);
    }

    // The deploy user's home is a real home directory, so it contains
    // dotfile trees like .nvm (a git checkout with a package.json at its
    // root, sourced by $HOME/.nvm/nvm.sh on Node deploys). Those must never
    // become import candidates, and they must not even show up as skipped.
    public function test_import_skips_dotfile_directories_in_the_deploy_user_home(): void
    {
        $this->mockSsh([
            'find /var/www' => "/home/shipyard/.nvm\n/home/shipyard/real-app",

            // .nvm is a real git checkout with a package.json at its root
            // in production; this fixture would classify it as nodejs if
            // it were ever processed, which the dot-skip must prevent.
            '/home/shipyard/.nvm/artisan' => 'nodejs',

            '/home/shipyard/real-app/current" && test -d' => 'in_place',
            '/home/shipyard/real-app/artisan' => 'nodejs',
        ]);

        $user = $this->createOrgUser();
        $server = Server::factory()->create(['deploy_user' => 'shipyard']);

        $response = $this->actingAs($user)
            ->postJson("/api/servers/{$server->id}/applications/import");

        $response->assertOk();
        $this->assertCount(1, $response->json('imported'));
        $this->assertSame([], $response->json('skipped'));

        $this->assertNotNull(Application::where('deploy_path', '/home/shipyard/real-app')->first());
        $this->assertNull(Application::where('deploy_path', '/home/shipyard/.nvm')->first());
    }

    // Refusing to import apps that live outside the deploy user's home
    // would leave those already-running apps permanently unmanageable on a
    // provisioned server, so import surfaces the mixed layout as a warning
    // per misplaced app instead of refusing the whole run.
    public function test_import_warns_when_an_app_lives_outside_the_deploy_user_home(): void
    {
        $this->mockSsh([
            'find /var/www' => "/var/www/legacy-site\n/home/shipyard/home-app",

            '/var/www/legacy-site/current" && test -d' => 'in_place',
            '/var/www/legacy-site/artisan' => 'laravel',

            '/home/shipyard/home-app/current" && test -d' => 'in_place',
            '/home/shipyard/home-app/artisan' => 'nodejs',
        ]);

        $user = $this->createOrgUser();
        $server = Server::factory()->create(['deploy_user' => 'shipyard']);

        $response = $this->actingAs($user)
            ->postJson("/api/servers/{$server->id}/applications/import");

        $response->assertOk();
        $this->assertCount(2, $response->json('imported'));

        $warnings = $response->json('warnings');
        $this->assertCount(1, $warnings);
        $this->assertSame('/var/www/legacy-site', $warnings[0]['path']);
        $this->assertStringContainsString('deploy user home', $warnings[0]['warning']);
    }

    // An already-managed misplaced app hits the "already managed" branch
    // and continues before ever reaching the create branch, so the warning
    // check has to run earlier in the loop to keep firing on every
    // re-import pass, not just the one that first created the app.
    public function test_import_warns_again_on_rerun_for_an_already_managed_misplaced_app(): void
    {
        $this->mockSsh([
            'find /var/www' => '/var/www/legacy-site',

            '/var/www/legacy-site/current" && test -d' => 'in_place',
            '/var/www/legacy-site/artisan' => 'laravel',
        ]);

        $user = $this->createOrgUser();
        $server = Server::factory()->create(['deploy_user' => 'shipyard']);

        app(ApplicationImportService::class)->import($server);

        $response = $this->actingAs($user)
            ->postJson("/api/servers/{$server->id}/applications/import");

        $response->assertOk();
        $this->assertSame([], $response->json('imported'));

        $warnings = $response->json('warnings');
        $this->assertCount(1, $warnings);
        $this->assertSame('/var/www/legacy-site', $warnings[0]['path']);
    }

    // A directory outside the deploy user home that is not a recognizable
    // project (e.g. /var/www/backups) must be skipped without a warning:
    // it is not an application, so the "lives outside the deploy user
    // home" wording would be misleading about a directory that was never
    // going to be imported in the first place.
    public function test_unrecognized_dir_outside_home_is_skipped_without_a_warning(): void
    {
        $this->mockSsh([
            'find /var/www' => '/var/www/backups',
            '/var/www/backups/artisan' => 'unknown',
        ]);

        $user = $this->createOrgUser();
        $server = Server::factory()->create(['deploy_user' => 'shipyard']);

        $response = $this->actingAs($user)
            ->postJson("/api/servers/{$server->id}/applications/import");

        $response->assertOk();
        $this->assertSame([], $response->json('imported'));

        $skipped = $response->json('skipped');
        $this->assertCount(1, $skipped);
        $this->assertSame('/var/www/backups', $skipped[0]['path']);
        $this->assertSame('no recognizable project', $skipped[0]['reason']);

        $this->assertSame([], $response->json('warnings'));
    }

    // Exercises matchSite() and importEnvironmentVariables() against a
    // /home/{deploy_user}/... deploy_path, not just the legacy /var/www
    // bases the other domain/env tests cover.
    public function test_home_layout_apps_import_domains_and_environment_variables(): void
    {
        $nginx = <<<'NGINX'
server {
    listen 443 ssl;
    server_name app.example.com;
    root /home/shipyard/webapp/current/public;
}
NGINX;

        $this->mockSsh([
            'find /var/www' => '/home/shipyard/webapp',
            'sites-enabled' => $nginx,

            '/home/shipyard/webapp/current" && test -d' => 'atomic',
            '/home/shipyard/webapp/current/artisan' => 'laravel',
            'cat "/home/shipyard/webapp/shared/.env"' => "APP_NAME=Webapp\nDB_PASSWORD=s3cret\n",
        ]);

        $user = $this->createOrgUser();
        $server = Server::factory()->create(['deploy_user' => 'shipyard']);

        $response = $this->actingAs($user)
            ->postJson("/api/servers/{$server->id}/applications/import");

        $response->assertOk();
        $this->assertCount(1, $response->json('imported'));
        $this->assertSame([], $response->json('warnings'));

        $app = Application::where('deploy_path', '/home/shipyard/webapp')->first();
        $this->assertNotNull($app);
        $this->assertSame('app.example.com', $app->domain);
        $this->assertTrue($app->ssl_enabled);

        $vars = $app->environmentVariables()->get()->mapWithKeys(fn ($v) => [$v->key => $v->value]);
        $this->assertSame('Webapp', $vars['APP_NAME'] ?? null);
        $this->assertSame('s3cret', $vars['DB_PASSWORD'] ?? null);
    }

    public function test_reimporting_does_not_query_once_per_application(): void
    {
        $countQueries = function (int $applications): int {
            $server = Server::factory()->create();
            $dirs = [];

            for ($i = 0; $i < $applications; $i++) {
                $dirs[] = $dir = "/var/www/site-{$i}";
                $application = Application::factory()->create(['server_id' => $server->id, 'deploy_path' => $dir]);
                $application->environmentVariables()->create(['key' => 'APP_NAME', 'value' => 'x']);
                $application->domains()->create(['domain' => "site-{$i}.server-{$server->id}.example.com", 'is_primary' => true]);
            }

            $this->mockSsh(['find /var/www' => implode("\n", $dirs)]);

            DB::flushQueryLog();
            DB::enableQueryLog();
            $result = app(ApplicationImportService::class)->import($server);
            DB::disableQueryLog();

            $this->assertCount($applications, $result['skipped']);

            return count(DB::getQueryLog());
        };

        $this->assertSame($countQueries(2), $countQueries(12));
    }

    public function test_a_directory_differing_only_in_case_is_still_already_managed(): void
    {
        $server = Server::factory()->create();
        Application::factory()->create(['server_id' => $server->id, 'deploy_path' => '/var/www/Blog']);
        $this->mockSsh(['find /var/www' => '/var/www/blog', 'artisan' => 'laravel']);

        $result = app(ApplicationImportService::class)->import($server);

        $this->assertSame([], $result['imported']);
        $this->assertSame('already managed', $result['skipped'][0]['reason']);
    }
}
