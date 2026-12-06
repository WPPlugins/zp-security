<?php

namespace Zpdock\Security\Rest;

use Zpdock\Framework\Plugin;
use Zpdock\Security\Guard\Lockouts;
use Zpdock\Security\Log\Events;
use Zpdock\Security\Log\Pruner;
use Zpdock\Security\Modules\IntegrityScan;
use Zpdock\Security\Rules\Store as RulesStore;
use Zpdock\Security\Schema;
use Zpdock\Security\Support\Edition;

/**
 * Plugin-owned REST under `zp-security/v1` (the framework already provides
 * /state, /settings, /modules, /license). Adds the lockouts/events/scan routes
 * and injects the lockouts/events/activity/scan/summary blocks into /state via
 * the `zp-security_state` filter. All routes: manage_options + wp_rest nonce.
 *
 * ip-rules' routes are NOT here: a Pro module registers its own from its
 * register(), so a dormant module has none (Rules\Routes); only its /state
 * block is injected here, unconditionally.
 *
 * Status: lockouts (M1) and the activity log (`activity-log`) are real —
 * /events is one windowed route for both tiers. /events/export, the in-place
 * Pro branch (403 `zpdock_pro_required` on Free), lives in ProController since
 * `security-wporg`: the Lite build drops that file, so the route is absent there
 * (features/activity-log.md "REST"). Nothing here asks the licence: the window
 * is the site's retention setting in both builds (`security-review-round1`), and
 * whether the export button shows is ProController's answer, asked only when that
 * file is in the build. The scanner is not in
 * this release (`honest-shells`, 2026-10-29): GET /scan and /state.scan answer
 * the not-available shape, POST /scan refuses with 501 — no route invents a
 * finding, a run time or a job.
 */
final class Controller
{
    private const NS = 'zp-security/v1';

    private Plugin $plugin;

    public function __construct(Plugin $plugin)
    {
        $this->plugin = $plugin;
    }

    public function register(): void
    {
        add_filter('zp-security_state', [$this, 'injectState']);
        add_action('rest_api_init', [$this, 'routes']);
    }

    public function routes(): void
    {
        $auth = static fn() => current_user_can('manage_options');

        register_rest_route(self::NS, '/lockouts', [
            'methods' => 'GET', 'callback' => [$this, 'listLockouts'], 'permission_callback' => $auth,
        ]);
        register_rest_route(self::NS, '/lockouts/(?P<id>\d+)', [
            'methods' => 'DELETE', 'callback' => [$this, 'releaseLockout'], 'permission_callback' => $auth,
        ]);

        register_rest_route(self::NS, '/events', [
            'methods' => 'GET', 'callback' => [$this, 'listEvents'], 'permission_callback' => $auth,
            'args'    => self::eventArgs(true),
        ]);

        // Not in this release: GET answers the not-available shape, POST refuses.
        // There is no /scan/dismiss — there is nothing to dismiss.
        register_rest_route(self::NS, '/scan', [
            ['methods' => 'GET',  'callback' => [$this, 'getScan'],   'permission_callback' => $auth],
            ['methods' => 'POST', 'callback' => [$this, 'startScan'], 'permission_callback' => $auth],
        ]);
    }

    /**
     * Inject the extra /state blocks the admin UI reads on load. license is
     * added separately by the framework's LicenseController.
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public function injectState(array $payload): array
    {
        $lockouts = $this->lockoutsBlock();
        $activity = $this->activityBlock();
        $logOk    = (bool) $activity['table_ok'];

        $payload['lockouts'] = $lockouts;
        $payload['events']   = $logOk ? $this->safeEvents([], $this->windowFrom(), 1, 20)['events'] : [];
        $payload['activity'] = $activity;
        $payload['scan']     = $this->scanBlock();
        $payload['ip_rules'] = $this->ipRulesBlock($logOk);
        $payload['summary']  = $this->summaryBlock($payload, $lockouts, $logOk);

        return $payload;
    }

    // --- lockouts (M1 — real) ----------------------------------------------

    /**
     * Active lockouts from the guard's table, but only while the module is on —
     * a disabled login-guard enforces nothing, so it must report none.
     *
     * @return array<int,array<string,mixed>>
     */
    private function lockoutsBlock(): array
    {
        if (!$this->moduleEnabled('login-guard')) {
            return [];
        }
        try {
            return (new Lockouts())->active();
        } catch (\Throwable $e) {
            return []; // table not installed yet
        }
    }

    // --- activity log (activity-log — real) ---------------------------------

