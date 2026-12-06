<?php

namespace Zpdock\Framework\License;

/**
 * Turns the cached license state into a boolean "is this install entitled to Pro
 * right now?" following the plugin behavior contract (license blueprint §16):
 *
 *   active + recently verified            → Pro
 *   active + verify overdue, within grace → Pro (offline grace, `inGrace`)
 *   active + grace exhausted              → free (re-verify needed)
 *   revoked / expired / no license        → free
 *
 * Degrade-to-free NEVER breaks the site: a Pro feature simply stops; the plugin
 * keeps running its free modules. Pure/deterministic given `state` + `now`, so
 * it unit-tests without the network.
 */
final class Entitlement
{
    private LicenseStore $store;

    public function __construct(LicenseStore $store)
    {
        $this->store = $store;
    }

    public static function for(string $slug): self
    {
        return new self(new LicenseStore($slug));
    }

    public static function isPro(string $slug): bool
    {
        return self::for($slug)->pro();
    }

    /** @return array<string,mixed> presentation-ready state for /state + UI */
    public static function state(string $slug): array
    {
        return self::for($slug)->compute();
    }

    public function pro(?int $now = null): bool
    {
        return (bool) $this->compute($now)['pro'];
    }

    /**
     * @return array{pro:bool,status:string,reason:?string,expiresAt:?int,inGrace:bool,nextCheckAt:?int,licensed:bool}
     */
    public function compute(?int $now = null): array
    {
        $now   = $now ?? time();
        $state = $this->store->state();
        $has   = $this->store->hasToken();

        $status      = (string) ($state['status'] ?? ($has ? 'unknown' : 'free'));
        $reason      = isset($state['reason']) ? (string) $state['reason'] : null;
        $expiresAt   = isset($state['expiresAt']) && $state['expiresAt'] !== null ? (int) $state['expiresAt'] : null;
        $lastVerify  = isset($state['lastVerifiedAt']) ? (int) $state['lastVerifiedAt'] : 0;
        $nextCheck   = isset($state['nextCheckAt']) ? (int) $state['nextCheckAt'] : 0;
        $grace       = isset($state['offlineGraceSeconds']) ? (int) $state['offlineGraceSeconds'] : 0;

        $out = [
            'pro'         => false,
            'status'      => $status,
            'reason'      => $reason,
            'expiresAt'   => $expiresAt,
            'inGrace'     => false,
            'nextCheckAt' => $nextCheck ?: null,
            'licensed'    => $has,
        ];

        // No token, or the server rejected us → free. (expiresAt=null = lifetime.)
        if (!$has || $status !== 'active') {
            return $out;
        }
        if ($expiresAt !== null && $expiresAt < $now) {
            $out['status'] = 'expired';
            $out['reason'] = $reason ?? 'license_expired';

            return $out;
        }

        // Verified recently enough → entitled outright.
        if ($nextCheck > 0 && $now < $nextCheck) {
            $out['pro'] = true;

            return $out;
        }

        // Verify overdue: stay entitled while inside the offline grace window.
        if ($lastVerify > 0 && $grace > 0 && ($now - $lastVerify) < $grace) {
            $out['pro']     = true;
            $out['inGrace'] = true;

            return $out;
        }

        // Active but grace exhausted — hold Pro back until the next verify
        // refreshes the timers. Site keeps working on free features.
        return $out;
    }
}
