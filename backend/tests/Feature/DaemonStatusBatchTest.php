<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Models\Daemon;
use App\Models\Organization;
use App\Models\Server;
use App\Models\User;
use App\Services\SSHService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DaemonStatusBatchTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Server $server;

    private int $connections = 0;

    /** @var array<int, string> */
    private array $commands = [];

    /** @var array<int, string> daemon id => what systemctl prints; null is no answer at all */
    private array $answers = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = $this->createOrgUser();
        $this->server = Server::factory()->create();

        $this->mock(SSHService::class, function ($mock) {
            $mock->shouldReceive('connect')->andReturnUsing(function () use ($mock) {
                $this->connections++;

                return $mock;
            });
            $mock->shouldReceive('disconnect');
            $mock->shouldReceive('execute')->andReturnUsing(function (string $command) {
                $this->commands[] = $command;
                preg_match_all("/echo 'daemon:(\d+)'/", $command, $matches);

                $output = '';
                foreach ($matches[1] as $id) {
                    $answer = array_key_exists($id, $this->answers) ? $this->answers[$id] : 'active';
                    $output .= $answer === null ? '' : "daemon:{$id}\n{$answer}\n";
                }

                return ['output' => $output, 'exit_code' => 0, 'success' => true];
            });
        });
    }

    public function test_all_daemons_are_read_over_one_connection(): void
    {
        $daemons = Daemon::factory()->count(8)->create(['server_id' => $this->server->id, 'processes' => 1]);
        $this->answers[$daemons[1]->id] = 'inactive';

        $this->fetch()->assertOk()
            ->assertJsonCount(8, 'statuses')
            ->assertJsonPath("statuses.{$daemons[0]->id}.state", 'running')
            ->assertJsonPath("statuses.{$daemons[1]->id}.state", 'stopped');

        $this->assertSame(1, $this->connections);
        $this->assertCount(1, $this->commands);
    }

    public function test_each_daemon_keeps_its_own_state(): void
    {
        [$partial, $noisy, $silent, $healthy] = Daemon::factory()->count(4)
            ->create(['server_id' => $this->server->id, 'processes' => 2]);
        $this->answers = [
            $partial->id => "active\nfailed",
            $noisy->id => "Failed to connect to bus\nunexpected\nextra line",
            $silent->id => null,
            $healthy->id => "active\nactive",
        ];

        $this->fetch()->assertOk()
            ->assertJsonPath("statuses.{$partial->id}.state", 'degraded')
            ->assertJsonPath("statuses.{$partial->id}.instances.2", 'failed')
            ->assertJsonPath("statuses.{$noisy->id}.state", 'stopped')
            ->assertJsonMissingPath("statuses.{$silent->id}")
            ->assertJsonPath("statuses.{$healthy->id}.state", 'running');
    }

    public function test_only_installed_daemons_of_this_server_and_application_are_read(): void
    {
        $app = Application::factory()->create(['server_id' => $this->server->id]);
        $own = Daemon::factory()->create(['server_id' => $this->server->id, 'application_id' => $app->id]);
        $other = Daemon::factory()->create(['server_id' => $this->server->id]);
        Daemon::factory()->create(['server_id' => $this->server->id, 'status' => 'installing']);
        Daemon::factory()->create(['server_id' => Server::factory()->create()->id]);

        $this->assertSame([$own->id, $other->id], array_keys($this->fetch()->json('statuses')));
        $this->assertSame([$own->id], array_keys($this->fetch("?application_id={$app->id}")->json('statuses')));
    }

    public function test_nothing_is_contacted_without_installed_daemons(): void
    {
        $this->assertSame('{"statuses":{}}', $this->fetch()->assertOk()->getContent());
        $this->assertSame(0, $this->connections);
    }

    public function test_a_server_of_another_organization_is_not_found(): void
    {
        $this->server->forceFill(['organization_id' => Organization::factory()->create()->id])->save();

        $this->fetch()->assertNotFound();
        $this->assertSame(0, $this->connections);
    }

    private function fetch(string $query = '')
    {
        return $this->actingAs($this->user)->getJson("/api/servers/{$this->server->id}/daemons/status{$query}");
    }
}
