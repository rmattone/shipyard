<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Models\BackupRun;
use App\Models\Database;
use App\Models\DatabaseInstallation;
use App\Models\Deployment;
use App\Models\Server;
use App\Models\TerminalSession;
use App\Models\User;
use App\Services\TerminalService;
use App\Support\CurrentOrganization;
use App\Support\Ssh\InteractiveSSH2;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Redis;
use Laravel\Sanctum\PersonalAccessToken;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Stream tickets and running streams belong to the session that asked for
 * them. The user has two sessions; the password is changed from the second,
 * which signs out the first.
 */
class StreamSessionRevocationTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Server $server;

    private string $firstSession;

    private string $secondSession;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = $this->createOrgUser();
        $this->server = Server::factory()->create();
        $this->firstSession = $this->user->issueAuthToken();
        $this->secondSession = $this->user->issueAuthToken();
        CurrentOrganization::forget();
    }

    private function urlFor(string $session, string $stream, int $id): string
    {
        $this->app['auth']->forgetGuards();
        $ticket = $this->withToken($session)
            ->postJson('/api/stream-tickets', ['stream' => $stream, 'id' => $id])
            ->assertCreated()->json('ticket');
        $this->flushHeaders();

        return "/api/{$stream}/{$id}/stream?ticket={$ticket}";
    }

    private function changePasswordFromSecondSession(): void
    {
        $this->app['auth']->forgetGuards();
        $this->withToken($this->secondSession)->putJson('/api/auth/password', [
            'current_password' => 'password',
            'password' => 'another-strong-password',
            'password_confirmation' => 'another-strong-password',
        ])->assertOk();
        $this->flushHeaders();
    }

    /**
     * Runs a stream to its end. It drains every output buffer, so what it
     * sends cannot be captured here (see TerminalStreamTest); the tests look
     * at how many times it polled instead.
     */
    private function runStream(string $url): void
    {
        $response = $this->get($url)->assertOk();

        $level = ob_get_level();
        $response->sendContent();
        while (ob_get_level() < $level) {
            ob_start();
        }
    }

    private function deployment(string $status): Deployment
    {
        return Deployment::factory()->create([
            'application_id' => Application::factory()->create(['server_id' => $this->server->id])->id,
            'status' => $status,
        ]);
    }

    public function test_a_pending_ticket_dies_with_its_session(): void
    {
        $id = $this->deployment('success')->id;
        $revoked = $this->urlFor($this->firstSession, 'deployments', $id);
        $kept = $this->urlFor($this->secondSession, 'deployments', $id);

        $this->changePasswordFromSecondSession();

        $this->get($revoked)->assertStatus(401);
        $this->get($kept)->assertOk();
        $this->get($kept)->assertStatus(401); // still single use
    }

    public function test_a_pending_ticket_dies_when_its_session_expires(): void
    {
        $this->freezeTime();
        $id = $this->deployment('success')->id;
        PersonalAccessToken::findToken($this->firstSession)->forceFill(['expires_at' => now()->addSeconds(30)])->save();
        $url = $this->urlFor($this->firstSession, 'deployments', $id);

        $this->travel(31)->seconds();

        $this->get($url)->assertStatus(401);
    }

    public static function streams(): array
    {
        return [['deployments'], ['database-installations'], ['backup-runs']];
    }

    /** @return array{0: int, 1: class-string} a running operation of that kind */
    private function runningOperation(string $stream): array
    {
        return match ($stream) {
            'deployments' => [$this->deployment('running')->id, Deployment::class],
            'database-installations' => [DatabaseInstallation::factory()->create([
                'server_id' => $this->server->id, 'status' => 'running',
            ])->id, DatabaseInstallation::class],
            'backup-runs' => [BackupRun::factory()->create([
                'database_id' => Database::factory()->create(['server_id' => $this->server->id])->id, 'status' => 'running',
            ])->id, BackupRun::class],
        };
    }

    #[DataProvider('streams')]
    public function test_an_open_stream_ends_when_its_session_is_revoked(string $stream): void
    {
        [$id, $model] = $this->runningOperation($stream);
        $url = $this->urlFor($this->firstSession, $stream, $id);
        $reads = $this->pollsWhileChangingPassword($model, $url);

        $this->assertSame(3, $reads, 'Nothing may be read for a session that was revoked.');
    }

    #[DataProvider('streams')]
    public function test_an_open_stream_of_the_session_that_stays_continues(string $stream): void
    {
        [$id, $model] = $this->runningOperation($stream);
        $url = $this->urlFor($this->secondSession, $stream, $id);
        $reads = $this->pollsWhileChangingPassword($model, $url);

        $this->assertSame(5, $reads, 'The stream must run until the operation finishes.');
    }

    /**
     * Drives the polling loop from its own reads of the row. The third read
     * (after the binding and the first event) changes the password and moves
     * the clock; on the fifth the operation finishes, which ends any stream
     * still open. Returns the number of reads.
     */
    private function pollsWhileChangingPassword(string $model, string $url): int
    {
        $reads = 0;
        $model::retrieved(function ($row) use (&$reads) {
            $reads++;
            if ($reads === 3) {
                $this->changePasswordFromSecondSession();
                $this->travel(2)->seconds();
            }
            if ($reads >= 5) {
                $row->status = 'success';
            }
        });

        $this->runStream($url);

        return $reads;
    }

    public function test_an_open_terminal_ends_when_its_session_is_revoked(): void
    {
        $session = TerminalSession::factory()->create([
            'user_id' => $this->user->id, 'server_id' => $this->server->id, 'status' => 'pending',
        ]);
        $url = $this->urlFor($this->firstSession, 'terminal-sessions', $session->id);

        $reads = 0;
        $ssh = Mockery::mock(InteractiveSSH2::class);
        $ssh->shouldReceive('read')->andReturnUsing(function () use (&$reads) {
            if (++$reads === 2) {
                $this->changePasswordFromSecondSession();
                $this->travel(2)->seconds();
            }

            return '';
        });
        $ssh->shouldReceive('isTimeout')->andReturnUsing(function () use (&$reads) {
            return $reads < 5; // the shell exits if nothing ends the stream first
        });
        $ssh->shouldReceive('disconnect')->once();
        Redis::shouldReceive('rpop')->andReturn(null);
        Redis::shouldReceive('del')->andReturn(1);
        $this->partialMock(TerminalService::class, fn ($mock) => $mock->shouldReceive('open')->andReturn($ssh));

        $this->runStream($url);

        $this->assertSame('session_revoked', $session->fresh()->ended_reason);
        $this->assertSame(2, $reads, 'No output may be read after the session was revoked.');
    }
}
