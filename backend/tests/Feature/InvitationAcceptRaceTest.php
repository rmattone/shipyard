<?php

namespace Tests\Feature;

use App\Models\OrganizationInvitation;
use App\Models\User;
use Tests\Support\RunsInParallel;
use Tests\TestCase;

class InvitationAcceptRaceTest extends TestCase
{
    use RunsInParallel;

    private const INVITATION_QUERY = 'select * from `organization_invitations`';

    public function test_a_new_user_accepting_twice_at_once_gets_one_account(): void
    {
        $invitation = OrganizationInvitation::factory()->create();
        $accept = fn () => $this->postJson("/api/invitations/{$invitation->token}/accept", [
            'name' => 'New Person',
            'password' => 'super-secret-password',
            'password_confirmation' => 'super-secret-password',
        ])->status();

        $statuses = $this->runInParallel([$accept, $accept], self::INVITATION_QUERY);

        $this->assertEqualsCanonicalizing([201, 410], $statuses);
        $user = User::where('email', $invitation->email)->sole();
        $this->assertTrue($user->belongsToOrganization($invitation->organization_id));
        $this->assertSame(1, $user->tokens()->count());
        $this->assertModelMissing($invitation);
    }

    public function test_an_existing_user_accepting_twice_at_once_joins_once(): void
    {
        $user = $this->createOrgUser();
        $invitation = OrganizationInvitation::factory()->create(['email' => $user->email]);
        $accept = fn () => $this->actingAs($user)
            ->postJson("/api/invitations/{$invitation->token}/accept")
            ->status();

        $statuses = $this->runInParallel([$accept, $accept], self::INVITATION_QUERY);

        $this->assertEqualsCanonicalizing([200, 410], $statuses);
        $this->assertSame(1, $user->organizations()->whereKey($invitation->organization_id)->count());
        $this->assertModelMissing($invitation);
    }
}
