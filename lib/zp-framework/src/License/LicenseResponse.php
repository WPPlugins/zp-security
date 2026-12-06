<?php

namespace Zpdock\Framework\License;

/**
 * Reads one answer from the zpdock license API and says what it *is*, before any
 * of it is allowed near stored state. Pure and static, so the whole decision table
 * is testable without the network.
 *
 * The rule it exists to enforce (wire contract §5): **only a 401/403 carrying a
 * reason from the vocabulary below is a verdict.** Everything else — 429, 400,
 * ≥500, a timeout, a WAF page that answers 200 with HTML — is transport noise and
 * must leave the stored license state exactly as it was, so the offline grace
 * window can do its job. Before this class, any non-500 rejection flipped the site
 * to `invalid`, and one rate-limited cron verify de-Pro'd a paying customer for a
 * day: `Entitlement` returns before the grace branch once status is not `active`,
 * so nothing could put it back until the next successful verify.
 */
final class LicenseResponse
{
    /** The server answered, and the answer is good. */
    public const KIND_OK = 'ok';
    /** The server rejected the credential itself — the only kind that changes status. */
    public const KIND_VERDICT = 'verdict';
    /** 409 `already_active`: this install is already activated, and a fresh token came with it. */
    public const KIND_REISSUE = 'reissue';
    /** Anything else. Hold the current state. */
    public const KIND_HOLD = 'hold';

    /** Marks "the server said nothing about this field", as distinct from an explicit null. */
    public const ABSENT = "\0absent";

    private const DEFAULT_INTERVAL = 86400;
    private const DEFAULT_GRACE    = 604800;
    private const MIN_GRACE        = 3600;
    private const MAX_GRACE        = 2592000;
    /** An expiry we could not read is re-checked within the hour instead of assumed. */
    private const UNCERTAIN_RECHECK = 3600;

    /**
     * The verdict vocabulary, mapped to the stored status each one produces.
     * A reason that is not in here is not a verdict, however plausible it looks —
     * a typo'd or newly invented server reason must never de-Pro a site.
     */
    private const VERDICTS = [
        'invalid_license'          => 'invalid',
        'invalid_activation_token' => 'invalid',
        'license_expired'          => 'expired',
        'license_suspended'        => 'suspended',
        'license_revoked'          => 'revoked',
        'activation_revoked'       => 'revoked',
        'product_mismatch'         => 'invalid',
        'domain_mismatch'          => 'invalid',
        'installation_mismatch'    => 'invalid',
        'activation_limit_reached' => 'invalid',
    ];

    /** Rejections that only mean anything while activating; on verify they are noise. */
    private const ACTIVATE_ONLY = ['activation_limit_reached'];

    /**
     * @param array<string,mixed>|\WP_Error $res  a DockClient result
     * @param string $operation                   activate|verify|deactivate
     * @return array{kind:string,status:int,reason:string,message:string,renewUrl:string,retryAfter:?int,newStatus:?string}
     */
    public static function classify($res, string $operation): array
    {
        if (is_wp_error($res)) {
            return self::hold(0, 'transport_error', (string) $res->get_error_message());
        }

        $http     = (int) ($res['httpStatus'] ?? 0);
        $reason   = isset($res['reason']) && is_string($res['reason']) ? $res['reason'] : '';
        $message  = isset($res['message']) && is_string($res['message']) ? $res['message'] : '';
        $renewUrl = self::safeUrl($res['renewUrl'] ?? '');

        // Rate limited: a verdict about our *traffic*, not our license.
        if ($http === 429) {
            $retry = isset($res['retryAfter']) && is_numeric($res['retryAfter']) ? max(1, (int) $res['retryAfter']) : null;

            return self::hold($http, 'rate_limited', $message ?: 'Too many requests; try again shortly.', $retry);
        }

        // Server-side or transport trouble — grace covers it.
        if ($http === 0 || $http >= 500) {
            return self::hold($http, $reason ?: 'upstream_unavailable', $message ?: 'The licensing service is unavailable.');
        }

        // The install is already active and the server re-issued a token for it.
        if ($http === 409 && $reason === 'already_active' && !empty($res['activationToken'])) {
            return self::result(self::KIND_REISSUE, $http, $reason, $message, $renewUrl);
        }

        if ($http >= 200 && $http < 300) {
            $succeeded = $operation === 'deactivate' ? !empty($res['success']) : !empty($res['valid']);

            return $succeeded
                ? self::result(self::KIND_OK, $http, '', $message, $renewUrl)
                // 200 with a body we cannot read (captive portal, WAF, proxy page).
                : self::hold($http, $reason ?: 'unexpected_response', $message ?: 'Unrecognised response from the licensing service.');
        }

        if (($http === 401 || $http === 403) && self::isVerdict($reason, $operation)) {
            $out = self::result(self::KIND_VERDICT, $http, $reason, $message, $renewUrl);
            $out['newStatus'] = self::VERDICTS[$reason];

            return $out;
        }

        // 400s, 404s, unknown reasons: the request or the deployment is wrong, the
        // license is not. Hold, and let the UI show what came back.
        return self::hold($http, $reason ?: 'unexpected_response', $message ?: 'Unexpected response from the licensing service.');
    }

