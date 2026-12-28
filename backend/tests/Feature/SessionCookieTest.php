<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\OrganizationInvitation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Cookie;
use Tests\TestCase;

class SessionCookieTest extends TestCase
{
    use RefreshDatabase;

    private const COOKIE = 'shipyard_token';

    private const BROWSER = ['X-Requested-With' => 'XMLHttpRequest'];

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = $this->createOrgUser();
        $this->user->forceFill(['password' => 'correct-password'])->save();
    }

    public function test_the_web_interface_gets_the_session_only_as_a_protected_cookie(): void
    {
        $response = $this->login(self::BROWSER)->assertOk()->assertJsonMissingPath('token');
        $cookie = $this->cookieFrom($response);

        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('strict', $cookie->getSameSite());
        $this->assertSame('/api', $cookie->getPath());
        $this->assertNull($cookie->getDomain());
        $this->assertNotNull(PersonalAccessToken::findToken($cookie->getValue()));
        $this->assertStringNotContainsString(explode('|', $cookie->getValue())[1], $response->getContent());
    }

    public function test_the_cookie_is_secure_over_https(): void
    {
        $credentials = ['email' => $this->user->email, 'password' => 'correct-password'];

        $secure = $this->postJson('https://localhost/api/auth/login', $credentials, self::BROWSER);
        $this->assertTrue($this->cookieFrom($secure)->isSecure());

        $plain = $this->postJson('http://localhost/api/auth/login', $credentials, self::BROWSER);
        $this->assertFalse($this->cookieFrom($plain)->isSecure(), 'Without HTTPS a Secure cookie would make signing in impossible.');
    }

    public function test_the_cookie_authenticates_reads_and_writes_of_the_web_interface(): void
    {
        $this->signedIn();

        $this->getJson('/api/auth/user')->assertOk()->assertJsonPath('id', $this->user->id);
        $this->putJson('/api/auth/profile', ['name' => 'New', 'email' => $this->user->email], self::BROWSER)->assertOk();
    }

    public function test_a_write_that_only_carries_the_cookie_is_refused(): void
    {
        $this->signedIn();

        $this->putJson('/api/auth/profile', ['name' => 'Forged', 'email' => $this->user->email])->assertUnauthorized();
        $this->post('/api/auth/logout-others', [], ['Accept' => 'application/json'])->assertUnauthorized();
        $this->assertNotSame('Forged', $this->user->fresh()->name);
    }

    public function test_other_origins_cannot_get_permission_to_send_the_header(): void
    {
        $this->options('/api/auth/profile', [], [
            'Origin' => 'https://app.example.com',
            'Access-Control-Request-Method' => 'PUT',
            'Access-Control-Request-Headers' => 'x-requested-with',
        ])->assertHeaderMissing('Access-Control-Allow-Origin');
    }

    public function test_signing_out_revokes_the_token_and_removes_the_cookie(): void
    {
        $token = $this->signedIn();

        $response = $this->postJson('/api/auth/logout', [], self::BROWSER)->assertOk();

        $this->assertTrue($this->cookieFrom($response)->isCleared());
        $this->assertNull(PersonalAccessToken::findToken($token));
    }

    public function test_api_clients_keep_working_with_a_token(): void
    {
        $token = $this->login()->assertOk()->assertCookieMissing(self::COOKIE)->json('token');

        $this->putJson('/api/auth/profile', ['name' => 'Script', 'email' => $this->user->email], [
            'Authorization' => "Bearer {$token}",
        ])->assertOk();
    }

    public function test_registering_through_an_invitation_also_uses_the_cookie(): void
    {
        $invitation = OrganizationInvitation::factory()->create([
            'organization_id' => $this->user->current_organization_id,
            'email' => 'new@example.com',
            'role' => Organization::ROLE_MEMBER,
        ]);

        $response = $this->postJson("/api/invitations/{$invitation->token}/accept", [
            'name' => 'New',
            'password' => 'a-long-password-1',
            'password_confirmation' => 'a-long-password-1',
        ], self::BROWSER)->assertCreated()->assertJsonMissingPath('token');

        $this->assertTrue($this->cookieFrom($response)->isHttpOnly());
    }

    private function login(array $headers = []): TestResponse
    {
        return $this->postJson('/api/auth/login', [
            'email' => $this->user->email,
            'password' => 'correct-password',
        ], $headers);
    }

    private function signedIn(): string
    {
        $token = $this->user->issueAuthToken();
        $this->withCredentials()->withUnencryptedCookie(self::COOKIE, $token);

        return $token;
    }

    private function cookieFrom(TestResponse $response): Cookie
    {
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getName() === self::COOKIE) {
                return $cookie;
            }
        }

        $this->fail('The session cookie is missing.');
    }
}
