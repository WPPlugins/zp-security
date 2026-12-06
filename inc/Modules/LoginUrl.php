<?php

namespace Zpdock\Security\Modules;

use Zpdock\Framework\Modules\AbstractModule;
use Zpdock\Security\Support\Recovery;

/**
 * Custom login URL — move wp-login.php to a private slug (implementation plan §4.2).
 *
 * Lockout-proof arming: saving a new slug does NOT switch the login URL. It emails
 * the site admin a one-time confirmation link; the slug only goes live once that
 * link is clicked (proving the URL is known AND email delivery works). The old URL
 * — or the default — stays active until then. The recovery constant
 * (ZPDOCK_SECURITY_DISABLE) bypasses interception entirely.
 *
 * Interception technique (compact WPS-Hide-Login style): serve the login form at
 * the slug from `wp_loaded` (fires after init, when a full WP is available and
 * re-including wp-login.php is safe), and 404 direct hits to wp-login.php from
 * `login_init`. Both hooks fire after the module boots on `init`.
 */
final class LoginUrl extends AbstractModule
{
    public const CONFIRM_ACTION = 'zpsec_login_url_confirm';

    /** Guard against the settings-save hook re-entering when it writes state. */
    private static bool $writing = false;

    /** Set true just before we hand a slug request to wp-login.php. */
    private static bool $serving = false;

    public static function id(): string
    {
        return 'login-url';
    }

    public static function defaultEnabled(): bool
    {
        return false;
    }

    public function settingsSchema(): array
    {
        return [
            // User-editable: the DESIRED slug. Effective only once armed_slug catches up.
            'slug'          => ['type' => 'string', 'default' => '', 'sanitize' => 'sanitize_title'],
            // Runtime state (managed here, surfaced to the UI; the UI only writes `slug`).
            'armed'         => ['type' => 'bool', 'default' => false],
            'pending'       => ['type' => 'bool', 'default' => false],
            'armed_slug'    => ['type' => 'string', 'default' => ''],
            'pending_slug'  => ['type' => 'string', 'default' => ''],
            'pending_token' => ['type' => 'string', 'default' => ''],
        ];
    }

    public function register(): void
    {
        // Arming state machine: runs whenever this plugin's settings are saved.
        add_action('update_option_zpdock_' . \Zpdock\Security\SLUG . '_settings', [$this, 'onSettingsSaved'], 10, 2);

        // The email confirmation link (works logged-out).
        add_action('admin_post_nopriv_' . self::CONFIRM_ACTION, [$this, 'handleConfirm']);
        add_action('admin_post_' . self::CONFIRM_ACTION, [$this, 'handleConfirm']);

        if (Recovery::isActive() || !$this->isArmed()) {
            return; // interception off — but arming/confirm above still work
        }

        add_action('wp_loaded', [$this, 'serveSlug'], 1);
        add_action('login_init', [$this, 'guardDefaultLogin']);
        add_filter('site_url', [$this, 'rewriteLoginUrl'], 10, 2);
        add_filter('network_site_url', [$this, 'rewriteLoginUrl'], 10, 2);
        add_filter('wp_redirect', [$this, 'rewriteRedirect'], 10, 1);
    }

    /** Disabling the module must never leave the site on a hidden URL. */
    public function onDisable(): void
    {
        $this->store->setModule('login-url', ['armed' => false, 'pending' => false]);
    }

    // --- interception -------------------------------------------------------

    /** The wp-login.php actions a direct hit may still reach while the slug is armed. */
    private const PASS_ACTIONS = ['postpass', 'logout', 'lostpassword', 'retrievepassword', 'resetpass', 'rp', 'confirmaction', 'confirm_admin_email'];

    /**
     * Does this wp-login.php request run one of PASS_ACTIONS? Read from the
     * `$action` global that wp-login.php has already resolved when `login_init`
     * fires — never from the request. Core takes `$_REQUEST['action']` as sent
     * and turns every value it does not know into `login`, so this sees exactly
     * what core will run: `LOGOUT`, `log%20out` or ` logout` resolve to `login`
     * and stay hidden. Reading the request here instead would need either a
     * sanitizer, which can fold such a value into an allowed one, or an
     * unsanitized read (`security-review-round1`, replacing the exact compare of
     * `security-wporg`). No global (wp-login.php included from a function) means
     * no action: the 404 stands.
     */
    public static function passesThrough(): bool
    {
        $action = $GLOBALS['action'] ?? null;

        return is_string($action) && in_array($action, self::PASS_ACTIONS, true);
    }

