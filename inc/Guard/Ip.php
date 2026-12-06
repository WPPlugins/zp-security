<?php

namespace Zpdock\Security\Guard;

use Zpdock\Framework\Settings\Store;

/**
 * Client-IP resolution + CIDR matching. Wrong IP handling is the #1 source of
 * "locked myself out" tickets (implementation plan §4.1), so the default is the
 * connection's REMOTE_ADDR and NOTHING else — X-Forwarded-For is honoured only
 * when the admin explicitly says the site sits behind a trusted proxy, and then
 * walked from the right past the proxies the admin listed.
 */
final class Ip
{
    /**
     * The one reader every consumer calls (login-guard today, ip-rules next):
     * turns login-guard's `trust_proxy` + `trusted_proxies` into an address in
     * exactly one place. Nothing else reads those two keys.
     */
    public static function resolve(Store $store): string
    {
        $list = $store->get('login-guard', 'trusted_proxies', []);

        return self::client(
            (bool) $store->get('login-guard', 'trust_proxy', false),
            is_array($list) ? $list : []
        );
    }

    /**
     * The client IP for rate-limiting — a pure function of $_SERVER and the
     * two settings (spec: features/login-guard.md, "Trusted proxies").
     *
     * - $trustProxy off: REMOTE_ADDR, nothing else; a forged header is ignored.
     * - $trustProxy on: REMOTE_ADDR is the site's proxy. With the `cloudflare`
     *   keyword listed and REMOTE_ADDR inside Cloudflare's ranges, a valid
     *   CF-Connecting-IP is the client outright. Otherwise X-Forwarded-For is
     *   walked right-to-left: listed entries are hops and skipped, the first
     *   unlisted entry is the client (empty list → the right-most, the value
     *   the nearest proxy appended); if every entry is listed the left-most is
     *   returned. Each entry has a `:port` / `[v6]:port` suffix stripped, then
     *   is normalised; an entry that still is not an address ends the walk
     *   and REMOTE_ADDR is returned (fail closed). Empty header → REMOTE_ADDR.
     *
     * @param array<int,string> $trustedProxies stored list: IPs, CIDRs and/or
     *        the keyword `cloudflare` (expanded here through Proxies::expand()).
     */
    public static function client(bool $trustProxy = false, array $trustedProxies = []): string
    {
        $remote = self::normalize(isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash((string) $_SERVER['REMOTE_ADDR'])) : '');
        if (!$trustProxy) {
            return $remote;
        }

        $trusted = Proxies::expand($trustedProxies);

        // Cloudflare's own contract, honoured only from one of its edges: a
        // header sent straight to the origin by anyone else is ignored.
        if (Proxies::hasCloudflare($trustedProxies)
            && $remote !== ''
            && self::inList($remote, Proxies::CLOUDFLARE)
        ) {
            $cf = self::normalize(isset($_SERVER['HTTP_CF_CONNECTING_IP']) ? sanitize_text_field(wp_unslash((string) $_SERVER['HTTP_CF_CONNECTING_IP'])) : '');
            if ($cf !== '') {
                return $cf;
            }
        }

        // The chain is the raw entries, every one of them: an entry is never
        // dropped before the walk, so a value the walk cannot read stops it
        // instead of letting it slide past to something further left.
        $header = isset($_SERVER['HTTP_X_FORWARDED_FOR']) ? trim(sanitize_text_field(wp_unslash((string) $_SERVER['HTTP_X_FORWARDED_FOR']))) : '';
        if ($header === '') {
            return $remote;
        }
        $chain = explode(',', $header);

        $client = '';
        for ($i = count($chain) - 1; $i >= 0; $i--) {
            $ip = self::normalize(self::stripPort($chain[$i]));
            if ($ip === '') {
                // Fail closed: past an entry we cannot read, nothing further
                // left can be attributed to a hop we trust.
                return $remote;
            }
            $client = $ip;
            if (!self::inList($ip, $trusted)) {
                return $ip;
            }
        }

