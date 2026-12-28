<?php

namespace Tests\Feature;

use App\Models\Server;
use App\Models\TerminalSession;
use App\Models\User;
use App\Services\TerminalService;
use Tests\Support\RunsInParallel;
use Tests\TestCase;

class TerminalReservationRaceTest extends TestCase
{
    use RunsInParallel;

    private const COUNT_QUERY = 'select count(*) as aggregate from `terminal_sessions`';

    private User $user;

    private Server $server;

    protected function setUp(): void
    {
        parent::setUp();

        // The array store is private to each process; use a shared one.
        config(['cache.default' => 'database']);

        $this->user = $this->createOrgUser();
        $this->server = Server::factory()->create();
    }

    public function test_only_one_of_three_requests_takes_the_last_place(): void
    {
        $this->sessions(TerminalService::MAX_CONCURRENT - 1, ['status' => 'active', 'last_seen_at' => now()]);

        $this->assertEqualsCanonicalizing([201, 429, 429], $this->openTogether(3));
        $this->assertSame(TerminalService::MAX_CONCURRENT, $this->live());
    }

    public function test_a_closed_session_frees_exactly_one_place(): void
    {
        $sessions = $this->sessions(TerminalService::MAX_CONCURRENT, []);
        $this->actingAs($this->user)
            ->postJson("/api/terminal-sessions/{$sessions->first()->id}/close")
            ->assertOk();

        $this->assertEqualsCanonicalizing([201, 429], $this->openTogether(2));
        $this->assertSame(TerminalService::MAX_CONCURRENT, $this->live());
    }

    public function test_an_expired_session_frees_exactly_one_place(): void
    {
        $this->sessions(TerminalService::MAX_CONCURRENT - 1, ['status' => 'active', 'last_seen_at' => now()]);
        $this->sessions(1, ['created_at' => now()->subSeconds(TerminalService::PENDING_TTL + 5)]);

        $this->assertEqualsCanonicalizing([201, 429], $this->openTogether(2));
        $this->assertSame(TerminalService::MAX_CONCURRENT, $this->live());
    }

    private function openTogether(int $requests): array
    {
        return $this->runInParallel(array_fill(0, $requests, fn () => $this->actingAs($this->user)
            ->postJson("/api/servers/{$this->server->id}/terminal-sessions", ['cols' => 80, 'rows' => 24])
            ->status()), self::COUNT_QUERY);
    }

    private function sessions(int $count, array $attributes)
    {
        return TerminalSession::factory()->count($count)->create($attributes + [
            'user_id' => $this->user->id,
            'server_id' => $this->server->id,
        ]);
    }

    private function live(): int
    {
        return TerminalSession::whereIn('status', ['pending', 'active'])->count();
    }
}
