<?php

namespace App\Support;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Where the web interface keeps its session token. API clients are not
 * affected: they still get the token in the response and send it themselves.
 */
class SessionCookie
{
    public const NAME = 'shipyard_token';

    /** Browsers cap the lifetime at 400 days. */
    private const MAX_MINUTES = 400 * 24 * 60;

    /** The web interface identifies itself with X-Requested-With. */
    public static function isBrowserClient(Request $request): bool
    {
        return $request->ajax();
    }

    /**
     * Answer a sign-in. The web interface gets the token only as a cookie,
     * so it never passes through the page.
     */
    public static function signIn(Request $request, #[\SensitiveParameter] string $token, array $data, int $status = 200): JsonResponse
    {
        if (! self::isBrowserClient($request)) {
            return response()->json([...$data, 'token' => $token], $status);
        }

        $minutes = (int) (config('sanctum.expiration') ?: self::MAX_MINUTES);

        return response()->json($data, $status)
            ->withCookie(self::make($request, $token, now()->addMinutes(min($minutes, self::MAX_MINUTES))));
    }

    public static function forget(Request $request): Cookie
    {
        return self::make($request, null, now()->subYear());
    }

    private static function make(Request $request, #[\SensitiveParameter] ?string $value, \DateTimeInterface $expires): Cookie
    {
        return new Cookie(
            self::NAME,
            $value,
            $expires,
            '/api',
            null,
            // Installations without HTTPS could not sign in with a Secure cookie
            config('session.secure') ?? $request->isSecure(),
            true,
            false,
            Cookie::SAMESITE_STRICT,
        );
    }
}
