<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class RateLimitingTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_is_throttled_after_five_attempts(): void
    {
        User::factory()->create(['email' => 'admin@shipyard.test']);

        for ($i = 0; $i < 5; $i++) {
            $response = $this->postJson('/api/auth/login', [
                'email' => 'admin@shipyard.test',
                'password' => 'wrong-password',
            ]);

            $response->assertStatus(422);
        }

        $response = $this->postJson('/api/auth/login', [
            'email' => 'admin@shipyard.test',
            'password' => 'wrong-password',
        ]);

        $response->assertStatus(429);
    }

    private function attemptLogin(string $email, string $ip): TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->postJson('/api/auth/login', [
            'email' => $email,
            'password' => 'wrong-password',
        ]);
    }

    public function test_login_is_throttled_per_account_across_addresses(): void
    {
        User::factory()->create(['email' => 'admin@shipyard.test']);
        User::factory()->create(['email' => 'other@shipyard.test']);

        // Case and accents are ignored by the database collation, so these
        // all reach the same account.
        $spellings = ['admin@shipyard.test', 'ADMIN@shipyard.test', 'ádmin@shipyard.test'];

        for ($i = 0; $i < 10; $i++) {
            $this->attemptLogin($spellings[$i % 3], "10.0.0.{$i}")->assertStatus(422);
        }

        foreach ($spellings as $n => $spelling) {
            $this->attemptLogin($spelling, "10.0.1.{$n}")->assertStatus(429);
        }

        // Other accounts are not affected.
        $this->attemptLogin('other@shipyard.test', '10.0.2.1')->assertStatus(422);

        $this->travel(61)->minutes();
        $this->attemptLogin('admin@shipyard.test', '10.0.3.1')->assertStatus(422);
    }

    public function test_login_is_throttled_for_unknown_accounts_too(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->attemptLogin('nobody@shipyard.test', "10.0.0.{$i}")->assertStatus(422);
        }

        $this->attemptLogin('Nobody@shipyard.test', '10.0.1.1')->assertStatus(429);
    }

    public function test_a_malformed_email_is_still_a_validation_error(): void
    {
        $this->postJson('/api/auth/login', ['email' => ['a'], 'password' => 'x'])->assertStatus(422);
    }

    public function test_api_routes_carry_the_rate_limit_headers(): void
    {
        $user = $this->createOrgUser();

        $response = $this->actingAs($user)->getJson('/api/servers');

        $response->assertOk();
        $response->assertHeader('X-RateLimit-Limit', 120);
    }
}
