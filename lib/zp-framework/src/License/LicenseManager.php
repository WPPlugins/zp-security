<?php

namespace Zpdock\Framework\License;

use Zpdock\Framework\Updates\Cache as UpdatesCache;

/**
 * Orchestrates the license lifecycle for one plugin: talks to the zpdock
 * gateway via DockClient, persists non-secret state + the encrypted token via
 * LicenseStore, and answers "am I entitled?" via Entitlement.
 *
 * Resilience contract (wire contract §5, `docs/reference/license-wire-contract.md`):
 * - Stored status changes **only** on a 401/403 carrying a reason from the verdict
 *   vocabulary. Every other answer — 429, 400, ≥500, timeout, a non-JSON 200 — is
 *   transport noise: the state stands and the offline grace window covers it.
 *   `LicenseResponse` is the single place that decision is made.
 * - A business rejection (revoked/expired/suspended) flips status so Entitlement
 *   degrades the site to free on the next request.
 */
final class LicenseManager
{
    private string $slug;
    private LicenseStore $store;
    private DockClient $client;
    /** @var array{version?:string} */
    private array $config;

    public const CRON_HOOK = 'zpdock_%s_license_verify';
    /** Verify twice per server interval, so an opportunistic cron cannot overshoot into grace. */
    public const CRON_SCHEDULE = 'twicedaily';

    /** One verify at a time per site; a stampede would only race itself. */
    private const IN_FLIGHT_TTL = 60;

    /**
     * @param array{version?:string} $config licensing config from `Plugin::boot`
     */
    public function __construct(string $slug, ?LicenseStore $store = null, ?DockClient $client = null, array $config = [])
    {
        $this->slug   = $slug;
        $this->store  = $store ?? new LicenseStore($slug);
        $this->client = $client ?? new DockClient();
        $this->config = $config;
    }

    public function store(): LicenseStore
    {
        return $this->store;
    }

    public function entitlement(): Entitlement
    {
        return new Entitlement($this->store);
    }

    public function cronHook(): string
    {
        return sprintf(self::CRON_HOOK, $this->slug);
    }

    /**
     * Activate a license key on this site.
     *
     * @return array{ok:bool,state?:array<string,mixed>,reason?:string,message?:string,renewUrl?:string,retryable?:bool}
     */
    public function activate(string $licenseKey): array
    {
        $licenseKey = trim($licenseKey);
        if ($licenseKey === '') {
            return ['ok' => false, 'reason' => 'invalid_license', 'message' => 'Enter a license key.', 'retryable' => false];
        }

        $res = $this->client->activate(
            $licenseKey,
            $this->slug,
            $this->store->domain(),
            $this->store->installationId(),
            $this->versions()
        );
        $verdict = LicenseResponse::classify($res, 'activate');

        // 409 `already_active` is a success with a different status code: this install
        // already holds the activation and the server re-issued its token, so a restored
        // backup or a re-entered key recovers instead of being told the key is invalid.
        if ($verdict['kind'] === LicenseResponse::KIND_OK || $verdict['kind'] === LicenseResponse::KIND_REISSUE) {
            $this->adopt($licenseKey, is_array($res) ? $res : []);

            return ['ok' => true, 'state' => $this->entitlement()->compute()];
        }

        if ($verdict['kind'] === LicenseResponse::KIND_VERDICT) {
            // The key really was refused — record it so the UI can explain why.
            $this->store->mergeState(['status' => $verdict['newStatus'], 'reason' => $verdict['reason'], 'lastError' => null]);
        } else {
            // Transport: a gateway 502 during activation is "try again", not "bad key".
            $this->store->mergeState(['lastError' => $verdict['reason']]);
        }

        return [
            'ok'        => false,
            'reason'    => $verdict['reason'] ?: 'invalid_license',
            'message'   => $verdict['message'] ?: 'Activation failed.',
            'renewUrl'  => $verdict['renewUrl'],
            'retryable' => $verdict['kind'] === LicenseResponse::KIND_HOLD,
        ];
    }

