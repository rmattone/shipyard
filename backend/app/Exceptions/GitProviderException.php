<?php

namespace App\Exceptions;

use App\Models\GitProvider;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * A failure of the external Git provider, with a message that is safe to
 * show. What the provider (or a proxy in front of it) answered can contain
 * internal addresses and versions, so it is neither shown nor logged: the
 * log keeps the facts that help to find the cause.
 */
class GitProviderException extends RuntimeException
{
    public static function fromResponse(GitProvider $provider, Response $response): self
    {
        $status = $response->status();
        $name = self::name($provider);

        Log::warning('Git provider API request failed', [
            'git_provider_id' => $provider->id,
            'type' => $provider->type,
            'status' => $status,
            'content_type' => substr($response->header('Content-Type'), 0, 100),
            'body_bytes' => strlen($response->body()),
        ]);

        $rateLimited = $status === 429
            || ($status === 403 && $response->header('X-RateLimit-Remaining') === '0');

        return new self(match (true) {
            $rateLimited => "{$name} is limiting the number of requests. Wait a few minutes and try again.",
            $status === 401 => "{$name} did not accept the credentials. Check that the access token is correct and has not expired.",
            $status === 403 => "{$name} denied access. Check that the access token has the required permissions.",
            $status === 404 => "{$name} did not find what was requested. Check the host address, the repository and the permissions of the access token.",
            $status >= 500 => "{$name} is not available at the moment (HTTP {$status}). Try again later.",
            default => "{$name} gave an unexpected answer (HTTP {$status}). Check the host address of the provider.",
        });
    }

    public static function unreachable(GitProvider $provider): self
    {
        Log::warning('Git provider could not be reached', [
            'git_provider_id' => $provider->id,
            'type' => $provider->type,
        ]);

        return new self(self::name($provider).' could not be reached. Check the host address and that ShipYard can connect to it.');
    }

    public static function sshFailed(GitProvider $provider, int $exitCode, string $output): self
    {
        $reason = match (true) {
            stripos($output, 'Host key verification failed') !== false => 'The host key does not match the trusted one. Check the SSH host key of this provider.',
            stripos($output, 'Could not resolve hostname') !== false => 'The host name could not be found. Check the host address.',
            stripos($output, 'Connection refused') !== false => 'The host refused the connection. Check the host address and that SSH is enabled.',
            stripos($output, 'timed out') !== false => 'The host did not answer in time. Check the host address and the firewall.',
            default => 'Check the host address and the SSH key.',
        };

        Log::warning('Git provider SSH test failed', [
            'git_provider_id' => $provider->id,
            'type' => $provider->type,
            'exit_code' => $exitCode,
            'reason' => $reason,
        ]);

        return new self("SSH connection failed. {$reason}");
    }

    private static function name(GitProvider $provider): string
    {
        return match ($provider->type) {
            'gitlab' => 'GitLab',
            'github' => 'GitHub',
            'bitbucket' => 'Bitbucket',
            default => 'The Git provider',
        };
    }
}
