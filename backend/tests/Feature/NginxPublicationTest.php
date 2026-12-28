<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Models\Domain;
use App\Models\Server;
use App\Models\User;
use App\Services\NginxService;
use App\Services\SSHService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * A config only counts as published after the server confirmed every step.
 * The simulated server keeps its files, and `nginx -t` always approves: that
 * is the case where the old file hides that the new one never arrived.
 */
class NginxPublicationTest extends TestCase
{
    use RefreshDatabase;

    private const PREVIOUS = 'server { server_name old.test; }';

    private User $user;

    private Server $server;

    /** @var array<string, string> path => content */
    private array $files = [];

    /** Step that fails: 'upload' or a fragment of the command. */
    private ?string $failing = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = $this->createOrgUser();
        $this->server = Server::factory()->create();

        $this->mock(SSHService::class, function ($mock) {
            $mock->shouldReceive('connect', 'connectSftp')->andReturnSelf();
            $mock->shouldReceive('disconnect');
            $mock->shouldReceive('uploadContent')->andReturnUsing(function (string $content, string $path) {
                if ($this->failing === 'upload') {
                    return false;
                }
                $this->files[$path] = $content;

                return true;
            });
            $mock->shouldReceive('execute')->andReturnUsing(fn (string $command) => $this->runOnServer($command));
        });
    }

    private function runOnServer(string $command): array
    {
        $result = fn (bool $ok, string $output = '') => ['output' => $output, 'exit_code' => $ok ? 0 : 1, 'success' => $ok];

        if ($this->failing !== null && str_contains($command, $this->failing)) {
            // Only the first time, so that putting the old file back works
            $this->failing = null;

            return $result(false, 'simulated failure');
        }

        $parts = explode(' ', $command);
        if ($parts[0] === 'cat') {
            return $result(isset($this->files[$parts[1]]), $this->files[$parts[1]] ?? '');
        }
        if ($parts[0] === 'mv') {
            $this->files[$parts[3]] = $this->files[$parts[2]];
            unset($this->files[$parts[2]]);
        }
        if ($parts[0] === 'rm') {
            foreach (array_slice($parts, 2) as $path) {
                unset($this->files[$path]);
            }
        }

        return $result(true);
    }

    public static function steps(): array
    {
        return [
            'upload' => ['upload'],
            'permissions' => ['chmod 644'],
            'move' => ['mv -f'],
            'link' => ['ln -sf'],
            'reload' => ['systemctl reload nginx'],
        ];
    }

    #[DataProvider('steps')]
    public function test_a_failed_step_is_reported_and_keeps_the_previous_config(string $step): void
    {
        $app = $this->application();
        $this->files[$this->path($app)] = self::PREVIOUS;
        $this->failing = $step;

        try {
            app(NginxService::class)->deploy($app);
            $this->fail('The failure was not reported.');
        } catch (RuntimeException) {
            // expected
        }

        $this->assertSame([$this->path($app) => self::PREVIOUS], $this->files, 'The previous config stays, without leftovers.');
        $this->assertSame('failed', $app->fresh()->nginx_status);
    }

    #[DataProvider('steps')]
    public function test_changing_the_domain_tells_when_it_is_not_served_and_can_be_repeated(string $step): void
    {
        $app = $this->application();
        $this->files[$this->path($app)] = self::PREVIOUS;
        $this->failing = $step;

        $this->actingAs($this->user)
            ->putJson("/api/applications/{$app->id}", ['domain' => 'new.example.com'])
            ->assertOk()
            ->assertJsonPath('nginx_status', 'failed');

        $this->failing = null;
        $this->postJson("/api/applications/{$app->id}/nginx/publish")
            ->assertOk()
            ->assertJsonPath('nginx_status', 'published');

        $this->assertStringContainsString('new.example.com', $this->files[$this->path($app)]);
        $this->assertSame('published', $app->fresh()->nginx_status);
    }

    public function test_creating_an_application_tells_whether_the_site_was_published(): void
    {
        $this->create('one')->assertCreated()->assertJsonPath('application.nginx_status', 'published');

        $this->failing = 'ln -sf';
        $this->create('two')->assertCreated()->assertJsonPath('application.nginx_status', 'failed');
    }

    public function test_repeating_a_publication_that_fails_again_is_an_error(): void
    {
        $app = $this->application();
        $this->failing = 'upload';

        $this->actingAs($this->user)->postJson("/api/applications/{$app->id}/nginx/publish")->assertUnprocessable();
        $this->assertSame('failed', $app->fresh()->nginx_status);
    }

    public function test_a_refused_manual_edit_does_not_ask_to_replace_the_served_config(): void
    {
        $app = $this->application();
        app(NginxService::class)->deploy($app);
        $this->failing = 'nginx -t';

        $this->actingAs($this->user)
            ->putJson("/api/applications/{$app->id}/nginx", ['content' => 'server { broken'])
            ->assertUnprocessable();

        $this->assertSame('published', $app->fresh()->nginx_status);
    }

    public function test_a_domain_change_that_is_saved_but_not_published_says_so(): void
    {
        $app = $this->application();
        $old = $app->domains()->first();
        $new = Domain::factory()->create(['application_id' => $app->id, 'domain' => 'new.example.com']);
        $this->actingAs($this->user);

        $this->failing = 'systemctl reload nginx';
        $message = $this->putJson("/api/applications/{$app->id}/domains/{$new->id}/primary")
            ->assertUnprocessable()->json('message');
        $this->assertStringContainsString('The primary domain was changed, but', $message);
        $this->assertTrue($new->fresh()->is_primary);
        $this->assertSame('failed', $app->fresh()->nginx_status);

        $this->failing = 'systemctl reload nginx';
        $message = $this->deleteJson("/api/applications/{$app->id}/domains/{$old->id}")
            ->assertUnprocessable()->json('message');
        $this->assertStringContainsString('The domain was removed from ShipYard, but', $message);
        $this->assertModelMissing($old);
    }

    private function create(string $name)
    {
        return $this->actingAs($this->user)->postJson('/api/applications', [
            'server_id' => $this->server->id,
            'name' => $name,
            'type' => 'static',
            'domain' => "{$name}.example.com",
            'repository_url' => 'git@gitlab.com:test/repo.git',
            'branch' => 'main',
            'deploy_path' => "/var/www/test/{$name}",
        ]);
    }

    private function application(): Application
    {
        $app = Application::factory()->create([
            'server_id' => $this->server->id,
            'type' => 'static',
            'domain' => 'old.test',
        ]);
        Domain::factory()->primary()->create(['application_id' => $app->id, 'domain' => 'old.test']);

        return $app;
    }

    private function path(Application $app): string
    {
        return "/etc/nginx/sites-available/shipyard-app-{$app->id}";
    }
}
