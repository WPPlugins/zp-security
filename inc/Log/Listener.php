<?php

namespace Zpdock\Security\Log;

use Zpdock\Framework\Settings\Store;
use Zpdock\Security\Guard\Ip;

/**
 * The activity log's one writer (features/activity-log.md "Event contract";
 * build/activity-log.md slice `listener`).
 *
 * It subscribes to the plugin's event bus, `zpdock_security_event`, and adapts the
 * WordPress core hooks in the spec's hook table onto that same action — so
 * nothing writes to Events except record(), and a future subscriber (a
 * notifier) joins the bus without a second write path. One hook → one row.
 *
 * Wired from ActivityLog::register(): module off = zero hooks. It does NOT
 * check ZPDOCK_SECURITY_DISABLE — Recovery bypasses enforcement, not observation.
 */
final class Listener
{
    /** `type` = `<domain>.<past_verb>` (spec). Unknown but well-formed types are stored. */
    public const TYPE_PATTERN = '/^[a-z0-9]+(\.[a-z0-9_]+)+$/';

    /** meta keys never stored — a secret must not reach the table by accident. */
    private const SECRET_KEYS = '/password|pass|token|secret|key|nonce|authorization/i';

    /** JSON budget for `meta`. */
    private const META_BYTES = 2048;

    /** One `rest.write` row per (ip, object) per this many seconds. */
    public const REST_THROTTLE = 60;

    private const SETTINGS_OPTION = 'zpdock_zp-security_settings';
    private const MODULES_OPTION  = 'zpdock_zp-security_modules';

    /** Hooks are wired in this request (onEnable/onDisable read it). */
    private static bool $wired = false;

    private ?Store $store;
    private Events $events;

    public function __construct(?Store $store, ?Events $events = null)
    {
        $this->store  = $store;
        $this->events = $events ?? new Events();
    }

    public static function wired(): bool
    {
        return self::$wired;
    }

    public function register(): void
    {
        if (self::$wired) {
            return; // one listener per request, however often register() is reached
        }
        self::$wired = true;

        add_action('zpdock_security_event', [$this, 'record'], 10, 2);

        // logins
        add_action('wp_login', [$this, 'onLogin'], 10, 2);
        // Priority 5: before login-guard's onFailed (10), so a tripping attempt reads
        // login.failed then login.lockout — the order the spec documents.
        add_action('wp_login_failed', [$this, 'onLoginFailed'], 5, 2);
        add_action('wp_logout', [$this, 'onLogout'], 10, 1);

        // users
        add_action('user_register', [$this, 'onUserRegister'], 10, 1);
        add_action('deleted_user', [$this, 'onUserDeleted'], 10, 3);
        add_action('set_user_role', [$this, 'onRoleChanged'], 10, 3);
        add_action('after_password_reset', [$this, 'onPasswordReset'], 10, 1);
        add_action('profile_update', [$this, 'onProfileUpdate'], 10, 2);

        // plugins / themes / core
        add_action('upgrader_process_complete', [$this, 'onUpgrader'], 10, 2);
        add_action('activated_plugin', [$this, 'onPluginActivated'], 10, 2);
        add_action('deactivated_plugin', [$this, 'onPluginDeactivated'], 10, 2);
        add_action('deleted_plugin', [$this, 'onPluginDeleted'], 10, 2);
        add_action('switch_theme', [$this, 'onThemeSwitched'], 10, 3);
        add_action('deleted_theme', [$this, 'onThemeDeleted'], 10, 2);
        add_action('_core_updated_successfully', [$this, 'onCoreUpdated'], 10, 1);

        // this plugin's own settings
        add_action('update_option_' . self::SETTINGS_OPTION, [$this, 'onSettingsUpdated'], 10, 2);
        add_action('update_option_' . self::MODULES_OPTION, [$this, 'onModulesUpdated'], 10, 2);
        // The first write of either option (activation adds them, but a site
        // can lose a row) goes through add_option, which update_option_* misses.
        add_action('add_option_' . self::SETTINGS_OPTION, [$this, 'onSettingsAdded'], 10, 2);
        add_action('add_option_' . self::MODULES_OPTION, [$this, 'onModulesAdded'], 10, 2);

        // content (only with log_posts)
        add_action('transition_post_status', [$this, 'onPostTransition'], 10, 3);

        // machine writes over REST — after rest_send_allow_header (10), which
        // re-runs the matched route's permission callbacks on this filter.
        add_filter('rest_post_dispatch', [$this, 'onRestPostDispatch'], 20, 3);
    }