    /**
     * /state.activity — what the Activity screen's banners, the Retention
     * field and the export button read. `table_ok` re-creates a missing table
     * once (Schema::eventsTableOk()); `rows` / `last_prune_at` come from the
     * pruner's status option, never a live COUNT. Answers with the module off.
     * `window_days` is the retention setting itself, in both builds. `export` is
     * true only where the export route exists and the site is entitled.
     *
     * @return array<string,mixed>
     */
    private function activityBlock(): array
    {
        $status    = Pruner::status();
        $retention = Pruner::retentionDays($this->plugin->store());

        return [
            'rows'           => isset($status['rows']) ? (int) $status['rows'] : null,
            'last_prune_at'  => isset($status['at']) ? (int) $status['at'] : null,
            'retention_days' => $retention,
            'window_days'    => $retention,
            'cap'            => Events::CAP,
            'table_ok'       => Schema::eventsTableOk(),
            'module_on'      => $this->moduleEnabled('activity-log'),
            'export'         => Edition::has(ProController::class) && ProController::exportAllowed(),
        ];
    }

    // --- ip-rules (the Pro module's one unconditional surface) ----------------

    /**
     * /state.ip_rules — injected here, not by the module, because a dormant
     * (Free / lapsed) module registers nothing and the locked Access tab still
     * shows how many rules are kept. Counts come from the list (expired
     * excluded, no write); `blocked_24h` counts `ip.blocked` rows on the events
     * table, 0 when the table is gone — and 0 with activity-log off, since no
     * row is written then (the tab reads `activity.module_on` to say so).
     * The Lite build has no ip-rules (`lite.json` drops Modules/IpRules.php and
     * inc/Rules/): zeros, and nothing is read.
     *
     * @return array{count:int,deny_count:int,allow_count:int,blocked_24h:int}
     */
    private function ipRulesBlock(bool $logOk): array
    {
        if (!Edition::has(RulesStore::class)) {
            return ['count' => 0, 'deny_count' => 0, 'allow_count' => 0, 'blocked_24h' => 0];
        }
        $now     = time();
        $blocked = $logOk
            ? (int) $this->safeEvents(['type' => 'ip.blocked'], $now - DAY_IN_SECONDS, 1, 1)['total']
            : 0;

        return RulesStore::counts($now) + ['blocked_24h' => $blocked];
    }

    /** The shown window's lower bound: now − retention_days. */
    private function windowFrom(): int
    {
        return time() - Pruner::retentionDays($this->plugin->store()) * DAY_IN_SECONDS;
    }

    /**
     * Events::query() answering an empty page instead of a DB error when the
     * table is gone (the `table_ok` banner says so).
     *
     * @param array<string,mixed> $filters
     * @return array{events:array<int,array<string,mixed>>,total:int}
     */
    private function safeEvents(array $filters, int $from, int $page, int $perPage): array
    {
        global $wpdb;
        $suppress = $wpdb->suppress_errors(true);
        try {
            return (new Events())->query($filters, $from, $page, $perPage);
        } catch (\Throwable $e) {
            return ['events' => [], 'total' => 0];
        } finally {
            $wpdb->suppress_errors($suppress);
        }
    }