    /**
     * Periodic (and manual) re-verify. Updates timers on success, degrades on a
     * verdict, holds steady on anything else.
     *
     * @return array<string,mixed> the recomputed entitlement state
     */
    public function verify(): array
    {
        // Resolve the plaintext token first: `hasToken()` only proves a ciphertext blob
        // exists, and a site that was cloned or had its salts rotated cannot decrypt it.
        // Sending a bearer-less verify would earn a 401 and de-Pro the site for what is
        // really "re-activate needed".
        $token = $this->store->token();
        if ($token === '') {
            if ($this->store->hasToken()) {
                $this->store->clearToken();
                $this->store->mergeState(['status' => 'invalid', 'reason' => 'token_unreadable']);
                // A status move like any other (`dropUpdatesIfMoved`): no offer outlives it.
                UpdatesCache::forget($this->slug);
            }

            return $this->entitlement()->compute();
        }

        $statusBefore = (string) ($this->store->state()['status'] ?? '');

        $inFlight = "zpdock_{$this->slug}_license_verifying";
        if (get_transient($inFlight)) {
            return $this->entitlement()->compute();
        }
        set_transient($inFlight, 1, self::IN_FLIGHT_TTL);

        try {
            $res     = $this->client->verify($token, $this->slug, $this->store->domain(), $this->store->installationId(), $this->versions());
            $verdict = LicenseResponse::classify($res, 'verify');

            if ($verdict['kind'] === LicenseResponse::KIND_OK) {
                $this->store->mergeState(LicenseResponse::sanitize([
                    'status'              => $res['status'] ?? null,
                    'expiresAt'           => array_key_exists('expiresAt', $res) ? $res['expiresAt'] : LicenseResponse::ABSENT,
                    'nextCheckAt'         => $res['nextCheckAt'] ?? null,
                    'offlineGraceSeconds' => $res['offlineGraceSeconds'] ?? null,
                ]) + ['reason' => null, 'lastError' => null, 'lastVerifiedAt' => time()]);
                $this->dropUpdatesIfMoved($statusBefore);

                return $this->entitlement()->compute();
            }

            if ($verdict['kind'] === LicenseResponse::KIND_VERDICT) {
                $this->store->mergeState([
                    'status'    => $verdict['newStatus'],
                    'reason'    => $verdict['reason'],
                    'renewUrl'  => $verdict['renewUrl'],
                    'lastError' => null,
                ]);
                $this->dropUpdatesIfMoved($statusBefore);

                return $this->entitlement()->compute();
            }

            // Hold: 429, 400, ≥500, an unreadable body. Status is untouched on purpose —
            // this is the case that used to cost a paying site its Pro for a day.
            $this->store->mergeState(['lastError' => $verdict['reason'], 'lastErrorAt' => time()]);

            return $this->entitlement()->compute();
        } finally {
            delete_transient($inFlight);
        }
    }

    /**
     * Release this activation slot and wipe local licensing state.
     *
     * Only ever clears local state when the server agrees, or when the caller forces it:
     * clearing after a refusal leaks the activation slot with no way to get it back.
     *
     * @return array{ok:bool,state:array<string,mixed>,reason?:string,message?:string,retryable?:bool}
     */
    public function deactivate(bool $force = false): array
    {
        $token = $this->store->token();
        if ($token !== '') {
            $verdict = LicenseResponse::classify(
                $this->client->deactivate($token, $this->slug, $this->store->domain(), $this->store->installationId()),
                'deactivate'
            );

            // A token the server does not recognise frees nothing — there is no slot to
            // lose, so clearing locally is right. Any other refusal is the server saying
            // "this activation is not yours to release".
            $refused = $verdict['kind'] !== LicenseResponse::KIND_OK
                && !($verdict['kind'] === LicenseResponse::KIND_VERDICT && $verdict['reason'] === 'invalid_activation_token');

            if ($refused && !$force) {
                $this->store->mergeState(['lastError' => $verdict['reason'], 'lastErrorAt' => time()]);

                return [
                    'ok'        => false,
                    'state'     => $this->entitlement()->compute(),
                    'reason'    => $verdict['reason'] ?: 'deactivate_failed',
                    'message'   => $verdict['message'] ?: 'The licensing service refused to release this site.',
                    'retryable' => $verdict['kind'] === LicenseResponse::KIND_HOLD,
                ];
            }
        }

        $this->store->clearAll();
        // No license, no offer left behind (updates spec, drop list).
        UpdatesCache::forget($this->slug);
        $this->unscheduleVerify();
        $this->fireSynced();

        return ['ok' => true, 'state' => $this->entitlement()->compute()];
    }

    /** Cron callback. */
    public function runScheduledVerify(): void
    {
        if ($this->store->hasToken()) {
            $this->verify();
            $this->fireSynced();
        }
    }