        // Every entry is a listed hop: the left-most is the only candidate.
        return $client;
    }

    /**
     * Strip the port forms proxies commonly append — `a.b.c.d:port` and
     * `[v6]:port` (or a bare `[v6]`). Anything else comes back trimmed and
     * unchanged, for normalize() to accept or refuse.
     */
    private static function stripPort(string $entry): string
    {
        $entry = trim($entry);
        if (preg_match('/^(\d{1,3}(?:\.\d{1,3}){3}):\d{1,5}$/', $entry, $m)) {
            return $m[1];
        }
        if (preg_match('/^\[([0-9A-Fa-f:.]+)\](?::\d{1,5})?$/', $entry, $m)) {
            return $m[1];
        }

        return $entry;
    }

    /**
     * Normalize to a canonical string form, or '' if not a valid IP. An
     * IPv4-mapped IPv6 address (`::ffff:a.b.c.d`, what a dual-stack listener
     * hands over) comes back as the plain IPv4 address, so it meets v4 lists
     * and v4 rules (decided 2026-10-23 with ip-rules' `enforcement`).
     */
    public static function normalize(string $ip): string
    {
        $ip = trim($ip);
        if ($ip === '') {
            return '';
        }
        $packed = @inet_pton($ip);

        return $packed === false ? '' : (string) inet_ntop(self::unmap($packed));
    }

    /** The 12-byte prefix of an IPv4-mapped IPv6 address (`::ffff:0:0/96`). */
    private const MAPPED_PREFIX = "\0\0\0\0\0\0\0\0\0\0\xff\xff";

    /** `::ffff:a.b.c.d` packed (16 bytes) → `a.b.c.d` packed (4 bytes); anything else unchanged. */
    public static function unmap(string $packed): string
    {
        return strlen($packed) === 16 && strncmp($packed, self::MAPPED_PREFIX, 12) === 0
            ? substr($packed, 12)
            : $packed;
    }

    /**
     * Is $ip covered by any entry in $list? Entries may be a plain IP or CIDR
     * (e.g. 203.0.113.4 or 10.0.0.0/8, IPv4 or IPv6).
     *
     * @param array<int,string> $list
     */
    public static function inList(string $ip, array $list): bool
    {
        foreach ($list as $entry) {
            if (self::matches($ip, trim((string) $entry))) {
                return true;
            }
        }

        return false;
    }

    /** Match a single IP against a plain-IP or CIDR entry. */
    public static function matches(string $ip, string $entry): bool
    {
        if ($entry === '') {
            return false;
        }
        if (strpos($entry, '/') === false) {
            return self::normalize($ip) === self::normalize($entry) && self::normalize($ip) !== '';
        }

        [$subnet, $bitsRaw] = explode('/', $entry, 2);
        $ipPacked     = @inet_pton(trim($ip));
        $subnetPacked = @inet_pton(trim($subnet));
        if ($ipPacked === false || $subnetPacked === false) {
            return false;
        }

        // Digits only: '/abc' or '/-1' must not cast to a /0 that matches all.
        $bitsRaw = trim($bitsRaw);
        if (!preg_match('/^\d{1,3}$/', $bitsRaw)) { // not ctype_digit: no ext/ctype dependency
            return false;
        }
        $bits = (int) $bitsRaw;
        if ($bits > strlen($subnetPacked) * 8) {
            return false;
        }
        // A mapped range (`::ffff:10.0.0.0/104`, the pre-unmap workaround) is
        // its IPv4 range, so it keeps matching the unmapped client address.
        if (strlen($subnetPacked) === 16 && $bits >= 96 && self::unmap($subnetPacked) !== $subnetPacked) {
            $subnetPacked = self::unmap($subnetPacked);
            $bits        -= 96;
        }

        return self::matchesPacked(self::unmap($ipPacked), $subnetPacked, $bits);
    }

    /**
     * The prefix compare on packed (`inet_pton`) bytes — what matches() runs
     * after parsing, and what ip-rules' compiled index calls directly. Different
     * families (v4 vs v6) never match; $bits outside 0..family width never
     * matches.
     */
    public static function matchesPacked(string $ipPacked, string $subnetPacked, int $bits): bool
    {
        // Different families (v4 vs v6) never match.
        if (strlen($ipPacked) !== strlen($subnetPacked)) {
            return false;
        }
        $maxBits = strlen($ipPacked) * 8;
        if ($bits < 0 || $bits > $maxBits) {
            return false;
        }

        $bytes = intdiv($bits, 8);
        $rem   = $bits % 8;
        if ($bytes > 0 && strncmp($ipPacked, $subnetPacked, $bytes) !== 0) {
            return false;
        }
        if ($rem === 0) {
            return true;
        }
        $mask    = chr(0xFF << (8 - $rem) & 0xFF);
        $ipByte  = ord($ipPacked[$bytes]) & ord($mask);
        $subByte = ord($subnetPacked[$bytes]) & ord($mask);

        return $ipByte === $subByte;
    }
}
