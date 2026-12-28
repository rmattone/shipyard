<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Models\Deployment;
use App\Models\Organization;
use App\Models\Server;
use App\Models\Tag;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class ServerApplicationListTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Server $server;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = $this->createOrgUser();
        $this->server = Server::factory()->create();
    }

    public function test_lists_only_this_server_with_the_latest_deployment(): void
    {
        $app = $this->application(['name' => 'Shop']);
        Deployment::factory()->success()->create(['application_id' => $app->id]);
        $latest = Deployment::factory()->create(['application_id' => $app->id, 'status' => 'failed', 'log' => 'SECRET LOG']);
        $never = $this->application(['name' => 'New']);
        Application::factory()->create(['server_id' => Server::factory()->create()->id]);

        $response = $this->fetch()->assertOk()
            ->assertJsonPath('total', 2)
            ->assertJsonPath('data.0.id', $app->id)
            ->assertJsonPath('data.0.last_deployment.id', $latest->id)
            ->assertJsonPath('data.0.last_deployment.status', 'failed')
            ->assertJsonPath('data.1.id', $never->id)
            ->assertJsonPath('data.1.last_deployment', null);

        $this->assertStringNotContainsString('SECRET LOG', $response->getContent());
        $this->assertEqualsCanonicalizing(
            ['id', 'server_id', 'name', 'type', 'domain', 'repository_url', 'branch', 'status', 'tags', 'last_deployment'],
            array_keys($response->json('data.0'))
        );
    }

    public function test_the_number_of_queries_does_not_grow_with_the_applications(): void
    {
        $this->applicationWithHistory();
        $one = $this->countQueries();

        foreach (range(1, 9) as $ignored) {
            $this->applicationWithHistory();
        }

        $this->assertSame($one, $this->countQueries());
    }

    public function test_results_are_paginated_and_the_counts_cover_every_page(): void
    {
        foreach (range(1, 51) as $ignored) {
            $this->application(['status' => 'active']);
        }
        $last = $this->application(['status' => 'failed']);

        $this->fetch()->assertJsonCount(50, 'data')
            ->assertJsonPath('last_page', 2)
            ->assertJsonPath('active', 51)
            ->assertJsonPath('failed', 1);

        $this->fetch('?page=2')->assertJsonCount(2, 'data')->assertJsonPath('data.1.id', $last->id);
    }

    public function test_filters_by_applications_that_have_all_the_tags(): void
    {
        [$a, $b] = Tag::factory()->count(2)->create(['server_id' => $this->server->id]);
        $both = $this->application();
        $both->tags()->attach([$a->id, $b->id]);
        $this->application()->tags()->attach($a->id);
        $this->application();

        $this->fetch("?tags[]={$a->id}")->assertJsonPath('total', 2)->assertJsonPath('server_total', 3);
        $this->fetch("?tags[]={$a->id}&tags[]={$b->id}")
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.id', $both->id)
            ->assertJsonCount(2, 'data.0.tags');
    }

    public function test_a_server_of_another_organization_is_not_found(): void
    {
        $this->server->forceFill(['organization_id' => Organization::factory()->create()->id])->save();

        $this->fetch()->assertNotFound();
    }

    private function application(array $attributes = []): Application
    {
        // Paths are unique per server; the factory's random names can repeat
        return Application::factory()->create($attributes + [
            'server_id' => $this->server->id,
            'deploy_path' => '/var/www/'.Str::lower(Str::random(20)),
        ]);
    }

    private function applicationWithHistory(): void
    {
        $app = $this->application();
        $app->tags()->attach(Tag::factory()->create(['server_id' => $this->server->id]));
        Deployment::factory()->success()->count(3)->create(['application_id' => $app->id]);
    }

    private function countQueries(): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->fetch()->assertOk();

        return count(DB::getQueryLog());
    }

    private function fetch(string $query = '')
    {
        return $this->actingAs($this->user)->getJson("/api/servers/{$this->server->id}/applications{$query}");
    }
}
