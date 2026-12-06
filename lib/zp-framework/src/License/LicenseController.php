<?php

namespace Zpdock\Framework\License;

use Zpdock\Framework\Updates\Cache as UpdatesCache;

/**
 * REST for licensing at `<slug>/v1/license` — mirrors SettingsController's auth
 * (manage_options + the standard wp_rest nonce) for reading; licence *changes*
 * (activate, deactivate, Check now) need the capability the
 * `zpdock_framework/license_capability` filter names, `manage_options` unfiltered
 * (features/license.md "license capability"). Thin: it delegates every
 * lifecycle action to LicenseManager and only ever returns the non-secret
 * entitlement state (the token/key never leave the server).
 *
 * Also injects a `license` block into `<slug>/v1/state` (via the `<slug>_state`
 * filter) so the admin UI can render on first paint without a second request.
 */
final class LicenseController
{
    /** Manual re-check throttle. Long enough that a frustrated click is not a load test. */
    private const RECHECK_THROTTLE = 600;

    /** Who may read the licence card, and who changes it when nothing filters. */
    private const READ_CAPABILITY = 'manage_options';

    private string $slug;
    private string $ns;
    private LicenseManager $manager;

    public function __construct(string $slug, ?LicenseManager $manager = null, array $config = [])
    {
        $this->slug    = $slug;
        $this->ns      = "{$slug}/v1";
        $this->manager = $manager ?? new LicenseManager($slug, null, null, $config);
    }

    public function register(): void
    {
        add_action('rest_api_init', [$this, 'routes']);
        add_filter("{$this->slug}_state", [$this, 'injectState']);
        // Cron target for the re-verify scheduled by LicenseManager.
        add_action($this->manager->cronHook(), [$this->manager, 'runScheduledVerify']);
        // …and re-arm it when it is missing. `scheduleVerify()` was only ever called
        // from `activate()`, so a site that lost its cron entry (migration, a plugin
        // that flushes the cron array, a restored database) stopped re-verifying
        // forever and slid out of the grace window with no way back.
        add_action('init', [$this->manager, 'ensureScheduled'], 20);
    }

    public function routes(): void
    {
        $auth   = [$this, 'can'];
        $change = [$this, 'canChange'];

        register_rest_route($this->ns, '/license', [
            [
                'methods'             => 'GET',
                'callback'            => [$this, 'get'],
                'permission_callback' => $auth,
            ],
            [
                'methods'             => 'POST',
                'callback'            => [$this, 'activate'],
                'permission_callback' => $change,
            ],
            [
                'methods'             => 'DELETE',
                'callback'            => [$this, 'deactivate'],
                'permission_callback' => $change,
            ],
        ]);

        // "Check now": the recovery path for a site whose state is stale because cron is
        // broken or a rate-limited verify was held. Without it the only way back was to
        // deactivate and re-activate, which burns an activation slot.
        register_rest_route($this->ns, '/license/verify', [
            [
                'methods'             => 'POST',
                'callback'            => [$this, 'recheck'],
                'permission_callback' => $change,
            ],
        ]);
    }

    /** Reading the licence card (`GET <slug>/v1/license`). Never filtered. */
    public function can(): bool
    {
        return current_user_can(self::READ_CAPABILITY);
    }

    /** Changing the licence: activate, deactivate (forced or not), Check now. */
    public function canChange(): bool
    {
        return self::canManage($this->slug);
    }

    /**
     * The capability licence changes need for `$slug`. Unfiltered it is
     * `manage_options`, the read capability, so nothing changes; a site that must
     * show the licence card to users who may not touch it (the public demo site)
     * points it at a capability those users lack. Anything but a non-empty string
     * from a filter falls back to the default rather than to "nobody" or "anyone".
     */
    public static function capability(string $slug): string
    {
        $cap = apply_filters('zpdock_framework/license_capability', self::READ_CAPABILITY, $slug);

        return is_string($cap) && $cap !== '' ? $cap : self::READ_CAPABILITY;
    }

    /** Whether the current user may change `$slug`'s licence — the `canManage` field. */
    public static function canManage(string $slug): bool
    {
        return current_user_can(self::capability($slug));
    }

    public function get()
    {
        return rest_ensure_response(self::snapshot($this->slug));
    }

