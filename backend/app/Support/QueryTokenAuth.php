<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Resolves the user for the SSE routes, which sit outside auth:sanctum
 * because EventSource cannot send headers. URLs end up in access logs, so
 * the session token never rides in one: the client first asks an
 * authenticated route for a ticket and passes that in ?ticket= instead. A
 * ticket is short lived, works once, and only opens the stream it was
 * issued for. It says who is asking, not what they may see: each stream
 * controller still checks membership and role.
 */
final class QueryTokenAuth
{
    public const TICKET_TTL = 60; // seconds

    /** Path segments of the stream routes a ticket can be issued for. */
    public const STREAMS = ['deployments', 'database-installations', 'terminal-sessions', 'backup-runs'];

    public static function issueTicket(User $user, string $stream, int $id): string
    {
        $ticket = Str::random(64);

        Cache::put(self::key($ticket), [
            'user_id' => $user->id,
            'path' => "api/{$stream}/{$id}/stream",
        ], self::TICKET_TTL);

        return $ticket;
    }

    public static function resolveUser(Request $request): ?User
    {
        $ticket = $request->query('ticket');

        if (! is_string($ticket) || $ticket === '') {
            return null;
        }

        $key = self::key($ticket);
        $data = Cache::get($key);

        // add() is atomic, so of two simultaneous requests only one wins.
        if (! is_array($data) || ! Cache::add($key.':used', true, self::TICKET_TTL * 2)) {
            return null;
        }

        Cache::forget($key);

        if ($data['path'] !== $request->path()) {
            return null;
        }

        $user = User::find($data['user_id']);
        $request->setUserResolver(fn () => $user);

        return $user;
    }

    private static function key(string $ticket): string
    {
        return 'stream-ticket:'.hash('sha256', $ticket);
    }
}