    /** At the slug → hand off to wp-login.php (safe here; full WP is loaded). */
    public function serveSlug(): void
    {
        if (!self::matchesSlug(self::requestPath(), $this->armedSlug())) {
            return;
        }
        self::$serving = true;
        // Signals to core + our own login_init guard that this is a legit login.
        if (!defined('ZPDOCK_SEC_SERVING_LOGIN')) {
            define('ZPDOCK_SEC_SERVING_LOGIN', true);
        }
        global $pagenow;
        $pagenow = 'wp-login.php';
        require_once ABSPATH . 'wp-login.php';
        exit;
    }

    /** Direct hits to wp-login.php's login form 404 (unless we served the slug). */
    public function guardDefaultLogin(): void
    {
        if (self::$serving || defined('ZPDOCK_SEC_SERVING_LOGIN') || Recovery::isActive()) {
            return;
        }
        if (is_user_logged_in()) {
            return; // logged-in flows (logout links, admin-email confirm) still work
        }
        // Let non-login actions through so protected posts, logout and password
        // resets don't break; only the login form itself is hidden.
        if (self::passesThrough()) {
            return;
        }

        status_header(404);
        nocache_headers();
        wp_die(
            esc_html__('This page could not be found.', 'zp-security'),
            '404',
            ['response' => 404]
        );
    }

    /**
     * Rewrite generated wp-login.php URLs to the slug so login/logout links and
     * post-login redirects use the private path.
     *
     * @param string $url
     * @return string
     */
    public function rewriteLoginUrl($url, string $path = ''): string
    {
        if (is_string($url) && strpos($url, 'wp-login.php') !== false) {
            return str_replace('wp-login.php', $this->armedSlug(), $url);
        }

        return $url;
    }

    /** @param string $location */
    public function rewriteRedirect($location)
    {
        return $this->rewriteLoginUrl($location);
    }

    // --- arming state machine ----------------------------------------------

    /**
     * Called after this plugin's settings option is written. Diffs the desired
     * slug against the armed one and starts (or clears) the email-confirm arming.
     *
     * @param mixed $old
     * @param mixed $new
     */
    public function onSettingsSaved($old, $new): void
    {
        if (self::$writing) {
            return; // our own write-back below re-fires this hook
        }
        $cfg     = $this->store->forModule('login-url');
        $desired = sanitize_title((string) ($cfg['slug'] ?? ''));
        $armed   = (string) ($cfg['armed_slug'] ?? '');

        // Cleared or too short → disarm entirely (back to the default login URL).
        if (strlen($desired) < 3) {
            $this->write([
                'armed' => false, 'pending' => false,
                'armed_slug' => '', 'pending_slug' => '', 'pending_token' => '',
            ]);

            return;
        }

        // Already the live slug → nothing to confirm.
        if ($desired === $armed) {
            $this->write(['pending' => false, 'pending_slug' => '', 'pending_token' => '']);

            return;
        }

        if (!self::plainSlug($desired) || $this->hasConflict()) {
            // A slug with non-ASCII letters (plainSlug()) cannot be served, or
            // another hide-login plugin is active — refuse to arm (double blind
            // login URLs are unrecoverable for non-technical users).
            $this->write(['pending' => false, 'pending_slug' => '', 'pending_token' => '']);

            return;
        }

        // New slug → email a confirmation; the old/default URL stays live meanwhile.
        $token = bin2hex(random_bytes(16));
        $this->write([
            'pending'       => true,
            'pending_slug'  => $desired,
            'pending_token' => $token,
        ]);
        $this->emailConfirm($desired, $token);
    }

