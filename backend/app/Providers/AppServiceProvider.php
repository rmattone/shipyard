<?php

namespace App\Providers;

use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Services are resolved via container auto-wiring. Do not add
        // singleton bindings for SSH-backed services: the queue worker is
        // long-lived and a singleton SSHService would leak per-server
        // connection state across jobs.
    }

    public function boot(): void
    {
        // Generous ceiling for the SPA (dashboard polling during deployments
        // is the heaviest legitimate consumer); still stops line-speed abuse.
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(120)->by($request->user()?->id ?: $request->ip());
        });

        // The panel holds SSH keys and git tokens for every managed server;
        // the single admin password must not be brute-forceable.
        RateLimiter::for('login', function (Request $request) {
            $limits = [Limit::perMinute(5)->by($request->ip())];

            // The per-account limit also holds when attempts come from many
            // addresses. Resolving the account with the same lookup as the
            // login keeps every spelling the database treats as equal in one
            // bucket. The invitation routes share this limiter and send no
            // email, so they only get the per-IP limit.
            $email = $request->input('email');

            if (is_string($email) && $email !== '') {
                $account = User::where('email', $email)->value('id') ?? strtolower($email);
                $limits[] = Limit::perHour(10)->by('login:'.$account);
            }

            return $limits;
        });

        // Terminal keystrokes: the client serializes to one in-flight POST
        // at a time (roughly one per RTT), so 20/s is generous headroom
        // while still stopping abuse. Replaces throttle:api on that route,
        // which a typing burst would exhaust.
        RateLimiter::for('terminal-input', function (Request $request) {
            return Limit::perMinute(1200)->by('term:'.($request->user()?->id ?: $request->ip()));
        });
    }
}
