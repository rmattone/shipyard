<?php

namespace App\Support\Git;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;
use RuntimeException;

/**
 * HTTP client for Git provider APIs. The guard runs for every request that
 * leaves, redirects included, so neither the provider host nor a server that
 * answers with a redirect can lead ShipYard to a host the policy refuses.
 */
final class GitHttp
{
    public static function withHeaders(array $headers): PendingRequest
    {
        return self::guarded()->withHeaders($headers);
    }

    public static function withBasicAuth(string $username, string $password): PendingRequest
    {
        return self::guarded()->withBasicAuth($username, $password);
    }

    private static function guarded(): PendingRequest
    {
        $origin = null;

        return Http::withMiddleware(fn (callable $handler) => function (RequestInterface $request, array $options) use ($handler, &$origin) {
            $uri = $request->getUri();
            $current = $uri->getScheme().'://'.strtolower($uri->getAuthority());
            $origin ??= $current;

            // Custom token headers survive redirects, so a redirect may only
            // stay on the host the credential belongs to.
            if ($current !== $origin) {
                throw new RuntimeException('The Git host redirected to another address. Set the provider host to the final address.');
            }

            $addresses = app(GitHostPolicy::class)->authorize($uri->getHost());

            if ($addresses !== []) {
                $port = $uri->getPort() ?? 443;
                $options['curl'][CURLOPT_RESOLVE] = [trim($uri->getHost(), '[]').":{$port}:".implode(',', $addresses)];
            }

            return $handler($request, $options);
        });
    }
}