    /** True when this reason is allowed to change stored status for this operation. */
    public static function isVerdict(string $reason, string $operation): bool
    {
        if (!isset(self::VERDICTS[$reason])) {
            return false;
        }

        return $operation === 'activate' || !in_array($reason, self::ACTIVATE_ONLY, true);
    }

    /**
     * Turn the server's timers into a state patch we are willing to store.
     *
     * Everything here was a blind cast before: `offlineGraceSeconds: "1e30"` bought a
     * near-infinite grace window, `""` or `false` disabled grace entirely, and an
     * `expiresAt` the parser choked on became `null`, i.e. **a lifetime license**.
     *
     * @param array{status?:mixed,expiresAt?:mixed,nextCheckAt?:mixed,offlineGraceSeconds?:mixed} $raw
     * @return array<string,mixed> patch for LicenseStore; `expiresAt` is present only when known
     */
    public static function sanitize(array $raw, ?int $now = null): array
    {
        $now   = $now ?? time();
        $patch = [
            'status'              => self::status($raw['status'] ?? null),
            'offlineGraceSeconds' => self::grace($raw['offlineGraceSeconds'] ?? null),
        ];

        $next = self::timestamp($raw['nextCheckAt'] ?? null);
        $patch['nextCheckAt'] = $next !== null && $next > $now ? $next : $now + self::DEFAULT_INTERVAL;

        // `array_key_exists`, not `??`: an explicit null *is* the answer (lifetime),
        // and coalescing would turn it into "the server said nothing".
        $expires = array_key_exists('expiresAt', $raw) ? $raw['expiresAt'] : self::ABSENT;
        if ($expires === null) {
            $patch['expiresAt'] = null; // explicit: lifetime
        } elseif ($expires !== self::ABSENT) {
            $parsed = self::timestamp($expires);
            if ($parsed !== null) {
                $patch['expiresAt'] = $parsed;
            } else {
                // Unreadable expiry: do not touch the stored one, and do not sit on it
                // for a day either — come back within the hour and ask again.
                $patch['nextCheckAt'] = min($patch['nextCheckAt'], $now + self::UNCERTAIN_RECHECK);
            }
        }

        return $patch;
    }

    /** ISO 8601 only. `strtotime` alone would happily read "now", "+1 day" or garbage. */
    public static function timestamp($value): ?int
    {
        if (!is_string($value) && !is_int($value)) {
            return null;
        }
        $text = trim((string) $value);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:?\d{2})?$/', $text)) {
            return null;
        }
        $ts = strtotime($text);

        return $ts === false ? null : $ts;
    }

    /**
     * Allowlist of one. This only runs on a response the classifier already called a
     * success, so the site is entitled whatever word the server used for it — and a
     * `status` we have never heard of (or an array, which used to raise a PHP warning
     * on its way into the option) must not become the stored status.
     *
     * @param mixed $value
     */
    private static function status($value): string
    {
        return 'active';
    }

    /** @param mixed $value */
    private static function grace($value): int
    {
        if (!is_int($value) && !(is_string($value) && preg_match('/^\d+$/', $value))) {
            return self::DEFAULT_GRACE;
        }
        $seconds = (int) $value;

        return $seconds >= self::MIN_GRACE && $seconds <= self::MAX_GRACE ? $seconds : self::DEFAULT_GRACE;
    }

    /** @param mixed $value */
    private static function safeUrl($value): string
    {
        $url = is_string($value) ? trim($value) : '';
        if ($url === '' || stripos($url, 'https://') !== 0) {
            return '';
        }

        return function_exists('esc_url_raw') ? (string) esc_url_raw($url) : $url;
    }

    /** @return array{kind:string,status:int,reason:string,message:string,renewUrl:string,retryAfter:?int,newStatus:?string} */
    private static function result(string $kind, int $http, string $reason, string $message, string $renewUrl = '', ?int $retryAfter = null): array
    {
        return [
            'kind'       => $kind,
            'status'     => $http,
            'reason'     => $reason,
            'message'    => $message,
            'renewUrl'   => $renewUrl,
            'retryAfter' => $retryAfter,
            'newStatus'  => null,
        ];
    }

    private static function hold(int $http, string $reason, string $message, ?int $retryAfter = null): array
    {
        return self::result(self::KIND_HOLD, $http, $reason, $message, '', $retryAfter);
    }
}
