<?php

namespace Tests\Feature;

use App\Models\GitProvider;
use App\Support\Git\GitHostPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Support\HostKeyFixture;
use Tests\TestCase;

/** No test here touches the network: DNS and HTTP are both simulated. */
class GitHostPolicyTest extends TestCase
{
    use RefreshDatabase;

    /** @param array<string, array<int, string>> $records */
    private function fakeDns(array $records): void
    {
        $this->app->bind(GitHostPolicy::class, fn () => new class($records) extends GitHostPolicy
        {
            public function __construct(private array $records) {}

            protected function resolve(string $host): array
            {
                return $this->records[$host] ?? [];
            }
        });
    }

    /** A plain member who creates an organization owns it, and may add providers. */
    private function connectTo(string $host, string $type = 'gitlab'): TestResponse
    {
        $user = $this->createOrgUser('member');
        $this->actingAs($user)->postJson('/api/organizations', ['name' => 'Mine'])->assertCreated();
        $id = $this->postJson('/api/git-providers', [
            'name' => 'Git', 'type' => $type, 'host' => $host, 'access_token' => 'secret',
        ])->assertCreated()->json('id');

        return $this->postJson("/api/git-providers/{$id}/test");
    }

    public function test_internal_destinations_are_refused_without_a_request(): void
    {
        Http::fake();
        $this->fakeDns([
            'internal.example' => ['10.0.0.5'],
            'mixed.example' => ['93.184.215.14', '127.0.0.1'],
            'mapped.example' => ['::ffff:10.0.0.5'],
        ]);

        $hosts = [
            'internal.example', 'mixed.example', 'mapped.example', 'unknown.example', 'user@internal.example', 'internal.example/path?x=',
            '127.0.0.1', '10.0.0.5:8443', '169.254.169.254', '100.64.0.1', '[::1]', '[fd00::1]', '0.0.0.0',
        ];
        $messages = [];
        foreach ($hosts as $host) {
            $messages[] = $this->connectTo($host)->assertStatus(422)->json('message');
        }
        $this->connectTo('internal.example', 'github')->assertStatus(422);

        Http::assertNothingSent();
        $this->assertCount(1, array_unique($messages), 'The message must not tell internal names from unknown ones.');
    }

    public function test_a_host_approved_by_the_operator_works(): void
    {
        config(['shipyard.git_internal_hosts' => ['Internal.example']]);
        $this->fakeDns(['internal.example' => ['10.0.0.5']]);
        Http::fake(['internal.example/*' => Http::response(['username' => 'dev'])]);

        $this->connectTo('internal.example')->assertOk()->assertJson(['username' => 'dev']);
    }

    public function test_a_public_host_works_and_is_pinned_to_the_checked_address(): void
    {
        $this->fakeDns(['git.example' => ['93.184.215.14']]);
        $options = null;
        Http::fake(function ($request, $sent) use (&$options) {
            $options = $sent;

            return Http::response(['username' => 'dev']);
        });

        $this->connectTo('git.example')->assertOk();

        $this->assertSame(['git.example:443:93.184.215.14'], $options['curl'][CURLOPT_RESOLVE]);
    }

    public function test_the_hosted_services_need_no_lookup(): void
    {
        $this->fakeDns([]);
        Http::fake(['gitlab.com/*' => Http::response(['username' => 'dev'])]);

        $this->connectTo('')->assertOk();
    }

    public function test_a_redirect_cannot_leave_the_provider_host(): void
    {
        $this->fakeDns(['git.example' => ['93.184.215.14'], 'other.example' => ['93.184.215.15']]);

        foreach (['https://169.254.169.254/latest', 'https://other.example/', 'http://git.example/api', 'https://git.example:8443/'] as $target) {
            $hops = [];
            Http::swap(new Factory);
            Http::fake(function ($request) use (&$hops, $target) {
                $hops[] = $request->url();

                return Http::response('', 302, ['Location' => $target]);
            });

            $this->connectTo('git.example')->assertStatus(422);

            $this->assertSame(['https://git.example/api/v4/user'], $hops);
        }
    }

    public function test_a_redirect_on_the_same_host_is_followed(): void
    {
        $this->fakeDns(['git.example' => ['93.184.215.14']]);
        Http::fake([
            'git.example/api/v4/user' => Http::response('', 302, ['Location' => '/api/v4/me']),
            'git.example/api/v4/me' => Http::response(['username' => 'dev']),
        ]);

        $this->connectTo('git.example')->assertOk()->assertJson(['username' => 'dev']);
    }

    public function test_the_ssh_test_follows_the_same_policy(): void
    {
        $this->fakeDns(['internal.example' => ['10.0.0.5']]);
        $this->actingAs($this->createOrgUser());
        $provider = GitProvider::factory()->create([
            'type' => 'gitlab',
            'host' => 'internal.example',
            'private_key' => 'key',
            'ssh_host_key' => HostKeyFixture::key(),
        ]);

        $message = $this->postJson("/api/git-providers/{$provider->id}/test")->assertStatus(422)->json('message');

        $this->assertStringContainsString('GIT_INTERNAL_HOSTS', $message);
    }
}