    /**
     * The non-secret licence state for `$slug` — exactly the `GET <slug>/v1/license`
     * body. Shared by the route and the ZP Dock Licences section so the two cannot
     * drift (features/dock-licenses.md). Never the key, never the token; not the
     * `updates` diagnostics `/state` adds. `canManage` is for the current user, so
     * the snapshot is per-request, never cacheable across users.
     *
     * @return array<string,mixed>
     */
    public static function snapshot(string $slug): array
    {
        $manager = new LicenseManager($slug);

        return Entitlement::for($slug)->compute() + self::metaFor($slug, $manager);
    }

    public function activate(\WP_REST_Request $req)
    {
        $body = $req->get_json_params();
        $key  = is_array($body) && isset($body['licenseKey']) ? (string) $body['licenseKey'] : '';

        $result = $this->manager->activate($key);
        if (empty($result['ok'])) {
            // A refusal we can retry (gateway down, rate limited) is a 503, not a 400:
            // the difference is what the UI tells the customer to do next.
            $status = !empty($result['retryable']) ? 503 : 400;

            return new \WP_Error(
                'zpdock_license_' . ($result['reason'] ?? 'error'),
                (string) ($result['message'] ?? 'Activation failed.'),
                ['status' => $status, 'renewUrl' => $result['renewUrl'] ?? '', 'reason' => $result['reason'] ?? '']
            );
        }

        return rest_ensure_response(($result['state'] ?? []) + $this->meta());
    }

    /** `?force=1` disconnects locally even when the server refuses — see the UI warning. */
    public function deactivate(\WP_REST_Request $req)
    {
        $result = $this->manager->deactivate((string) $req->get_param('force') === '1');
        if (empty($result['ok'])) {
            return new \WP_Error(
                'zpdock_license_' . ($result['reason'] ?? 'deactivate_failed'),
                (string) ($result['message'] ?? 'Could not release this site.'),
                ['status' => !empty($result['retryable']) ? 503 : 409, 'reason' => $result['reason'] ?? '']
            );
        }

        return rest_ensure_response(($result['state'] ?? []) + $this->meta());
    }

    public function recheck()
    {
        $throttle = "zpdock_{$this->slug}_license_recheck";
        $until    = (int) get_transient($throttle);
        if ($until > time()) {
            return new \WP_Error(
                'zpdock_license_throttled',
                'This site was checked a moment ago. Try again shortly.',
                ['status' => 429, 'retryAfter' => $until - time()]
            );
        }
        set_transient($throttle, time() + self::RECHECK_THROTTLE, self::RECHECK_THROTTLE);
        // "Check now" means the update answer too, not only the license.
        UpdatesCache::forget($this->slug);

        return rest_ensure_response($this->manager->verify() + $this->meta());
    }

    /** @param array<string,mixed> $payload */
    public function injectState(array $payload): array
    {
        $payload['license'] = $this->manager->entitlement()->compute() + $this->meta();
        // Diagnostics only (updates spec "Cache and failure"): when the feed was last
        // asked and why it answered nothing — never surfaced as an admin error.
        $updates = (new UpdatesCache($this->slug))->get();
        $payload['license']['updates'] = [
            'checkedAt' => $updates['checkedAt'] ?? null,
            'lastError' => $updates['lastError'] ?? null,
        ];

        return $payload;
    }

    /** Non-secret display extras merged onto the entitlement state. */
    private function meta(): array
    {
        return self::metaFor($this->slug, $this->manager);
    }

    private static function metaFor(string $slug, LicenseManager $manager): array
    {
        $state = $manager->store()->state();

        return [
            'keyMasked' => isset($state['keyMasked']) ? (string) $state['keyMasked'] : '',
            'domain'    => $manager->store()->domain(),
            'renewUrl'  => isset($state['renewUrl']) ? (string) $state['renewUrl'] : '',
            // What the last non-verdict failure was, so the UI can say "we could not
            // reach the licensing service" instead of implying the license is bad.
            'lastError' => isset($state['lastError']) ? (string) $state['lastError'] : '',
            // Whether this user may change the licence, so a UI hides what would 403.
            'canManage' => self::canManage($slug),
        ];
    }
}
