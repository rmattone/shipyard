<?php

namespace App\Services\Notifications;

use App\Models\NotificationChannel;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Sending budget for email channels, reserved before the provider is called.
 * Every email costs the owner of the API key and lands in somebody's inbox, so
 * the limits are shared by all users and channels of an organization.
 *
 * Only the interval between tests is shared between organizations. A budget for
 * deployment emails must never be: anyone can create an organization, and could
 * use it up to silence the alerts another one sends to the same address.
 */
final class EmailQuota
{
    private const HOUR = 3600;

    public const PER_ORGANIZATION = 100; // per hour

    public const PER_RECIPIENT = 30; // per hour, for each organization

    public const TESTS_PER_ORGANIZATION = 10; // per hour

    public const TEST_INTERVAL = 60; // seconds between tests to one address, from any organization

    /**
     * @throws NotificationQuotaException
     */
    public function reserve(NotificationChannel $channel, bool $isTest): void
    {
        $organization = "email-quota:org:{$channel->organization_id}";
        $mailbox = hash('sha256', $this->mailbox($channel->config['to_email']));

        $limits = [
            ["{$organization}:to:{$mailbox}", self::PER_RECIPIENT, self::HOUR],
            [$organization, self::PER_ORGANIZATION, self::HOUR],
        ];

        if ($isTest) {
            array_unshift(
                $limits,
                ["email-quota:test-to:{$mailbox}", 1, self::TEST_INTERVAL],
                ["{$organization}:test", self::TESTS_PER_ORGANIZATION, self::HOUR],
            );
        }

        $reserved = [];

        foreach ($limits as [$key, $max, $seconds]) {
            // Count first, then compare: the increment is atomic, so parallel
            // requests cannot all see the last free slot.
            if (RateLimiter::increment($key, $seconds) > $max) {
                $wait = max(1, RateLimiter::availableIn($key));

                // Give back what this attempt took from the other limits.
                foreach ($reserved as [$takenKey, , $takenSeconds]) {
                    RateLimiter::decrement($takenKey, $takenSeconds);
                }

                throw new NotificationQuotaException("Email limit reached. Try again in {$wait} seconds.");
            }

            $reserved[] = [$key, $max, $seconds];
        }
    }

    /** "Dev+ci@Example.com" and "dev@example.com" are the same inbox. */
    private function mailbox(string $address): string
    {
        return preg_replace('/\+[^@]*(?=@)/', '', strtolower(trim($address)));
    }
}
