<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Models\User;
use App\Services\SSHService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Deleting an app may only report success once the server confirmed the
 * cleanup; until then the record must stay so the cleanup can be repeated.
 */
class ApplicationDeletionCleanupTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Application $target;

    /** Command fragment that fails, or null when everything works. */
    private ?string $failing = null;

    private bool $unreachable = false;

    /** @var array<int, string> */
    private array $commands = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = $this->createOrgUser();
        $this->target = Application::factory()->create([
            'type' => 'static',
            'deploy_path' => '/var/www/shipyard/shop',
        ]);

        $this->mock(SSHService::class, function ($mock) {
            $mock->shouldReceive('connect')->andReturnUsing(function () use ($mock) {
                if ($this->unreachable) {
                    throw new \RuntimeException('Connection refused');
                }

                return $mock;
            });
            $mock->shouldReceive('disconnect');
            $mock->shouldReceive('execute')->andReturnUsing(function (string $command) {
                $this->commands[] = $command;
                $ok = $this->failing === null || ! str_contains($command, $this->failing);

                return ['output' => $ok ? '' : 'simulated failure', 'exit_code' => $ok ? 0 : 1, 'success' => $ok];
            });
        });
    }

    public static function failures(): array
    {
        return [
            'config not removed' => ['sites-enabled/shipyard-app-'],
            'config test' => ['nginx -t'],
            'reload' => ['systemctl reload nginx'],
            'files' => ['rm -rf'],
        ];
    }

    #[DataProvider('failures')]
    public function test_a_failed_step_keeps_the_application_and_can_be_repeated(string $failing): void
    {
        $this->failing = $failing;

        $this->deleteApp(['delete_files' => 1])
            ->assertStatus(502)
            ->assertJsonPath('cleanup_failed', true);
        $this->assertModelExists($this->target);

        $this->failing = null;

        $this->deleteApp(['delete_files' => 1])->assertNoContent();
        $this->assertModelMissing($this->target);
    }

    public function test_an_unreachable_server_keeps_the_application(): void
    {
        $this->unreachable = true;

        $this->deleteApp()->assertStatus(502);
        $this->assertModelExists($this->target);
    }

    public function test_the_record_can_be_deleted_on_purpose_when_the_server_is_gone(): void
    {
        $this->unreachable = true;

        $this->deleteApp(['force' => 1])->assertNoContent();
        $this->assertModelMissing($this->target);
    }

    public function test_an_unsafe_path_is_reported_instead_of_silently_kept(): void
    {
        $this->target->forceFill(['deploy_path' => '/var/www'])->save();

        $this->deleteApp(['delete_files' => 1])->assertStatus(502);
        $this->assertModelExists($this->target);
        $this->assertNoFilesDeleted();
    }

    public function test_files_are_kept_unless_requested(): void
    {
        $this->deleteApp()->assertNoContent();

        $this->assertModelMissing($this->target);
        $this->assertNoFilesDeleted();
    }

    private function assertNoFilesDeleted(): void
    {
        $this->assertSame([], array_filter($this->commands, fn ($command) => str_contains($command, 'rm -rf')));
    }

    private function deleteApp(array $query = []): TestResponse
    {
        return $this->actingAs($this->user)
            ->deleteJson("/api/applications/{$this->target->id}?".http_build_query($query));
    }
}