    /**
     * Registered `args` for /events and /events/export: WP validates them, so a
     * bad value is WP's 400, never a clamp invented here.
     *
     * @return array<string,array<string,mixed>>
     */
    public static function eventArgs(bool $paged): array
    {
        $args = [
            'type'     => ['type' => 'string', 'pattern' => '^[a-z0-9._]{1,48}$'],
            'user'     => ['type' => 'string', 'maxLength' => 60],
            'ip'       => [
                'type'              => 'string',
                'maxLength'         => 45,
                'validate_callback' => [self::class, 'validateIp'],
            ],
            'severity' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 3],
            'from'     => ['type' => 'integer', 'minimum' => 0],
            'to'       => ['type' => 'integer', 'minimum' => 0],
        ];
        if ($paged) {
            $args['page']     = ['type' => 'integer', 'minimum' => 1, 'default' => 1];
            $args['per_page'] = ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 20];
        }

        return $args;
    }

    /**
     * The IP filter is an address or the start of one; a leading wildcard (or
     * any non-address character) is refused with a 400, so nobody can ask for
     * a `LIKE '%x'` scan.
     *
     * @param mixed $value
     * @return true|\WP_Error
     */
    public static function validateIp($value, $req = null, string $param = 'ip')
    {
        $value = is_string($value) ? trim($value) : '';
        if ($value === '') {
            return true;
        }
        if (Events::isLeadingWildcard($value) || !preg_match('/^[0-9A-Fa-f:.]{1,45}$/', $value)) {
            return new \WP_Error(
                'rest_invalid_param',
                __('The IP filter is an address or the start of one — no wildcards.', 'zp-security'),
                ['status' => 400, 'params' => [$param => 'prefix only']]
            );
        }

        return true;
    }

    /**
     * Filters from a validated request, `from` clamped to the shown window.
     * Public for ProController's export, which reads the same filters.
     *
     * @return array{0:array<string,mixed>,1:int}
     */
    public function filtersFrom(\WP_REST_Request $req): array
    {
        $filters = [
            'type'     => (string) ($req->get_param('type') ?? ''),
            'user'     => (string) ($req->get_param('user') ?? ''),
            'ip'       => trim((string) ($req->get_param('ip') ?? '')),
            'severity' => $req->get_param('severity') === null ? null : (int) $req->get_param('severity'),
            'to'       => $req->get_param('to') === null ? null : (int) $req->get_param('to'),
        ];
        $from = max($this->windowFrom(), (int) ($req->get_param('from') ?? 0));

        return [$filters, $from];
    }

    // --- scan (not in this release — `honest-shells`) -----------------------

    /**
     * The scanner's whole answer until `integrity-scan` ships: it says what is
     * true — not available — and carries no findings, no last run, no progress
     * and no job, so no client can render an invented result.
     *
     * @return array{available:false,status:'unavailable',reason:string}
     */
    private function scanBlock(): array
    {
        return [
            'available' => false,
            'status'    => 'unavailable',
            'reason'    => IntegrityScan::NOT_IN_RELEASE,
        ];
    }

    /**
     * @param array<string,mixed> $payload
     * @param array<int,array<string,mixed>> $lockouts
     * @return array<string,mixed>
     */
    private function summaryBlock(array $payload, array $lockouts, bool $logOk): array
    {
        // Count the hardening tweaks currently on (from merged settings). A
        // disabled module enforces nothing, so its count reads 0.
        $settings = is_array($payload['settings'] ?? null) ? $payload['settings'] : [];
        $hardening = is_array($settings['hardening'] ?? null) ? $settings['hardening'] : [];
        // A `delete_readme` stored before 1.0.3 is no tweak any more (Hardening).
        unset($hardening['delete_readme']);
        $total     = count($hardening) ?: 6;

        $moduleOn = false;
        foreach ((array) ($payload['modules'] ?? []) as $m) {
            if (($m['id'] ?? '') === 'hardening') {
                $moduleOn = !empty($m['enabled']);
                break;
            }
        }
        $active = $moduleOn ? count(array_filter($hardening)) : 0;

        // COUNT / MAX over the last 24 h on the ts key (inside every window).
        $today = 0;
        $peak  = 0;
        if ($logOk) {
            $events = new Events();
            $dayAgo = time() - DAY_IN_SECONDS;
            $today  = $events->countSince($dayAgo);
            $peak   = $today > 0 ? $events->peakSince($dayAgo) : 0;
        }

        return [
            'hardening_active'      => $active,
            'hardening_total'       => $total,
            'active_lockouts'       => count($lockouts),
            'events_today'          => $today,
            'events_peak_severity'  => $peak,
        ];
    }

    /** Is the given framework module enabled right now? */
    private function moduleEnabled(string $id): bool
    {
        return $this->plugin->registry()->isEnabled($id);
    }

    // --- route callbacks ----------------------------------------------------

    /** GET /lockouts (M1 — real). */
    public function listLockouts(\WP_REST_Request $req)
    {
        return rest_ensure_response($this->lockoutsBlock());
    }

    /** DELETE /lockouts/{id} — release a lockout (M1 — real). */
    public function releaseLockout(\WP_REST_Request $req)
    {
        $id = (int) $req['id'];
        $ok = (new Lockouts())->release($id);
        if ($ok) {
            // activity-log: only when a row was really released.
            do_action('zpdock_security_event', 'login.release', [
                'severity' => 1,
                'object'   => 'lockout #' . $id,
                'meta'     => ['via' => 'admin'],
            ]);
        }

        return rest_ensure_response(['ok' => $ok]);
    }

    /**
     * GET /events — one windowed route for both builds, the window being the
     * retention setting. Filters: type, user (exact), ip (exact or prefix), severity
     * (minimum), from/to (unix s; from clamped to the window), page, per_page.
     */
    public function listEvents(\WP_REST_Request $req)
    {
        [$filters, $from] = $this->filtersFrom($req);
        $page    = max(1, (int) $req->get_param('page'));
        $perPage = (int) ($req->get_param('per_page') ?: 20);
        $result  = $this->safeEvents($filters, $from, $page, $perPage);

        return rest_ensure_response([
            'events'   => $result['events'],
            'total'    => $result['total'],
            'page'     => $page,
            'per_page' => $perPage,
        ]);
    }

    /** GET /scan */
    public function getScan(\WP_REST_Request $req)
    {
        return rest_ensure_response($this->scanBlock());
    }

    /** POST /scan — refused: there is no scanner in this release to start. */
    public function startScan(\WP_REST_Request $req)
    {
        return new \WP_Error('zpdock_not_in_release', IntegrityScan::NOT_IN_RELEASE, ['status' => 501]);
    }
}
