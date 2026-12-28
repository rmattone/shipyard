<?php

namespace Tests\Feature;

use App\Models\Database;
use App\Models\DatabaseUser;
use App\Models\Server;
use App\Models\User;
use App\Services\SSHService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * An interruption between the database server and ShipYard must never leave
 * an account nobody knows about, and must never cost an account that
 * ShipYard did not create.
 */
class DatabaseUserRecoveryTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'first-password';

    private User $user;

    private Database $database;

    /** @var array<string, bool> Accounts that exist on the simulated server. */
    private array $accounts = [];

    /** What happens to the next CREATE or DROP: null, 'refused', 'lost' (applied, but the answer never arrives) or 'disconnected' (the same, reported by the database client). */
    private ?string $next = null;

    private int $changes = 0;

    public static function engines(): array
    {
        return ['mysql' => ['mysql'], 'postgresql' => ['postgresql']];
    }

    private function setUpServer(string $type): void
    {
        $this->user = $this->createOrgUser();
        $this->database = Database::factory()->create([
            'server_id' => Server::factory()->create()->id,
            'type' => $type,
        ]);

        $this->mock(SSHService::class, function ($mock) {
            $mock->shouldReceive('connect')->andReturnSelf();
            $mock->shouldReceive('disconnect');
            $mock->shouldReceive('execute')->andReturnUsing(fn (string $command) => $this->runOnServer($command));
        });
    }

    private function runOnServer(string $command): array
    {
        $ok = fn (string $output = '') => ['output' => $output, 'exit_code' => 0, 'success' => true];
        $refused = ['output' => 'ERROR: already exists', 'exit_code' => 1, 'success' => false];

        if (str_contains($command, 'SELECT User, Host')) {
            return $ok(implode("\n", array_map(fn ($name) => "{$name}\t%", array_keys($this->accounts))));
        }
        if (str_contains($command, 'pg_user')) {
            return $ok(implode("\n", array_keys($this->accounts)));
        }

        $this->changes++;
        $creating = str_contains($command, 'CREATE USER');
        $mode = $this->next;
        $this->next = null;

        if ($mode === 'refused' || ($creating && isset($this->accounts['shop']))) {
            return $refused;
        }

        if ($creating) {
            $this->accounts['shop'] = true;
        } else {
            unset($this->accounts['shop']);
        }

        if ($mode === 'lost') {
            throw new RuntimeException('SSH command could not be executed (connection lost?)');
        }

        if ($mode === 'disconnected') {
            return $this->database->isMySQL()
                ? ['output' => 'ERROR 2013 (HY000) at line 1: Lost connection to MySQL server during query', 'exit_code' => 1, 'success' => false]
                : ['output' => 'server closed the connection unexpectedly', 'exit_code' => 2, 'success' => false];
        }

        return $ok();
    }

    #[DataProvider('engines')]
    public function test_a_connection_lost_by_the_database_client_can_be_finished(string $type): void
    {
        $this->setUpServer($type);
        $this->next = 'disconnected';

        $this->create()->assertStatus(500);
        $this->assertDatabaseHas('database_users', ['username' => 'shop', 'status' => 'creating']);

        $id = $this->create()->assertCreated()->json('id');

        $this->next = 'disconnected';
        $this->remove($id)->assertStatus(500);
        $this->assertDatabaseHas('database_users', ['id' => $id, 'status' => 'removing']);

        $this->remove($id)->assertNoContent();
    }

    #[DataProvider('engines')]
    public function test_a_creation_that_lost_its_answer_can_be_finished(string $type): void
    {
        $this->setUpServer($type);
        $this->next = 'lost';

        $this->create()->assertStatus(500);
        $this->assertDatabaseHas('database_users', ['username' => 'shop', 'status' => 'creating']);

        $this->create('another-password')->assertStatus(422);

        $this->create()->assertCreated()->assertJsonPath('status', 'active');
        $this->assertSame(1, DatabaseUser::count());
        $this->assertSame(self::PASSWORD, DatabaseUser::first()->password);
    }

    #[DataProvider('engines')]
    public function test_a_local_failure_after_the_server_succeeded_can_be_finished(string $type): void
    {
        $this->setUpServer($type);

        // Whatever ShipYard saves right after the server answered fails once.
        $fail = true;
        DatabaseUser::saving(function () use (&$fail) {
            if ($fail && isset($this->accounts['shop'])) {
                $fail = false;
                throw new RuntimeException('local database is gone');
            }
        });

        $this->create()->assertStatus(500);
        $this->assertArrayHasKey('shop', $this->accounts);
        $this->assertDatabaseHas('database_users', ['username' => 'shop', 'status' => 'creating']);

        $this->create()->assertCreated();
        $this->assertDatabaseHas('database_users', ['username' => 'shop', 'status' => 'active']);
    }

    #[DataProvider('engines')]
    public function test_an_account_shipyard_did_not_create_is_left_alone(string $type): void
    {
        $this->setUpServer($type);
        $this->accounts['shop'] = true;

        $this->create()->assertStatus(422);

        $this->assertSame(0, $this->changes);
        $this->assertArrayHasKey('shop', $this->accounts);
        $this->assertDatabaseCount('database_users', 0);
    }

    #[DataProvider('engines')]
    public function test_a_refused_creation_leaves_no_record(string $type): void
    {
        $this->setUpServer($type);
        $this->next = 'refused';

        $this->create()->assertStatus(500);
        $this->assertDatabaseCount('database_users', 0);
    }

    public function test_a_failed_local_deletion_is_visible_and_can_be_finished(): void
    {
        $this->setUpServer('mysql');
        $id = $this->create()->json('id');

        $fail = true;
        DatabaseUser::deleting(function () use (&$fail) {
            if ($fail) {
                $fail = false;
                throw new RuntimeException('local database is gone');
            }
        });

        $this->remove($id)->assertStatus(500);
        $this->assertDatabaseHas('database_users', ['id' => $id, 'status' => 'removing']);

        $this->remove($id)->assertNoContent();
        $this->assertDatabaseMissing('database_users', ['id' => $id]);
    }

    public function test_a_refused_removal_keeps_the_user_active(): void
    {
        $this->setUpServer('mysql');
        $id = $this->create()->json('id');
        $this->next = 'refused';

        $this->remove($id)->assertStatus(500);
        $this->assertDatabaseHas('database_users', ['id' => $id, 'status' => 'active']);
    }

    private function create(string $password = self::PASSWORD): TestResponse
    {
        return $this->actingAs($this->user)->postJson($this->url(), ['username' => 'shop', 'password' => $password]);
    }

    private function remove(int $id): TestResponse
    {
        return $this->actingAs($this->user)->deleteJson($this->url()."/{$id}");
    }

    private function url(): string
    {
        return "/api/servers/{$this->database->server_id}/databases/{$this->database->id}/users";
    }
}