    public function handleConfirm(): void
    {
        $token = isset($_GET['token']) ? sanitize_text_field(wp_unslash((string) $_GET['token'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the token is the credential (an emailed one-time link)
        $cfg   = $this->store->forModule('login-url');
        $ok     = $token !== '' && hash_equals((string) ($cfg['pending_token'] ?? ''), $token);

        if ($ok) {
            $slug = (string) ($cfg['pending_slug'] ?? '');
            $this->write([
                'armed'         => true,
                'armed_slug'    => $slug,
                'slug'          => $slug,
                'pending'       => false,
                'pending_slug'  => '',
                'pending_token' => '',
            ]);
            do_action('zpdock_security_event', 'settings.changed', [
                'severity' => 2,
                'object'   => 'login URL armed: /' . $slug,
            ]);
            wp_safe_redirect(home_url('/' . $slug . '/'));
            exit;
        }

        wp_safe_redirect(admin_url('admin.php?page=zp-security&tab=login&zpsec_login_url=invalid'));
        exit;
    }

    // --- helpers ------------------------------------------------------------

    public function isArmed(): bool
    {
        $cfg = $this->store ? $this->store->forModule('login-url') : [];

        return !empty($cfg['armed']) && self::plainSlug($this->armedSlug());
    }

    private function armedSlug(): string
    {
        $cfg = $this->store ? $this->store->forModule('login-url') : [];

        return sanitize_title((string) ($cfg['armed_slug'] ?? ''));
    }

    /** @param array<string,mixed> $values */
    private function write(array $values): void
    {
        self::$writing = true;
        $this->store->setModule('login-url', $values);
        self::$writing = false;
    }

    private function emailConfirm(string $slug, string $token): void
    {
        $confirmUrl = add_query_arg(
            ['action' => self::CONFIRM_ACTION, 'token' => $token],
            admin_url('admin-post.php')
        );
        $loginUrl = home_url('/' . $slug . '/');
        $to       = get_option('admin_email');
        $site     = wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES);
        /* translators: %s: site name */
        $subject  = sprintf(__('[%s] Confirm your new login URL', 'zp-security'), $site);
        $body     = sprintf(
            /* translators: 1: new login URL, 2: confirm URL */
            __("You asked to move your WordPress login to a private address:\n%1\$s\n\nTo protect against typos, it stays inactive until you confirm. Click to activate it:\n%2\$s\n\nUntil you click, your current login URL keeps working. If you didn't request this, ignore this email.", 'zp-security'),
            $loginUrl,
            $confirmUrl
        );
        wp_mail($to, $subject, $body);
    }

    /** Light detection of other login-URL plugins (double blind is unrecoverable). */
    private function hasConflict(): bool
    {
        return class_exists('WPS_Hide_Login')
            || defined('ITSEC_CORE_VERSION') && get_site_option('itsec_hide_backend')
            || (bool) get_option('whl_page');
    }

    /**
     * Is this request path (requestPath()) the armed slug? Exact, on a slug that
     * plainSlug() accepted, so `/%73lug` never matches `slug` (requestPath()
     * strips the octets). An empty slug matches nothing — it must never turn the
     * home page into the login form.
     */
    public static function matchesSlug(string $path, string $slug): bool
    {
        return self::plainSlug($slug) && $path === $slug;
    }

    /**
     * A slug the matcher can serve: what sanitize_title() returns, minus the
     * `%xx` octets it writes for non-ASCII letters (`登录` → `%e7%99%bb…`). Those
     * cannot survive requestPath()'s sanitizer, so such a slug is never armed;
     * one armed by an older version leaves interception off (isArmed()) rather
     * than hide wp-login.php behind a path nothing can reach
     * (`security-review-round1`).
     */
    public static function plainSlug(string $slug): bool
    {
        return $slug !== '' && strpos($slug, '%') === false;
    }

    /** The current request's path, relative to the site root (subdir-aware). */
    public static function requestPath(): string
    {
        // Matched against the hidden login slug. sanitize_text_field() strips
        // `%xx` octets and line breaks, so an encoded request (`/%73lug`) can only
        // stop matching the slug — refused, never let in (`security-review-round1`).
        $uri  = isset($_SERVER['REQUEST_URI']) ? sanitize_text_field(wp_unslash((string) $_SERVER['REQUEST_URI'])) : '';
        $path = (string) (wp_parse_url($uri, PHP_URL_PATH) ?: '/');
        $home = (string) (wp_parse_url(home_url(), PHP_URL_PATH) ?: '/');
        $path = trim($path, '/');
        $home = trim($home, '/');
        if ($home !== '' && strpos($path, $home) === 0) {
            $path = ltrim(substr($path, strlen($home)), '/');
        }

        return $path;
    }
}
