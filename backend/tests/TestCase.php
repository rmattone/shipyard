<?php

namespace Tests;

use App\Models\Organization;
use App\Models\User;
use App\Support\CurrentOrganization;
use App\Support\QueryTokenAuth;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Create a user with an organization and bind that organization as
     * the active context, so tenant-owned factories in the test body
     * (Server, GitProvider, NotificationChannel) automatically land in
     * the same organization the user acts on. The org-context middleware
     * rebinds the same organization on each request.
     */
    protected function createOrgUser(string $role = Organization::ROLE_OWNER): User
    {
        $user = User::factory()->create();
        $organization = $user->currentOrganization;

        if ($role !== Organization::ROLE_OWNER) {
            $user->organizations()->updateExistingPivot($organization->id, ['role' => $role]);
        }

        CurrentOrganization::set($organization, $role);

        return $user;
    }

    /** Path of an SSE stream with a fresh single-use ticket for $user. */
    protected function streamUrl(User $user, string $stream, int $id): string
    {
        return "/api/{$stream}/{$id}/stream?ticket=".QueryTokenAuth::issueTicket($user, $stream, $id);
    }

    protected function tearDown(): void
    {
        CurrentOrganization::forget();

        parent::tearDown();
    }
}