    /**
     * Notify the plugin that entitlement was (re)synced, so it can reconcile
     * Pro artifacts that aren't re-derived per request — e.g. zp-speed's Turbo
     * drop-in. Fires `<slug>/entitlement_synced` with the current Pro boolean.
     */
    private function fireSynced(): void
    {
        do_action("{$this->slug}/entitlement_synced", $this->entitlement()->pro());
    }

    /**
     * Schedule the re-verify at **half** the server's interval. At one-for-one an
     * opportunistic WP-Cron on a quiet site drifts past `nextCheckAt` every day, so a
     * healthy install spends its afternoons showing the offline-grace badge.
     */
    public function scheduleVerify(): void
    {
        if (!wp_next_scheduled($this->cronHook())) {
            wp_schedule_event(time() + $this->recheckInterval(), self::CRON_SCHEDULE, $this->cronHook());
        }
    }

    /** Re-arm a schedule that was lost (cron cleared, migration, plugin re-activated). */
    public function ensureScheduled(): void
    {
        if ($this->store->hasToken()) {
            $this->scheduleVerify();
        }
    }

    public function unscheduleVerify(): void
    {
        $ts = wp_next_scheduled($this->cronHook());
        if ($ts) {
            wp_unschedule_event($ts, $this->cronHook());
        }
    }

    /** Half the server-steered interval, clamped to something sane. */
    private function recheckInterval(): int
    {
        $state = $this->store->state();
        $next  = isset($state['nextCheckAt']) ? (int) $state['nextCheckAt'] : 0;
        $last  = isset($state['lastVerifiedAt']) ? (int) $state['lastVerifiedAt'] : 0;
        $span  = $next > $last && $last > 0 ? $next - $last : DAY_IN_SECONDS;

        return (int) max(HOUR_IN_SECONDS, min(DAY_IN_SECONDS, $span / 2));
    }

    /** Store the token + timers from an activate (or a 409 re-issue) response. */
    private function adopt(string $licenseKey, array $res): void
    {
        $this->store->saveToken((string) ($res['activationToken'] ?? ''));
        $this->store->saveState(LicenseResponse::sanitize([
            'status'              => $res['status'] ?? null,
            'expiresAt'           => array_key_exists('expiresAt', (array) ($res['license'] ?? [])) ? $res['license']['expiresAt'] : LicenseResponse::ABSENT,
            'nextCheckAt'         => $res['nextCheckAt'] ?? null,
            'offlineGraceSeconds' => $res['offlineGraceSeconds'] ?? null,
        ]) + [
            'reason'         => null,
            'lastError'      => null,
            'keyMasked'      => self::mask($licenseKey),
            'lastVerifiedAt' => time(),
        ]);

        // A buyer who just activated must not wait out a 12 h "not entitled" answer for
        // the update they bought (updates spec, drop list).
        UpdatesCache::forget($this->slug);

        $this->scheduleVerify();
        $this->fireSynced();
    }

    /**
     * A verify that moved the stored status (renewed, expired, revoked…) invalidates
     * whatever the update check last concluded under the old one.
     */
    private function dropUpdatesIfMoved(string $statusBefore): void
    {
        if ((string) ($this->store->state()['status'] ?? '') !== $statusBefore) {
            UpdatesCache::forget($this->slug);
        }
    }

    /**
     * Versions to report. The framework never reads a plugin's constant — the plugin
     * declares its own version through `Plugin::boot(['license' => ['version' => …]])`.
     * Hardcoding one plugin's constant meant four of five licensed plugins sent nothing
     * and zp-security reported zp-speed's version.
     *
     * @return array{pluginVersion?:string,wordpressVersion?:string}
     */
    private function versions(): array
    {
        $v = [];
        if (!empty($this->config['version'])) {
            $v['pluginVersion'] = (string) $this->config['version'];
        }
        if (function_exists('get_bloginfo')) {
            $v['wordpressVersion'] = get_bloginfo('version');
        }

        return $v;
    }

    /**
     * `LIC1-<publicId>-••••`. Everything after the second `-` goes, because a LIC1
     * signature is base64url and contains `-` about half the time — masking only the
     * last dash-segment rendered those keys nearly in full on every admin page.
     */
    public static function mask(string $key): string
    {
        $parts = explode('-', trim($key), 3);
        if (count($parts) < 3 || $parts[0] === '' || $parts[1] === '') {
            return '••••';
        }

        return "{$parts[0]}-{$parts[1]}-••••";
    }
}