    // --- the bus ------------------------------------------------------------

    /**
     * `zpdock_security_event` subscriber: normalise and insert one row. Never
     * throws into the hooked flow.
     *
     * @param mixed $type
     * @param mixed $context
     */
    public function record($type, $context = []): void
    {
        try {
            $type = is_string($type) ? $type : '';
            if (strlen($type) > 48 || !preg_match(self::TYPE_PATTERN, $type)) {
                throw new \InvalidArgumentException('Malformed activity-log event type: ' . substr($type, 0, 64));
            }
            $this->events->insert($this->normalise($type, is_array($context) ? $context : []));
        } catch (\Throwable $e) {
            do_action('zpdock_security_log_error', is_string($type) ? $type : '', $e);
        }
    }

    /**
     * Fill actor defaults, clamp, strip secrets, set meta.origin, apply
     * anonymize_ip last.
     *
     * @param array<string,mixed> $c
     * @return array<string,mixed>
     */
    public function normalise(string $type, array $c): array
    {
        $current = function_exists('get_current_user_id') ? (int) get_current_user_id() : 0;

        if (array_key_exists('user_id', $c)) {
            $uid = $c['user_id'] === null ? null : ((int) $c['user_id'] ?: null);
        } else {
            $uid = $current ?: null;
        }

        if (array_key_exists('username', $c)) {
            $username = (string) $c['username'];
        } elseif ($uid !== null) {
            $u        = get_userdata($uid);
            $username = $u ? (string) $u->user_login : '';
        } else {
            $username = '';
        }

        $ip = array_key_exists('ip', $c) ? (string) $c['ip'] : $this->clientIp();

        $meta = isset($c['meta']) && is_array($c['meta']) ? self::stripSecrets($c['meta']) : [];
        $meta['origin'] = self::origin();
        $json = wp_json_encode($meta);
        if (!is_string($json) || strlen($json) > self::META_BYTES) {
            $meta = ['origin' => $meta['origin'], 'truncated' => true];
        }

        return [
            'ts'       => time(),
            'type'     => $type,
            'severity' => isset($c['severity']) ? max(0, min(3, (int) $c['severity'])) : 1,
            'user_id'  => $uid,
            'username' => Events::clamp($username, 60),
            'ip'       => $this->anonymize($ip),
            'object'   => Events::clamp((string) ($c['object'] ?? ''), 190),
            'meta'     => $meta,
        ];
    }

    // --- logins ------------------------------------------------------------

    /** @param mixed $user */
    public function onLogin($login, $user = null): void
    {
        $this->emit('login.success', [
            'severity' => 0,
            'user_id'  => $user instanceof \WP_User ? (int) $user->ID : null,
            'username' => $user instanceof \WP_User ? $user->user_login : (string) $login,
        ]);
    }

    /** @param mixed $error */
    public function onLoginFailed($username, $error = null): void
    {
        $this->emit('login.failed', [
            'severity' => 1,
            'user_id'  => null,
            // As typed — "which accounts are targeted" is the report.
            'username' => strtolower(trim((string) $username)),
            'meta'     => ['reason' => $error instanceof \WP_Error ? (string) $error->get_error_code() : ''],
        ]);
    }

    public function onLogout($userId = 0): void
    {
        $uid = (int) $userId;
        $u   = $uid ? get_userdata($uid) : false;
        $this->emit('login.logout', [
            'severity' => 0,
            'user_id'  => $uid ?: null,
            'username' => $u ? $u->user_login : '',
        ]);
    }

