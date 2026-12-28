<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\User;
use Tests\Support\RunsInParallel;
use Tests\TestCase;

class OrganizationOwnerRaceTest extends TestCase
{
    use RunsInParallel;

    private const OWNER_COUNT_QUERY = 'count(*) as aggregate from `users` inner join `organization_user`';

    private User $first;

    private User $second;

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();

        $this->first = $this->createOrgUser();
        $this->organization = $this->first->currentOrganization;
        $this->second = User::factory()->create();
        $this->second->organizations()->attach($this->organization, ['role' => Organization::ROLE_OWNER]);
    }

    public function test_two_owners_stepping_down_together_leave_one_owner(): void
    {
        $statuses = $this->runInParallel([
            fn () => $this->demote($this->first, $this->first),
            fn () => $this->demote($this->second, $this->second),
        ], self::OWNER_COUNT_QUERY);

        $this->assertEqualsCanonicalizing([200, 422], $statuses);
        $this->assertSame(1, $this->organization->owners()->count());
    }

    public function test_two_owners_leaving_together_leave_one_owner(): void
    {
        $statuses = $this->runInParallel([
            fn () => $this->remove($this->first, $this->first),
            fn () => $this->remove($this->second, $this->second),
        ], self::OWNER_COUNT_QUERY);

        $this->assertEqualsCanonicalizing([200, 422], $statuses);
        $this->assertSame(1, $this->organization->owners()->count());
    }

    public function test_an_owner_demoted_meanwhile_can_no_longer_demote_the_other(): void
    {
        $statuses = $this->runInParallel([
            fn () => $this->demote($this->first, $this->second),
            fn () => $this->demote($this->second, $this->first),
        ], self::OWNER_COUNT_QUERY);

        $this->assertEqualsCanonicalizing([200, 403], $statuses);
        $this->assertSame(1, $this->organization->owners()->count());
    }

    private function demote(User $actor, User $target): int
    {
        return $this->actingAs($actor)
            ->putJson($this->memberUrl($target), ['role' => Organization::ROLE_MEMBER])
            ->status();
    }

    private function remove(User $actor, User $target): int
    {
        return $this->actingAs($actor)->deleteJson($this->memberUrl($target))->status();
    }

    private function memberUrl(User $member): string
    {
        return "/api/organizations/{$this->organization->id}/members/{$member->id}";
    }
}
