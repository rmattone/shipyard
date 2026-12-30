<?php

namespace Tests\Feature;

use App\Models\OrganizationInvitation;
use App\Models\User;
use App\Services\EmailChangeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class AuthAccountTest extends TestCase
{
    use RefreshDatabase;

    // ---- Login ----------------------------------------------------------

    public function test_login_answers_the_same_for_an_unknown_email_and_a_wrong_password(): void
    {
        $user = User::factory()->create();
        $login = fn (string $email) => $this->postJson('/api/auth/login', [
            'email' => $email,
            'password' => 'not-the-password',
        ])->assertUnprocessable();

        $this->assertSame(
            $login($user->email)->json(),
            $login('nobody@example.com')->json(),
        );
    }

    public function test_login_compares_a_hash_of_the_usual_cost_when_the_email_is_unknown(): void
    {
        // 12 is Laravel's default cost; phpunit.xml lowers it for tests only
        Hash::shouldReceive('check')
            ->once()
            ->withArgs(fn ($password, $hash) => password_get_info($hash)['algoName'] === 'bcrypt'
                && password_get_info($hash)['options']['cost'] === 12)
            ->andReturnFalse();

        $this->postJson('/api/auth/login', [
            'email' => 'nobody@example.com',
            'password' => 'not-the-password',
        ])->assertUnprocessable();
    }

    // ---- Token expiry -------------------------------------------------

    public function test_token_expiration_window_is_configured(): void
    {
        $this->assertNotNull(
            config('sanctum.expiration'),
            'sanctum.expiration must have a non-null default so login tokens expire.'
        );
    }

    public function test_login_issues_a_token_with_expires_at_set_from_config(): void
    {
        config(['sanctum.expiration' => 60]);

        $user = User::factory()->create();

        $this->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => 'password',
        ])->assertOk();

        $token = $user->tokens()->latest('id')->first();

        $this->assertNotNull($token->expires_at);
        $this->assertEqualsWithDelta(
            now()->addMinutes(60)->timestamp,
            $token->expires_at->timestamp,
            5
        );
    }

    public function test_invitation_accept_issues_a_token_with_expires_at_set(): void
    {
        config(['sanctum.expiration' => 60]);

        $invitation = OrganizationInvitation::factory()->create();

        $this->postJson("/api/invitations/{$invitation->token}/accept", [
            'name' => 'Invited User',
            'password' => 'a-strong-password',
            'password_confirmation' => 'a-strong-password',
        ])->assertCreated();

        $token = User::where('email', $invitation->email)->firstOrFail()
            ->tokens()->latest('id')->first();

        $this->assertNotNull($token->expires_at);
    }

    public function test_legacy_token_without_expires_at_is_bounded_by_the_config_window(): void
    {
        config(['sanctum.expiration' => 60]);

        $user = User::factory()->create();
        $plain = $user->createToken('auth-token')->plainTextToken;

        // Pre-expiry rows have expires_at NULL; only created_at bounds them.
        PersonalAccessToken::findToken($plain)->forceFill([
            'expires_at' => null,
            'created_at' => now()->subMinutes(61),
        ])->save();

        $this->withToken($plain)->getJson('/api/auth/user')->assertUnauthorized();
    }

    public function test_fresh_token_authenticates(): void
    {
        config(['sanctum.expiration' => 60]);

        $user = User::factory()->create();
        $plain = $user->createToken('auth-token')->plainTextToken;

        $this->withToken($plain)->getJson('/api/auth/user')->assertOk();
    }

    // ---- Profile ------------------------------------------------------

    private function requestEmailChange(User $user, string $email = 'new-email@example.com'): TestResponse
    {
        return $this->actingAs($user)->putJson('/api/auth/profile', [
            'name' => 'New Name',
            'email' => $email,
            'current_password' => 'password',
        ]);
    }

    /** @return array<int, array{to: string, text: string}> Emails sent so far, oldest first */
    private function sentEmails(): array
    {
        return Mail::mailer()->getSymfonyTransport()->messages()->map(fn ($sent) => [
            'to' => $sent->getOriginalMessage()->getTo()[0]->getAddress(),
            'text' => $sent->getOriginalMessage()->getTextBody(),
        ])->values()->all();
    }

    private function emailedToken(): string
    {
        $links = collect($this->sentEmails())->pluck('text')
            ->map(fn (string $text) => preg_match('~/app/email/confirm\?token=(\w+)~', $text, $match) ? $match[1] : null)
            ->filter();

        $this->assertNotEmpty($links, 'No confirmation link was sent.');

        return $links->last();
    }

    public function test_a_new_email_stays_pending_until_it_is_confirmed(): void
    {
        $user = $this->createOrgUser();
        $oldEmail = $user->email;

        $this->requestEmailChange($user)
            ->assertOk()
            ->assertJsonPath('user.name', 'New Name')
            ->assertJsonPath('user.email', $oldEmail)
            ->assertJsonPath('user.pending_email', 'new-email@example.com')
            ->assertJsonMissingPath('user.pending_email_token');

        $this->assertSame($oldEmail, $user->fresh()->email);

        // The current address is told, but never gets the link
        [$notice, $confirmation] = $this->sentEmails();
        $this->assertSame($oldEmail, $notice['to']);
        $this->assertStringNotContainsString('token=', $notice['text']);
        $this->assertSame('new-email@example.com', $confirmation['to']);
        $this->assertStringContainsString($this->emailedToken(), $confirmation['text']);
        $this->assertDatabaseMissing('users', ['pending_email_token' => $this->emailedToken()]);
    }

    public function test_confirming_applies_the_email_once_tells_the_old_address_and_ends_other_sessions(): void
    {
        $user = $this->createOrgUser();
        $oldEmail = $user->email;
        $user->createToken('auth-token');
        $current = $user->createToken('auth-token')->plainTextToken;

        $this->withToken($current)->putJson('/api/auth/profile', [
            'name' => $user->name,
            'email' => 'new-email@example.com',
            'current_password' => 'password',
        ])->assertOk();
        $token = $this->emailedToken();

        $this->withToken($current)->postJson('/api/auth/email/confirm', ['token' => $token])
            ->assertOk()
            ->assertJsonPath('user.email', 'new-email@example.com')
            ->assertJsonPath('user.pending_email', null);

        $this->assertSame('new-email@example.com', $user->fresh()->email);
        $this->assertSame([PersonalAccessToken::findToken($current)->id], $user->tokens()->pluck('id')->all());

        $emails = $this->sentEmails();
        $this->assertCount(3, $emails);
        $this->assertSame($oldEmail, $emails[2]['to']);

        $this->withToken($current)->postJson('/api/auth/email/confirm', ['token' => $token])
            ->assertUnprocessable();
    }

    public function test_an_email_change_is_refused_with_a_wrong_expired_or_foreign_token(): void
    {
        $user = $this->createOrgUser();
        $oldEmail = $user->email;
        $this->requestEmailChange($user)->assertOk();
        $token = $this->emailedToken();
        $confirm = fn (User $as, string $token) => $this->actingAs($as)
            ->postJson('/api/auth/email/confirm', ['token' => $token]);

        $confirm($user, 'wrong')->assertUnprocessable();
        $confirm(User::factory()->create(), $token)->assertUnprocessable();

        $this->travel(EmailChangeService::EXPIRES_AFTER_MINUTES + 1)->minutes();
        $confirm($user, $token)->assertUnprocessable();

        $this->assertSame($oldEmail, $user->fresh()->email);
    }

    public function test_confirming_requires_authentication(): void
    {
        $this->postJson('/api/auth/email/confirm', ['token' => 'any'])->assertUnauthorized();
    }

    public function test_an_email_taken_while_pending_cannot_be_confirmed(): void
    {
        $user = $this->createOrgUser();
        $oldEmail = $user->email;
        $this->requestEmailChange($user)->assertOk();
        User::factory()->create(['email' => 'new-email@example.com']);

        $this->actingAs($user)->postJson('/api/auth/email/confirm', ['token' => $this->emailedToken()])
            ->assertUnprocessable();

        $this->assertSame($oldEmail, $user->fresh()->email);
    }

    public function test_changing_the_password_cancels_a_pending_email(): void
    {
        $user = $this->createOrgUser();
        $this->requestEmailChange($user)->assertOk();

        $this->actingAs($user)->putJson('/api/auth/password', [
            'current_password' => 'password',
            'password' => 'a-new-strong-password',
            'password_confirmation' => 'a-new-strong-password',
        ])->assertOk();

        $this->assertNull($user->fresh()->pending_email);
        $this->actingAs($user)->postJson('/api/auth/email/confirm', ['token' => $this->emailedToken()])
            ->assertUnprocessable();
    }

    public function test_the_email_cannot_change_when_no_email_can_be_sent(): void
    {
        $user = $this->createOrgUser();
        $oldEmail = $user->email;

        config(['mail.default' => 'log']);
        $this->requestEmailChange($user)->assertJsonValidationErrors('email');

        // Nothing listens on this port
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 1]);
        $this->requestEmailChange($user)->assertJsonValidationErrors('email');

        $this->assertSame($oldEmail, $user->fresh()->email);
        $this->assertNull($user->fresh()->pending_email);
    }

    public function test_email_change_requests_are_limited(): void
    {
        $user = $this->createOrgUser();

        for ($i = 0; $i < EmailChangeService::REQUESTS_PER_HOUR; $i++) {
            $this->requestEmailChange($user)->assertOk();
        }

        $this->requestEmailChange($user)->assertJsonValidationErrors('email');
        $this->assertCount(2 * EmailChangeService::REQUESTS_PER_HOUR, $this->sentEmails());
    }

    public function test_changing_the_email_requires_the_current_password(): void
    {
        $user = $this->createOrgUser();
        $email = $user->email;

        foreach ([[], ['current_password' => ''], ['current_password' => 'not-the-password']] as $password) {
            $this->actingAs($user)->putJson('/api/auth/profile', [
                'name' => 'New Name',
                'email' => 'new-email@example.com',
                ...$password,
            ])->assertUnprocessable()->assertJsonValidationErrors('current_password');

            $this->assertSame($email, $user->fresh()->email);
        }
    }

    public function test_profile_email_must_be_unique_across_users(): void
    {
        $other = User::factory()->create();
        $user = $this->createOrgUser();

        $this->actingAs($user)->putJson('/api/auth/profile', [
            'name' => $user->name,
            'email' => $other->email,
        ])->assertUnprocessable()->assertJsonValidationErrors('email');
    }

    public function test_profile_accepts_keeping_the_current_email(): void
    {
        $user = $this->createOrgUser();

        $this->actingAs($user)->putJson('/api/auth/profile', [
            'name' => 'Renamed Only',
            'email' => $user->email,
        ])->assertOk()->assertJsonPath('user.name', 'Renamed Only');
    }

    public function test_profile_requires_authentication(): void
    {
        $this->putJson('/api/auth/profile', [
            'name' => 'Nope',
            'email' => 'nope@example.com',
        ])->assertUnauthorized();
    }

    // ---- Password change ----------------------------------------------

    public function test_password_change_rejects_a_wrong_current_password(): void
    {
        $user = $this->createOrgUser();

        $this->actingAs($user)->putJson('/api/auth/password', [
            'current_password' => 'not-the-password',
            'password' => 'a-new-strong-password',
            'password_confirmation' => 'a-new-strong-password',
        ])->assertUnprocessable()->assertJsonValidationErrors('current_password');
    }

    public function test_password_change_rejects_a_weak_new_password(): void
    {
        $user = $this->createOrgUser();

        $this->actingAs($user)->putJson('/api/auth/password', [
            'current_password' => 'password',
            'password' => 'short',
            'password_confirmation' => 'short',
        ])->assertUnprocessable()->assertJsonValidationErrors('password');
    }

    public function test_password_change_allows_login_with_the_new_password(): void
    {
        $user = $this->createOrgUser();

        $token = $user->createToken('auth-token')->plainTextToken;

        $this->withToken($token)->putJson('/api/auth/password', [
            'current_password' => 'password',
            'password' => 'a-new-strong-password',
            'password_confirmation' => 'a-new-strong-password',
        ])->assertOk();

        $this->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => 'a-new-strong-password',
        ])->assertOk();
    }

    public function test_password_change_revokes_every_other_token_but_keeps_the_current(): void
    {
        $user = $this->createOrgUser();

        $other = $user->createToken('auth-token')->plainTextToken;
        $current = $user->createToken('auth-token')->plainTextToken;

        $this->withToken($current)->putJson('/api/auth/password', [
            'current_password' => 'password',
            'password' => 'a-new-strong-password',
            'password_confirmation' => 'a-new-strong-password',
        ])->assertOk();

        $this->assertSame(1, $user->tokens()->count());

        // The sanctum guard caches the resolved user across in-test
        // requests; drop it so each token is re-evaluated.
        $this->app['auth']->forgetGuards();
        $this->withToken($current)->getJson('/api/auth/user')->assertOk();

        $this->app['auth']->forgetGuards();
        $this->withToken($other)->getJson('/api/auth/user')->assertUnauthorized();
    }

    // ---- Logout others --------------------------------------------------

    public function test_logout_others_revokes_every_token_but_the_current(): void
    {
        $user = $this->createOrgUser();

        $other = $user->createToken('auth-token')->plainTextToken;
        $current = $user->createToken('auth-token')->plainTextToken;

        $this->withToken($current)->postJson('/api/auth/logout-others')->assertOk();

        $this->assertSame(1, $user->tokens()->count());

        $this->app['auth']->forgetGuards();
        $this->withToken($current)->getJson('/api/auth/user')->assertOk();

        $this->app['auth']->forgetGuards();
        $this->withToken($other)->getJson('/api/auth/user')->assertUnauthorized();
    }

    public function test_logout_others_requires_authentication(): void
    {
        $this->postJson('/api/auth/logout-others')->assertUnauthorized();
    }
}