    // --- users --------------------------------------------------------------

    public function onUserRegister($userId): void
    {
        $u = get_userdata((int) $userId);
        $this->emit('user.created', [
            'severity' => 2,
            'object'   => $u ? $u->user_login : '#' . (int) $userId,
            'meta'     => ['role' => $u ? (string) (array_values((array) $u->roles)[0] ?? '') : ''],
        ]);
    }

    /** @param mixed $user */
    public function onUserDeleted($id, $reassign = null, $user = null): void
    {
        $this->emit('user.deleted', [
            'severity' => 2,
            'object'   => $user instanceof \WP_User ? $user->user_login : '#' . (int) $id,
            'meta'     => ['reassign' => $reassign === null ? null : (int) $reassign],
        ]);
    }

    /** @param mixed $oldRoles */
    public function onRoleChanged($userId, $role, $oldRoles = []): void
    {
        $u = get_userdata((int) $userId);
        $this->emit('user.role_changed', [
            'severity' => 2,
            'object'   => ($u ? $u->user_login : '#' . (int) $userId) . ' → ' . (string) $role,
            'meta'     => ['old_roles' => array_values(array_map('strval', (array) $oldRoles))],
        ]);
    }

    /** @param mixed $user */
    public function onPasswordReset($user): void
    {
        // The new password is the hook's second argument; it is never read.
        $this->emit('user.password_reset', [
            'severity' => 1,
            'object'   => $user instanceof \WP_User ? $user->user_login : '',
        ]);
    }

    /** @param mixed $old */
    public function onProfileUpdate($userId, $old = null): void
    {
        if (!$old instanceof \WP_User) {
            return;
        }
        $now = get_userdata((int) $userId);
        if (!$now || (string) $now->user_pass === (string) $old->user_pass) {
            return;
        }
        $this->emit('user.password_changed', [
            'severity' => 1,
            'object'   => $now->user_login,
        ]);
    }

    // --- plugins / themes / core ---------------------------------------------

    /**
     * One row per plugin or theme in a (bulk) run. `type: core` is ignored —
     * `_core_updated_successfully` owns core.updated, so a core update is one row.
     *
     * @param mixed $upgrader
     * @param mixed $extra
     */
    public function onUpgrader($upgrader, $extra = []): void
    {
        $extra  = is_array($extra) ? $extra : [];
        $kind   = (string) ($extra['type'] ?? '');
        $action = (string) ($extra['action'] ?? '');
        if (!in_array($kind, ['plugin', 'theme'], true) || !in_array($action, ['install', 'update'], true)) {
            return;
        }
        $type = $kind . '.' . ($action === 'install' ? 'installed' : 'updated');

        foreach ($this->upgradedItems($kind, $action, $upgrader, $extra) as $object) {
            $this->emit($type, ['severity' => 1, 'object' => $object]);
        }
    }

    public function onPluginActivated($plugin, $network = false): void
    {
        $this->emit('plugin.activated', ['severity' => 1, 'object' => (string) $plugin, 'meta' => ['network' => (bool) $network]]);
    }

    public function onPluginDeactivated($plugin, $network = false): void
    {
        $this->emit('plugin.deactivated', ['severity' => 1, 'object' => (string) $plugin, 'meta' => ['network' => (bool) $network]]);
    }

    public function onPluginDeleted($plugin, $deleted = false): void
    {
        if ($deleted) {
            $this->emit('plugin.deleted', ['severity' => 1, 'object' => (string) $plugin]);
        }
    }

    /**
     * @param mixed $newTheme
     * @param mixed $oldTheme
     */
    public function onThemeSwitched($name, $newTheme = null, $oldTheme = null): void
    {
        $this->emit('theme.switched', [
            'severity' => 1,
            'object'   => $newTheme instanceof \WP_Theme ? $newTheme->get_stylesheet() : (string) $name,
            'meta'     => ['old' => $oldTheme instanceof \WP_Theme ? $oldTheme->get_stylesheet() : ''],
        ]);
    }

