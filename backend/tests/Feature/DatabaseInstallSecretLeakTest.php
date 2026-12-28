<?php

namespace Tests\Feature;

use App\Jobs\ProcessDatabaseInstallation;
use App\Models\DatabaseInstallation;
use App\Models\Server;
use App\Services\SSHService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * The generated admin password travels inside a remote command. When that
 * command fails, no form of it may reach the log, the API or the exception
 * that the queue worker records.
 */
class DatabaseInstallSecretLeakTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'FAKEgeneratedPASSWORD0123456789x';

    protected function tearDown(): void
    {
        Str::createRandomStringsNormally();

        parent::tearDown();
    }

    public static function failures(): array
    {
        return [
            'mysql, command fails' => ['mysql', false],
            'mysql, connection lost' => ['mysql', true],
            'postgresql, command fails' => ['postgresql', false],
            'postgresql, connection lost' => ['postgresql', true],
        ];
    }

    #[DataProvider('failures')]
    public function test_a_failed_password_step_leaks_nothing(string $engine, bool $connectionLost): void
    {
        $user = $this->createOrgUser();
        $server = Server::factory()->create();
        $installation = DatabaseInstallation::factory()->create([
            'server_id' => $server->id,
            'engine' => $engine,
            'status' => 'pending',
        ]);
        Str::createRandomStringsUsing(fn () => self::PASSWORD);

        $secretCommand = null;
        $this->mock(SSHService::class, function ($mock) use (&$secretCommand, $connectionLost) {
            $mock->shouldReceive('connect')->andReturnSelf();
            $mock->shouldReceive('disconnect');
            $mock->shouldReceive('execute')->andReturnUsing(function (string $command) use (&$secretCommand, $connectionLost) {
                if (str_contains($command, 'os-release')) {
                    return ['output' => 'ID=ubuntu', 'exit_code' => 0, 'success' => true];
                }
                if (! str_contains($command, 'base64 -d')) {
                    return ['output' => '', 'exit_code' => 0, 'success' => true];
                }

                $secretCommand = $command;
                if ($connectionLost) {
                    // What SSHService throws when exec() returns false.
                    throw new RuntimeException("SSH command could not be executed (connection lost?): {$command}");
                }

                return [
                    'output' => "ERROR 1064 (42000) at line 1: near '".self::PASSWORD."'",
                    'exit_code' => 1,
                    'success' => false,
                ];
            });
        });

        $job = new ProcessDatabaseInstallation($installation);
        $exception = null;
        try {
            app()->call([$job, 'handle']);
        } catch (\Throwable $e) {
            $exception = $e;
            $job->failed($e);
        }

        $this->assertNotNull($exception, 'The failure must still fail the job.');
        $this->assertSame('failed', $installation->fresh()->status);
        preg_match("/^echo '([^']+)'/", $secretCommand, $matches);
        $encoded = $matches[1];
        $this->assertStringContainsString(self::PASSWORD, base64_decode($encoded));

        // (string) $exception is what the log channel and failed_jobs store.
        $places = [
            'log' => $installation->fresh()->log,
            'exception' => (string) $exception,
            'trace' => print_r(array_map(fn ($frame) => array_filter($frame['args'] ?? [], 'is_string'), $exception->getTrace()), true),
            'list' => $this->actingAs($user)->getJson("/api/servers/{$server->id}/database-installations")->assertOk()->getContent(),
            'detail' => $this->getJson("/api/database-installations/{$installation->id}")->assertOk()->getContent(),
        ];

        foreach ($places as $place => $content) {
            foreach ([substr(self::PASSWORD, 0, 12), substr($encoded, 0, 12), 'ALTER USER'] as $secret) {
                $this->assertStringNotContainsString($secret, $content, "Leaked through: {$place}");
            }
        }

        $this->assertStringContainsString('password failed', $places['log'], 'The failed step must stay visible.');
    }
}
