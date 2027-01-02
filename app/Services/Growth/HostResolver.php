<?php

namespace App\Services\Growth;

/** DNS for user-submitted hosts. A host is usable only when every address it has is public. */
class HostResolver
{
    private const BLOCKED = [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12', '192.0.0.0/24', '192.0.2.0/24',
        '192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/3', '168.63.129.16/32',
    ];

    /** The address to connect to, or null when the host is unknown or points anywhere private. */
    public function publicAddress(string $host): ?string
    {
        $addresses = $this->lookup($host);
        if (! $addresses) {
            return null;
        }
        foreach ($addresses as $address) {
            if (! self::isPublic($address)) {
                return null;
            }
        }
        foreach ($addresses as $address) {
            if (str_contains($address, '.')) {
                return $address;
            }
        }

        return $addresses[0];
    }

    /** @return string[] */
    protected function lookup(string $host): array
    {
        // Not dns_get_record(): it can block forever inside PHP-FPM (seen on macOS), beyond every timeout.
        // IPv4 is enough: the connection is pinned to an address returned here, never resolved again.
        return gethostbynamel($host.'.') ?: (gethostbynamel($host) ?: []);
    }

    public static function isPublic(string $address): bool
    {
        if (! filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }
        if (str_contains($address, ':')) {
            // Global unicast only (2000::/3), without the ranges that carry an IPv4 address or are documentation.
            $bytes = inet_pton($address);

            return (ord($bytes[0]) & 0xE0) === 0x20
                && ! str_starts_with($bytes, "\x20\x02")              // 6to4
                && ! str_starts_with($bytes, "\x20\x01\x00\x00")      // Teredo
                && ! str_starts_with($bytes, "\x20\x01\x0d\xb8");     // documentation
        }
        $ip = ip2long($address);
        foreach (self::BLOCKED as $range) {
            [$net, $bits] = explode('/', $range);
            $mask = -1 << (32 - (int) $bits);
            if (($ip & $mask) === (ip2long($net) & $mask)) {
                return false;
            }
        }

        return true;
    }
}
