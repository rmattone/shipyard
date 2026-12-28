<?php

namespace Tests\Feature;

use App\Models\GitProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * A stored credential only ever goes to the provider type and host it was
 * entered for: changing either one requires entering a credential again.
 */
class GitProviderCredentialDestinationTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'token-of-the-first-host';

    private function provider(array $attributes = []): GitProvider
    {
        $this->actingAs($this->createOrgUser());

        return GitProvider::factory()->create([
            'type' => 'gitlab',
            'host' => 'git.first.example',
            'access_token' => self::TOKEN,
            'private_key' => null,
            ...$attributes,
        ]);
    }

    public function test_the_token_never_reaches_a_second_host(): void
    {
        Http::fake(['*' => Http::response(['username' => 'dev', 'name' => 'Dev'])]);
        $provider = $this->provider();
        $url = "/api/git-providers/{$provider->id}";

        foreach ([['host' => 'git.second.example'], ['host' => 'git.second.example', 'access_token' => ''], ['host' => null], ['type' => 'github']] as $change) {
            $this->putJson($url, $change)->assertStatus(422)->assertJsonValidationErrors('access_token');
            $this->postJson("{$url}/test")->assertOk();
        }

        $this->assertSame('git.first.example', $provider->fresh()->host);
        Http::assertNotSent(fn ($request) => parse_url($request->url(), PHP_URL_HOST) !== 'git.first.example');
    }

    public function test_a_new_token_is_the_only_one_sent_to_the_new_host(): void
    {
        Http::fake(['*' => Http::response(['username' => 'dev', 'name' => 'Dev'])]);
        $provider = $this->provider();

        $this->putJson("/api/git-providers/{$provider->id}", [
            'host' => 'git.second.example',
            'access_token' => 'token-of-the-second-host',
        ])->assertOk();
        $this->postJson("/api/git-providers/{$provider->id}/test")->assertOk();

        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => parse_url($request->url(), PHP_URL_HOST) === 'git.second.example'
            && $request->hasHeader('PRIVATE-TOKEN', 'token-of-the-second-host'));
    }

    public function test_a_new_private_key_drops_the_old_token(): void
    {
        $provider = $this->provider();

        $this->putJson("/api/git-providers/{$provider->id}", [
            'host' => 'git.second.example',
            'private_key' => 'new-key',
        ])->assertOk()->assertJson(['has_access_token' => false, 'has_private_key' => true]);

        $this->assertNull($provider->fresh()->access_token);
    }

    public function test_edits_that_keep_the_destination_keep_the_token(): void
    {
        $provider = $this->provider(['host' => null]);
        $url = "/api/git-providers/{$provider->id}";

        // The edit form always sends type and host, and naming the default
        // host explicitly is still the same destination.
        $this->putJson($url, ['name' => 'Renamed', 'type' => 'gitlab', 'host' => null])->assertOk();
        $this->putJson($url, ['name' => 'Renamed again', 'type' => 'gitlab', 'host' => 'GitLab.com'])->assertOk();

        $provider->refresh();
        $this->assertSame('Renamed again', $provider->name);
        $this->assertSame(self::TOKEN, $provider->access_token);
    }
}
