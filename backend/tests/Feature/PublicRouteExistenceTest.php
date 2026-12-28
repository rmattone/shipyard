<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Models\DatabaseInstallation;
use App\Models\Deployment;
use App\Models\GitProvider;
use App\Models\Server;
use App\Models\TerminalSession;
use App\Models\User;
use App\Support\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\TestCase;

/**
 * Public routes must answer the same for an id of another organization and
 * for an id that does not exist.
 */
class PublicRouteExistenceTest extends TestCase
{
    use RefreshDatabase;

    private const MISSING = 999999;

    private User $outsider;

    private Server $server;

    private Application $application;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createOrgUser();
        $this->server = Server::factory()->create();
        $this->application = Application::factory()->create(['server_id' => $this->server->id]);
        $this->outsider = $this->createOrgUser();

        // Public routes have no organization context when they bind
        CurrentOrganization::forget();
    }

    public static function streams(): array
    {
        return [
            'deployments' => ['deployments'],
            'installations' => ['database-installations'],
            'terminals' => ['terminal-sessions'],
        ];
    }

    #[DataProvider('streams')]
    public function test_streams_do_not_reveal_which_ids_exist(string $stream): void
    {
        $id = match ($stream) {
            'deployments' => Deployment::factory()->success()->create(['application_id' => $this->application->id])->id,
            'database-installations' => DatabaseInstallation::factory()->create(['server_id' => $this->server->id])->id,
            'terminal-sessions' => TerminalSession::factory()->create(['server_id' => $this->server->id])->id,
        };
        $bare = fn (int $id) => $this->get("/api/{$stream}/{$id}/stream");
        $invalid = fn (int $id) => $this->get("/api/{$stream}/{$id}/stream?ticket=invalid");
        $outsider = fn (int $id) => $this->get($this->streamUrl($this->outsider, $stream, $id));

        $this->assertSameAnswer(401, $bare($id), $bare(self::MISSING));
        $this->assertSameAnswer(401, $invalid($id), $invalid(self::MISSING));
        $this->assertSameAnswer(403, $outsider($id), $outsider(self::MISSING));
    }

    #[DataProvider('providers')]
    public function test_the_webhook_does_not_reveal_which_ids_exist(?string $provider): void
    {
        if ($provider !== null) {
            $this->application->update(['git_provider_id' => GitProvider::factory()->create(['type' => $provider])->id]);
        }
        $bare = fn (int $id) => $this->postJson("/api/webhook/{$id}", ['ref' => 'refs/heads/main']);
        $invalid = fn (int $id) => $this->postJson("/api/webhook/{$id}?token=wrong", ['ref' => 'refs/heads/main'], [
            'X-Gitlab-Token' => 'wrong',
            'X-Hub-Signature-256' => 'sha256=wrong',
        ]);

        $this->assertSameAnswer(401, $bare($this->application->id), $bare(self::MISSING));
        $this->assertSameAnswer(401, $invalid($this->application->id), $invalid(self::MISSING));
    }

    public static function providers(): array
    {
        return ['none' => [null], 'gitlab' => ['gitlab'], 'github' => ['github'], 'bitbucket' => ['bitbucket']];
    }

    private function assertSameAnswer(int $status, TestResponse $existing, TestResponse $missing): void
    {
        $existing->assertStatus($status);

        $this->assertSame($this->describe($existing), $this->describe($missing));
    }

    private function describe(TestResponse $response): array
    {
        $headers = $response->headers->all();
        // These change with every request, whatever the id
        unset($headers['date'], $headers['x-ratelimit-remaining']);

        return [
            $response->getStatusCode(),
            $headers,
            $response->baseResponse instanceof StreamedResponse
                ? $response->streamedContent()
                : $response->getContent(),
        ];
    }
}
