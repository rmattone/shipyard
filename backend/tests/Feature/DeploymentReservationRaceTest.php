<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Models\Deployment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\RunsInParallel;
use Tests\TestCase;

class DeploymentReservationRaceTest extends TestCase
{
    use RunsInParallel;

    private const IN_PROGRESS_QUERY = 'select exists(select * from `deployments`';

    private const SKIPPED = 'skipped';

    private User $user;

    private Application $application;

    private Deployment $previous;

    protected function setUp(): void
    {
        parent::setUp();

        // A real queue shared by the processes, so jobs can be counted.
        config(['queue.default' => 'database', 'queue.connections.database.after_commit' => false]);

        $this->user = $this->createOrgUser();
        $this->application = Application::factory()->create(['branch' => 'main', 'deployment_strategy' => 'atomic']);
        $this->previous = $this->release('20260715010000-aaa111', false);
        $this->release('20260716010000-bbb222', true);
    }

    public static function pairs(): array
    {
        return [
            'two deploys' => ['deploy', 'deploy'],
            'deploy and webhook' => ['deploy', 'webhook'],
            'two webhooks' => ['webhook', 'webhook'],
            'deploy and rollback' => ['deploy', 'rollback'],
            'webhook and previous' => ['webhook', 'rollbackToPrevious'],
        ];
    }

    #[DataProvider('pairs')]
    public function test_only_one_of_two_simultaneous_requests_is_accepted(string $first, string $second): void
    {
        $results = $this->runInParallel([
            fn () => $this->{$first}(),
            fn () => $this->{$second}(),
        ], self::IN_PROGRESS_QUERY);

        $this->assertCount(1, array_keys($results, 200, true), json_encode($results));
        $refused = array_values(array_diff($results, [200]))[0];
        $this->assertContains($refused, [409, self::SKIPPED]);

        $this->assertSame(1, $this->application->deployments()->where('status', 'pending')->count());
        $this->assertSame(1, DB::table('jobs')->count());
    }

    private function deploy(): int
    {
        return $this->actingAs($this->user)->postJson($this->url('deploy'))->status();
    }

    private function rollback(): int
    {
        return $this->actingAs($this->user)
            ->postJson($this->url('rollback'), ['deployment_id' => $this->previous->id])
            ->status();
    }

    private function rollbackToPrevious(): int
    {
        return $this->actingAs($this->user)->postJson($this->url('rollback/previous'))->status();
    }

    /** The webhook answers 200 even when it skips, so tell the two apart. */
    private function webhook(): int|string
    {
        $response = $this->postJson("/api/webhook/{$this->application->id}", [
            'object_kind' => 'push',
            'ref' => 'refs/heads/main',
            'after' => str_repeat('b', 40),
            'commits' => [['message' => 'Race', 'author' => ['name' => 'Tester']]],
        ], ['X-Gitlab-Token' => $this->application->webhook_secret]);

        return $response->status() === 200 && $response->json('deployment_id') === null
            ? self::SKIPPED
            : $response->status();
    }

    private function url(string $action): string
    {
        return "/api/applications/{$this->application->id}/{$action}";
    }

    private function release(string $id, bool $active): Deployment
    {
        return Deployment::factory()->success()->create([
            'application_id' => $this->application->id,
            'release_id' => $id,
            'release_path' => "{$this->application->getReleasesPath()}/{$id}",
            'is_active' => $active,
        ]);
    }
}
