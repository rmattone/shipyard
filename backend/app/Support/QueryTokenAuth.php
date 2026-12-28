<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Resolves the user for the SSE routes, which sit outside auth:sanctum
 * because EventSource cannot send headers. URLs end up in access logs, so
 * the session token never rides in one: the client first asks an
 * authenticated route for a ticket and passes that in ?ticket= instead. A
 * ticket is short lived, works once, and only opens the stream it was
 * issued for. It says who is asking, not what they may see: each stream
 * controller still checks membership and role.
 *
 * A ticket and the stream it opens live no longer than the session token that
 * requested it: signing out or changing the password ends both.
 */
final class QueryTokenAuth
{
    public const TICKET_TTL = 60; // seconds

    private const SESSION_CHECK_INTERVAL = 1; // seconds between checks in a stream loop

    /** Path segments of the stream routes a ticket can be issued for. */
    public const STREAMS = ['deployments', 'database-installations', 'terminal-sessions', 'backup-runs'];

    public static function issueTicket(User $user, string $stream, int $id): string
    {
        $ticket = Str::random(64);
        $session = $user->currentAccessToken();

        Cache::put(self::key($ticket), [
            'user_id' => $user->id,
            'path' => "api/{$stream}/{$id}/stream",
            // Null only for a user that did not sign in with a token, which
            // the panel never does.
            'token_id' => $session instanceof PersonalAccessToken ? $session->id : null,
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

        $tokenId = $data['token_id'] ?? null;

        if (! self::sessionIsValid($tokenId)) {
            return null;
        }

        $request->attributes->set('stream_token_id', $tokenId);

        $user = User::find($data['user_id']);
        $request->setUserResolver(fn () => $user);

        return $user;
    }

    /**
     * A check for the stream loops: false once the session that requested the
     * ticket was revoked or expired. Cheap to call on every iteration, since
     * it reads the database at most once per interval.
     */
    public static function sessionCheck(Request $request): \Closure
    {
        $tokenId = $request->attributes->get('stream_token_id');
        $checkedAt = now();
        $valid = true;

        return function () use ($tokenId, &$checkedAt, &$valid): bool {
            if ($valid && $checkedAt->diffInSeconds(now(), true) >= self::SESSION_CHECK_INTERVAL) {
                $valid = self::sessionIsValid($tokenId);
                $checkedAt = now();
            }

            return $valid;
        };
    }

    /** Same expiry rules as Sanctum's guard: expires_at and the config window. */
    private static function sessionIsValid(?int $tokenId): bool
    {
        if ($tokenId === null) {
            return true;
        }

        $token = PersonalAccessToken::find($tokenId);
        $window = config('sanctum.expiration');

        return $token !== null
            && ! $token->expires_at?->isPast()
            && (! $window || $token->created_at->gt(now()->subMinutes((int) $window)));
    }

    private static function key(string $ticket): string
    {
        return 'stream-ticket:'.hash('sha256', $ticket);
    }
}
