<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Models\Deployment;
use App\Models\Organization;
use App\Models\Server;
use App\Models\User;
use App\Support\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

/**
 * The SSE routes authenticate a ?ticket= query param by hand, outside
 * auth:sanctum. These tests lock in that the session token is never
 * accepted in the URL, that a ticket works once, for one stream, for a
 * short time, and that only a live session can get one.
 */
class StreamTokenExpiryTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Deployment $deployment;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = $this->createOrgUser(Organization::ROLE_MEMBER);
        $server = Server::factory()->create();
        $application = Application::factory()->create(['server_id' => $server->id]);
        $this->deployment = Deployment::factory()->create([
            'application_id' => $application->id,
            'status' => 'success',
        ]);

        // Mirror production: no organization context on these public routes.
        CurrentOrganization::forget();
    }

    private function requestTicket(string $token)
    {
        return $this->withToken($token)->postJson('/api/stream-tickets', [
            'stream' => 'deployments',
            'id' => $this->deployment->id,
        ]);
    }

    public function test_the_session_token_is_refused_in_the_url(): void
    {
        $token = $this->user->issueAuthToken();

        $this->get("/api/deployments/{$this->deployment->id}/stream?token={$token}")->assertStatus(401);
        $this->get("/api/deployments/{$this->deployment->id}/stream?ticket={$token}")->assertStatus(401);
    }

    public function test_a_ticket_opens_the_stream_only_once(): void
    {
        $ticket = $this->requestTicket($this->user->issueAuthToken())->assertCreated()->json('ticket');
        $this->flushHeaders();
        $url = "/api/deployments/{$this->deployment->id}/stream?ticket={$ticket}";

        $response = $this->get($url);
        $response->assertOk();
        $this->assertStringContainsString('connected', $response->streamedContent());

        $this->get($url)->assertStatus(401);
    }

    public function test_a_ticket_expires(): void
    {
        $url = $this->streamUrl($this->user, 'deployments', $this->deployment->id);

        $this->travel(61)->seconds();

        $this->get($url)->assertStatus(401);
    }

    public function test_a_ticket_only_opens_the_stream_it_was_issued_for(): void
    {
        $other = Deployment::factory()->create([
            'application_id' => $this->deployment->application_id,
            'status' => 'success',
        ]);
        $url = $this->streamUrl($this->user, 'deployments', $other->id);

        $this->get(str_replace("/{$other->id}/", "/{$this->deployment->id}/", $url))->assertStatus(401);
    }

    public function test_a_ticket_requires_a_live_session(): void
    {
        $this->postJson('/api/stream-tickets', ['stream' => 'deployments', 'id' => 1])->assertStatus(401);

        $expired = $this->user->createToken('test', ['*'], now()->subMinute())->plainTextToken;
        $this->requestTicket($expired)->assertStatus(401);
    }

    public function test_a_legacy_token_older_than_the_config_window_gets_no_ticket(): void
    {
        config(['sanctum.expiration' => 60]);

        $plain = $this->user->createToken('test')->plainTextToken;
        PersonalAccessToken::findToken($plain)->forceFill([
            'expires_at' => null,
            'created_at' => now()->subMinutes(61),
        ])->save();

        $this->requestTicket($plain)->assertStatus(401);
    }

    public function test_an_unknown_stream_is_rejected(): void
    {
        $this->withToken($this->user->issueAuthToken())
            ->postJson('/api/stream-tickets', ['stream' => 'users', 'id' => 1])
            ->assertStatus(422);
    }
}
