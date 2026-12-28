<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Models\Deployment;
use App\Models\NotificationChannel;
use App\Models\Organization;
use App\Models\User;
use App\Services\Notifications\EmailQuota;
use App\Support\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** An attempt over the budget must never reach the email provider. */
class EmailQuotaTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        $this->user = $this->createOrgUser();
        Http::fake(['api.resend.com/*' => Http::response(['id' => 'email'])]);
    }

    private function channel(string $to): NotificationChannel
    {
        return NotificationChannel::factory()->email()->create([
            'config' => ['api_key' => 're_fake_api_key_123456', 'from_email' => 'panel@example.com', 'to_email' => $to],
        ]);
    }

    private function sendTest(NotificationChannel $channel, ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->user)->postJson("/api/notification-channels/{$channel->id}/test");
    }

    public function test_tests_to_one_address_share_an_interval_across_users_and_channels(): void
    {
        $colleague = User::factory()->create();
        $organization = CurrentOrganization::get();
        $colleague->organizations()->attach($organization->id, ['role' => Organization::ROLE_ADMIN]);
        $colleague->forceFill(['current_organization_id' => $organization->id])->save();
        $first = $this->channel('dev@example.com');
        $second = $this->channel('Dev+other@Example.com');

        $this->sendTest($first)->assertOk();
        $this->sendTest($first)->assertStatus(429)->assertJson(['success' => false]);
        $this->sendTest($second)->assertStatus(429);
        $this->sendTest($first, $colleague)->assertStatus(429);
        Http::assertSentCount(1);

        $this->travel(EmailQuota::TEST_INTERVAL + 1)->seconds();

        $this->sendTest($second, $colleague)->assertOk();
        Http::assertSentCount(2);
    }

    public function test_an_organization_has_a_limited_number_of_tests(): void
    {
        foreach (range(1, EmailQuota::TESTS_PER_ORGANIZATION + 2) as $i) {
            $this->sendTest($this->channel("dev{$i}@example.com"))
                ->assertStatus($i <= EmailQuota::TESTS_PER_ORGANIZATION ? 200 : 429);
        }

        Http::assertSentCount(EmailQuota::TESTS_PER_ORGANIZATION);
    }

    public function test_the_slot_is_taken_before_the_provider_answers(): void
    {
        $channel = $this->channel('dev@example.com');
        $during = null;
        Http::swap(new Factory);
        Http::fake(function () use ($channel, &$during) {
            // A second request arrives while the first is still sending.
            $during ??= $this->sendTest($channel)->status();

            return Http::response(['id' => 'email']);
        });

        $this->sendTest($channel)->assertOk();

        $this->assertSame(429, $during);
        Http::assertSentCount(1);
    }

    private function finishDeployments(int $count): void
    {
        $app = Application::factory()->create();
        foreach (range(1, $count) as $i) {
            Deployment::factory()->running()->create(['application_id' => $app->id])->markAsSuccess();
        }
    }

    public function test_deployment_emails_to_one_address_share_a_budget_across_channels(): void
    {
        $this->channel('dev@example.com');
        $this->channel('dev@example.com');
        $this->finishDeployments(EmailQuota::PER_RECIPIENT);
        Http::assertSentCount(EmailQuota::PER_RECIPIENT);

        $this->travel(3601)->seconds();
        $this->finishDeployments(1);
        Http::assertSentCount(EmailQuota::PER_RECIPIENT + 2);
    }

    public function test_an_organization_cannot_silence_the_alerts_of_another(): void
    {
        foreach (range(1, EmailQuota::PER_RECIPIENT) as $ignored) {
            $this->channel('dev@example.com');
        }
        $this->finishDeployments(1);
        Http::assertSentCount(EmailQuota::PER_RECIPIENT);

        $this->createOrgUser();
        $this->channel('dev@example.com');
        $this->finishDeployments(1);
        Http::assertSentCount(EmailQuota::PER_RECIPIENT + 1);
    }

    public function test_the_interval_between_tests_is_shared_by_organizations(): void
    {
        $this->sendTest($this->channel('dev@example.com'))->assertOk();

        $other = $this->createOrgUser();
        $this->sendTest($this->channel('dev@example.com'), $other)->assertStatus(429);
        Http::assertSentCount(1);
    }

    public function test_the_organization_budget_covers_all_recipients(): void
    {
        foreach (range(1, 6) as $i) {
            $this->channel("dev{$i}@example.com");
        }

        $this->finishDeployments(20);

        Http::assertSentCount(EmailQuota::PER_ORGANIZATION);
    }

    public function test_other_channel_types_are_not_limited(): void
    {
        Http::fake(['discord.com/*' => Http::response('', 204)]);
        $channel = NotificationChannel::factory()->create();

        $this->sendTest($channel)->assertOk();
        $this->sendTest($channel)->assertOk();
    }
}