    public function onThemeDeleted($stylesheet, $deleted = false): void
    {
        if ($deleted) {
            $this->emit('theme.deleted', ['severity' => 1, 'object' => (string) $stylesheet]);
        }
    }

    public function onCoreUpdated($version): void
    {
        $this->emit('core.updated', ['severity' => 1, 'object' => (string) $version]);
    }

    // --- this plugin's settings ---------------------------------------------

    /**
     * The module ids whose values differ — never the values (a secret such as
     * login-url's pending token must not reach the row).
     *
     * @param mixed $old
     * @param mixed $new
     */
    public function onSettingsUpdated($old, $new): void
    {
        $old     = is_array($old) ? $old : [];
        $new     = is_array($new) ? $new : [];
        $changed = [];
        foreach (array_unique(array_merge(array_keys($old), array_keys($new))) as $id) {
            if (maybe_serialize($old[$id] ?? null) !== maybe_serialize($new[$id] ?? null)) {
                $changed[] = (string) $id;
            }
        }
        if ($changed) {
            sort($changed);
            $this->emit('settings.changed', ['severity' => 1, 'object' => implode(', ', $changed)]);
        }
    }

    /** @param mixed $value */
    public function onSettingsAdded($option, $value): void
    {
        $this->onSettingsUpdated([], $value);
    }

    /** @param mixed $value */
    public function onModulesAdded($option, $value): void
    {
        $this->onModulesUpdated([], $value);
    }

    /**
     * @param mixed $old
     * @param mixed $new
     */
    public function onModulesUpdated($old, $new): void
    {
        $old   = is_array($old) ? $old : [];
        $new   = is_array($new) ? $new : [];
        $parts = [];
        foreach ($new as $id => $on) {
            if (!array_key_exists($id, $old) || (bool) $old[$id] !== (bool) $on) {
                $parts[] = $id . ' ' . ($on ? 'enabled' : 'disabled');
            }
        }
        if ($parts) {
            $this->emit('settings.changed', ['severity' => 1, 'object' => implode(', ', $parts)]);
        }
    }

    // --- content -------------------------------------------------------------

    /** @param mixed $post */
    public function onPostTransition($new, $old, $post): void
    {
        if (!$this->store || !$this->store->get('activity-log', 'log_posts', false)) {
            return;
        }
        if (!$post instanceof \WP_Post || !is_post_type_viewable($post->post_type)) {
            return;
        }
        if ($new === 'publish' && $old !== 'publish') {
            $type = 'post.published';
        } elseif ($new === 'trash' && $old !== 'trash') {
            $type = 'post.trashed';
        } else {
            return;
        }
        $this->emit($type, [
            'severity' => 0,
            'object'   => $post->post_type . ' #' . $post->ID . ' ' . wp_strip_all_tags((string) $post->post_title),
        ]);
    }

    // --- machine writes over REST -------------------------------------------

    /**
     * `rest_post_dispatch` adapter (filter, priority 20): a credentialed write
     * without a nonce becomes a `rest.write` row. Returns $result untouched and
     * never calls a handler or a permission callback. Check order per the
     * chunk: method → batch envelope → nonce → credentials.
     *
     * @param mixed $result
     * @param mixed $server
     * @param mixed $request
     * @return mixed
     */
    public function onRestPostDispatch($result, $server = null, $request = null)
    {
        try {
            $this->restWrite($result, $request);
        } catch (\Throwable $e) {
            do_action('zpdock_security_log_error', 'rest.write', $e);
        }

        return $result;
    }

    /** @param mixed $result @param mixed $request */
    private function restWrite($result, $request): void
    {
        if (!$result instanceof \WP_REST_Response || !$request instanceof \WP_REST_Request) {
            return;
        }
        $method = strtoupper((string) $request->get_method());
        if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
            return;
        }
        $matched = (string) $result->get_matched_route();
        if ($matched === '/batch/v1') {
            return; // the envelope — each inner write is its own row
        }
        if (self::hasNonce($request)) {
            return; // a browser session, covered by the other hooks
        }
        $scheme = self::authScheme($request);
        if ($scheme === null) {
            return; // anonymous: a visitor, not an operator
        }

