<?php

namespace App\Http\Middleware;

use App\Support\SessionCookie;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The browser keeps its token in an HttpOnly cookie, out of reach of the
 * scripts on the page. This hands it to Sanctum as the bearer token, so
 * everything after it works as it does for API clients.
 *
 * The browser attaches the cookie by itself, so a request that can change
 * something must also carry a header that another site cannot add without
 * the CORS permission it does not have. SameSite alone would not cover
 * other subdomains of the same domain, where deployed applications may live.
 */
class AuthenticateFromSessionCookie
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->cookies->get(SessionCookie::NAME);

        if (is_string($token) && $token !== ''
            && ! $request->headers->has('Authorization')
            && ($request->isMethodSafe() || SessionCookie::isBrowserClient($request))) {
            $request->headers->set('Authorization', "Bearer {$token}");
        }

        return $next($request);
    }
}
