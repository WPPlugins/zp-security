<?php

namespace Zpdock\Framework\License;

use Zpdock\Framework\Storage\Crypto;

/**
 * Per-plugin persistence for licensing. Three options, all autoload=off:
 *
 * - `zpdock_{slug}_license`          cached, non-secret state (status, expiry, timers)
 * - `zpdock_{slug}_license_token`    the ZPA activation token, ENCRYPTED at rest
 * - `zpdock_{slug}_installation_id`  a stable per-install UUID (activation binding)
 *
 * The plaintext token is only ever read here to send as a bearer; it is never
 * returned by any endpoint or written into `zpdock_{slug}_license` (blueprint §15).
 */
final class LicenseStore
{
    /** Seconds after which a state lock is treated as abandoned. */
    private const LOCK_TTL = 30;

    private string $stateOption;
    private string $tokenOption;
    private string $installOption;

    public function __construct(string $slug)
    {
        $this->stateOption   = "zpdock_{$slug}_license";
        $this->tokenOption   = "zpdock_{$slug}_license_token";
        $this->installOption = "zpdock_{$slug}_installation_id";
    }

    /**
     * Non-secret cached state. Shape:
     * {status,reason,keyMasked,expiresAt,lastVerifiedAt,nextCheckAt,offlineGraceSeconds}
     *
     * @return array<string,mixed>
     */
    public function state(): array
    {
        $data = get_option($this->stateOption, []);

        return is_array($data) ? $data : [];
    }

    /** @param array<string,mixed> $state */
    public function saveState(array $state): void
    {
        update_option($this->stateOption, $state, false);
    }

    /**
     * Merge a partial update over the stored state (e.g. after a verify).
     *
     * Read-modify-write under a best-effort lock: concurrent verifies (most likely
     * *during* a 429 storm, when several requests retry at once) could otherwise clobber
     * fresh timers with a stale read. The lock is advisory — a writer that cannot take it
     * still writes, re-reading first, so a lock left behind by a fatal error can never
     * silently drop a license update. Last writer wins.
     */
    public function mergeState(array $patch): array
    {
        return $this->locked(function () use ($patch) {
            $state = array_merge($this->state(), $patch);
            $this->saveState($state);

            return $state;
        });
    }

    public function clearState(): void
    {
        delete_option($this->stateOption);
    }

    /** Store the ZPA token encrypted. Empty string clears it. */
    public function saveToken(string $token): void
    {
        if ($token === '') {
            delete_option($this->tokenOption);

            return;
        }
        update_option($this->tokenOption, Crypto::encrypt($token), false);
    }

    /** Decrypt and return the stored token, or '' when none / undecryptable. */
    public function token(): string
    {
        $blob = (string) get_option($this->tokenOption, '');
        if ($blob === '') {
            return '';
        }
        try {
            return Crypto::decrypt($blob);
        } catch (\Throwable $e) {
            // Salts changed (site moved/cloned) — treat as unlicensed; the user
            // reactivates. Never fatal on a corrupt/foreign blob.
            return '';
        }
    }

    public function hasToken(): bool
    {
        return (string) get_option($this->tokenOption, '') !== '';
    }

    public function clearToken(): void
    {
        delete_option($this->tokenOption);
    }

    /**
     * Stable installation id, lazily created on first read.
     *
     * Created with `add_option`, never `update_option`: the insert fails for whoever
     * loses the race, and that caller then reads the winner's id. Two ids for one site
     * means two activations, i.e. a burned slot on a one-site license.
     */
    public function installationId(): string
    {
        $id = (string) get_option($this->installOption, '');
        if ($id !== '') {
            return $id;
        }

        $fresh = function_exists('wp_generate_uuid4') ? wp_generate_uuid4() : bin2hex(random_bytes(16));
        if (!add_option($this->installOption, $fresh, '', false)) {
            return (string) get_option($this->installOption, $fresh);
        }

        return $fresh;
    }

    /**
     * Runs `$fn` while holding an advisory lock on this plugin's license state.
     * `add_option` is the primitive because it is an INSERT: it fails, rather than
     * overwrites, when another process already holds the lock. A lock older than
     * `LOCK_TTL` is assumed to belong to a request that died and is taken over.
     *
     * @template T
     * @param callable():T $fn
     * @return T
     */
    private function locked(callable $fn)
    {
        $lock     = $this->stateOption . '_lock';
        $acquired = add_option($lock, time(), '', false);

        if (!$acquired) {
            $heldSince = (int) get_option($lock, 0);
            if ($heldSince > 0 && (time() - $heldSince) > self::LOCK_TTL) {
                delete_option($lock);
                $acquired = add_option($lock, time(), '', false);
            }
        }

        try {
            return $fn();
        } finally {
            if ($acquired) {
                delete_option($lock);
            }
        }
    }

    /** Normalized site domain used for activation (host only, no scheme/www). */
    public function domain(): string
    {
        $host = (string) wp_parse_url(home_url('/'), PHP_URL_HOST);
        $host = strtolower($host);

        return preg_replace('/^www\./', '', $host) ?: $host;
    }

    /** Wipe everything (deactivate / uninstall). */
    public function clearAll(): void
    {
        $this->clearState();
        $this->clearToken();
    }
}