        $route    = $matched !== '' ? $matched : (string) $request->get_route();
        $object   = Events::clamp($method . ' ' . $route, 190);
        $ip       = $this->anonymize($this->clientIp());
        $status   = (int) $result->get_status();
        $severity = ($status >= 200 && $status < 300) ? 0 : 1;
        // An unmatched request (the pre-dispatch 401) stores its raw path, which
        // the client chooses — so it throttles on the client alone, or a prober
        // walking paths would write one row per path. Severity is part of the
        // key so a failed probe never hides the successful write after it.
        if ($this->events->recentFor($ip, $matched !== '' ? $object : null, self::REST_THROTTLE, $severity)) {
            return;
        }

        $uid    = (int) get_current_user_id();
        $u      = $uid ? get_userdata($uid) : false;
        $this->emit('rest.write', [
            'severity' => $severity,
            'user_id'  => $uid ?: null,
            'username' => $u ? $u->user_login : '',
            'ip'       => $ip,
            'object'   => $object,
            'meta'     => ['status' => $status, 'auth' => $scheme],
        ]);
    }

    /**
     * A browser session: a VALID `wp_rest` nonce in the X-WP-Nonce header or the
     * `_wpnonce` param — the two inputs rest_cookie_check_errors() reads. Mere
     * presence is not enough: a bearer client sending any `X-WP-Nonce` value
     * must not opt itself out of the log.
     */
    private static function hasNonce(\WP_REST_Request $request): bool
    {
        $candidates = [
            $request->get_header('x_wp_nonce'),
            $request->get_param('_wpnonce'),
            // Batch sub-requests carry only their own headers; the HTTP request's
            // nonce is what made the whole batch a browser session.
            // Unslashed and sanitized before the check (`security-review-round1`).
            isset($_SERVER['HTTP_X_WP_NONCE']) && is_string($_SERVER['HTTP_X_WP_NONCE'])
                ? sanitize_text_field(wp_unslash($_SERVER['HTTP_X_WP_NONCE'])) : null,
            isset($_REQUEST['_wpnonce']) && is_string($_REQUEST['_wpnonce'])
                ? sanitize_text_field(wp_unslash($_REQUEST['_wpnonce'])) : null,
        ];
        foreach ($candidates as $nonce) {
            if (is_string($nonce) && $nonce !== '' && wp_verify_nonce($nonce, 'wp_rest')) {
                return true;
            }
        }

        return false;
    }

    /**
     * The scheme word of the credential WordPress sees (`bearer`, `basic`, …),
     * or null when the request carries none. Never the credential itself.
     */
    private static function authScheme(\WP_REST_Request $request): ?string
    {
        $header = (string) $request->get_header('authorization');
        if ($header === '') {
            // Only the scheme word is kept; the value is still unslashed and
            // sanitized on read (`security-review-round1`).
            foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION'] as $key) {
                if (isset($_SERVER[$key]) && is_string($_SERVER[$key]) && $_SERVER[$key] !== '') {
                    $header = sanitize_text_field(wp_unslash($_SERVER[$key]));
                    break;
                }
            }
        }
        if (trim($header) !== '') {
            $word = strtolower((string) strtok(trim($header), " \t"));

            return preg_match('/^[a-z0-9._-]{1,20}$/', $word) ? $word : 'other';
        }
        if (!empty($_SERVER['PHP_AUTH_USER'])) {
            return 'basic';
        }

        return null;
    }

    // --- helpers ------------------------------------------------------------

    /** @param array<string,mixed> $context */
    private function emit(string $type, array $context): void
    {
        do_action('zpdock_security_event', $type, $context);
    }

    private function clientIp(): string
    {
        return $this->store ? Ip::resolve($this->store) : Ip::client(false);
    }

    /** anonymize_ip: zero the last IPv4 octet / the last 80 IPv6 bits. */
    public function anonymize(string $ip): string
    {
        if (!$this->store || !$this->store->get('activity-log', 'anonymize_ip', false)) {
            return $ip;
        }

        return self::mask($ip);
    }

    public static function mask(string $ip): string
    {
        $packed = @inet_pton(trim($ip));
        if ($packed === false) {
            return $ip;
        }
        if (strlen($packed) === 4) {
            $packed[3] = "\0";
        } else {
            $packed = substr($packed, 0, 6) . str_repeat("\0", 10);
        }

        return (string) inet_ntop($packed);
    }

    /** web | rest | cron | cli | xmlrpc */
    public static function origin(): string
    {
        if (defined('XMLRPC_REQUEST') && XMLRPC_REQUEST) {
            return 'xmlrpc';
        }
        if (defined('REST_REQUEST') && REST_REQUEST) {
            return 'rest';
        }
        if (function_exists('wp_doing_cron') && wp_doing_cron()) {
            return 'cron';
        }
        if (defined('WP_CLI') && WP_CLI) {
            return 'cli';
        }

        return 'web';
    }

    /**
     * @param array<string|int,mixed> $meta
     * @return array<string|int,mixed>
     */
    private static function stripSecrets(array $meta): array
    {
        $out = [];
        foreach ($meta as $k => $v) {
            if (is_string($k) && preg_match(self::SECRET_KEYS, $k)) {
                continue;
            }
            $out[$k] = is_array($v) ? self::stripSecrets($v) : (is_object($v) ? null : $v);
        }

        return $out;
    }

    /**
     * `<slug> <version>` per plugin, `<stylesheet> <version>` per theme.
     *
     * @param mixed $upgrader
     * @param array<string,mixed> $extra
     * @return array<int,string>
     */
    private function upgradedItems(string $kind, string $action, $upgrader, array $extra): array
    {
        $out = [];
        if ($kind === 'plugin') {
            $files = [];
            if (!empty($extra['plugins']) && is_array($extra['plugins'])) {
                $files = $extra['plugins'];
            } elseif (!empty($extra['plugin'])) {
                $files = [(string) $extra['plugin']];
            } elseif ($action === 'install' && is_object($upgrader)) {
                if (method_exists($upgrader, 'plugin_info') && ($info = $upgrader->plugin_info())) {
                    $files = [(string) $info];
                } elseif (!empty($upgrader->result['destination_name'])) {
                    $out[] = trim((string) $upgrader->result['destination_name'] . ' ' . (string) ($upgrader->new_plugin_data['Version'] ?? ''));

                    return $out;
                }
            }
            foreach ($files as $file) {
                $file = (string) $file;
                $slug = strpos($file, '/') !== false ? dirname($file) : basename($file, '.php');
                $out[] = trim($slug . ' ' . self::pluginVersion($file));
            }

            return $out;
        }

        $sheets = [];
        if (!empty($extra['themes']) && is_array($extra['themes'])) {
            $sheets = $extra['themes'];
        } elseif (!empty($extra['theme'])) {
            $sheets = [(string) $extra['theme']];
        } elseif ($action === 'install' && is_object($upgrader) && !empty($upgrader->result['destination_name'])) {
            $sheets = [(string) $upgrader->result['destination_name']];
        }
        foreach ($sheets as $sheet) {
            $theme = wp_get_theme((string) $sheet);
            $out[] = trim($sheet . ' ' . ($theme->exists() ? (string) $theme->get('Version') : ''));
        }

        return $out;
    }

    private static function pluginVersion(string $file): string
    {
        $path = WP_PLUGIN_DIR . '/' . $file;
        if (!is_file($path)) {
            return '';
        }
        if (!function_exists('get_plugin_data')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $data = get_plugin_data($path, false, false);

        return (string) ($data['Version'] ?? '');
    }
}
