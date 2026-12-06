<?php

namespace Zpdock\Security\Guard;

/**
 * The trusted-proxy list behind `login-guard.trusted_proxies`: plain IPs, CIDRs
 * and the keyword `cloudflare`, which stands for Cloudflare's published ranges.
 *
 * The ranges are bundled, never fetched at runtime — the plugin is standalone
 * and must resolve a client address offline. They are refreshed by hand as a
 * release-checklist step (docs/README.md, "Plugin-wide conventions").
 *
 * CLOUDFLARE last copied 2026-10-23 from
 *   https://www.cloudflare.com/ips-v4
 *   https://www.cloudflare.com/ips-v6
 * Re-checked 2026-10-29 against both lists (release checklist, `1.0.0`):
 * unchanged — the same 15 IPv4 and 7 IPv6 ranges, in the same order.
 */
final class Proxies
{
    /** The keyword an admin writes into the list to mean "Cloudflare's edges". */
    public const KEYWORD_CLOUDFLARE = 'cloudflare';

    /** Cloudflare's published edge ranges, IPv4 then IPv6. */
    public const CLOUDFLARE = [
        '173.245.48.0/20',
        '103.21.244.0/22',
        '103.22.200.0/22',
        '103.31.4.0/22',
        '141.101.64.0/18',
        '108.162.192.0/18',
        '190.93.240.0/20',
        '188.114.96.0/20',
        '197.234.240.0/22',
        '198.41.128.0/17',
        '162.158.0.0/15',
        '104.16.0.0/13',
        '104.24.0.0/14',
        '172.64.0.0/13',
        '131.0.72.0/22',
        '2400:cb00::/32',
        '2606:4700::/32',
        '2803:f800::/32',
        '2405:b500::/32',
        '2405:8100::/32',
        '2a06:98c0::/29',
        '2c0f:f248::/32',
    ];

    /**
     * Turn the stored list into plain IP/CIDR entries: the keyword expands to
     * the bundled ranges, everything else passes through trimmed. Blank entries
     * are dropped; order is irrelevant to the caller.
     *
     * @param array<int,mixed> $entries
     * @return array<int,string>
     */
    public static function expand(array $entries): array
    {
        $out = [];
        foreach ($entries as $entry) {
            $entry = trim((string) $entry);
            if ($entry === '') {
                continue;
            }
            if (strtolower($entry) === self::KEYWORD_CLOUDFLARE) {
                foreach (self::CLOUDFLARE as $range) {
                    $out[] = $range;
                }
                continue;
            }
            $out[] = $entry;
        }

        return array_values(array_unique($out));
    }

    /** Does the stored list carry the Cloudflare preset? */
    public static function hasCloudflare(array $entries): bool
    {
        foreach ($entries as $entry) {
            if (strtolower(trim((string) $entry)) === self::KEYWORD_CLOUDFLARE) {
                return true;
            }
        }

        return false;
    }
}
