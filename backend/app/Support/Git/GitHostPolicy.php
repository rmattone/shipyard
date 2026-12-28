<?php

namespace App\Support\Git;

use RuntimeException;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Which hosts ShipYard itself may connect to for a Git provider. Anyone who
 * owns an organization can type a provider host, so a custom host must be
 * public unless the operator of the installation approved it by name in
 * GIT_INTERNAL_HOSTS.
 */
class GitHostPolicy
{
    /** The hosted services every provider type defaults to. */
    private const HOSTED = ['gitlab.com', 'github.com', 'api.github.com', 'bitbucket.org', 'api.bitbucket.org'];

    /** Ranges that reach an embedded or group address instead of a plain host. */
    private const SPECIAL_RANGES = ['224.0.0.0/4', 'ff00::/8', '::ffff:0:0/96', '64:ff9b::/96', '64:ff9b:1::/48', '2002::/16'];

    /**
     * Check a host and return the addresses the connection must be pinned to,
     * so a second lookup cannot answer something else. An empty list means the
     * host is trusted by name and needs no pinning.
     *
     * @return array<int, string>
     *
     * @throws RuntimeException when the host is not allowed. Unknown names and
     *                          internal addresses give the same message, so it does not tell which
     *                          internal names exist.
     */
    public function authorize(string $host): array
    {
        $host = strtolower(trim($host, '[]'));

        if (in_array($host, self::HOSTED, true) || in_array($host, $this->approvedHosts(), true)) {
            return [];
        }

        $addresses = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : $this->resolve($host);

        // Every address must be public: the client may pick any of them.
        if ($addresses === [] || array_filter($addresses, fn ($ip) => ! $this->isPublic($ip)) !== []) {
            throw new RuntimeException(
                'ShipYard cannot connect to this Git host. If it is on an internal network, ask the ShipYard operator to add it to GIT_INTERNAL_HOSTS.'
            );
        }

        return $addresses;
    }

    /** @return array<int, string> */
    protected function resolve(string $host): array
    {
        $ipv6 = @dns_get_record($host, DNS_AAAA) ?: [];

        return array_values(array_unique([
            ...(gethostbynamel($host) ?: []),
            ...array_column($ipv6, 'ipv6'),
        ]));
    }

    private function isPublic(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) !== false
            && ! IpUtils::checkIp($ip, self::SPECIAL_RANGES);
    }

    /** @return array<int, string> */
    private function approvedHosts(): array
    {
        return array_map(fn ($host) => strtolower(trim($host)), config('shipyard.git_internal_hosts', []));
    }
}
