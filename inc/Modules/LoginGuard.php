<?php

namespace Zpdock\Security\Modules;

use Zpdock\Framework\Admin\Notice;
use Zpdock\Framework\Modules\AbstractModule;
use Zpdock\Security\Guard\Ip;
use Zpdock\Security\Guard\Lockouts;
use Zpdock\Security\Support\Recovery;

/**
 * Limit login attempts — rate-limit failed logins by IP and username with
 * escalating lockouts and unlock-by-email (implementation plan §4.1).
 *
 * The recovery constant (ZPDOCK_SECURITY_DISABLE) and the IP whitelist both
 * short-circuit enforcement so the admin can never be permanently locked out.
 */
final class LoginGuard extends AbstractModule
{
    /** admin-post action for the one-time unlock link emailed to users. */
    public const UNLOCK_ACTION = 'zpsec_unlock';

    /** Core codes whose message confirms or denies that a username/email exists. */
    public const ENUMERATING_LOGIN_CODES = ['invalid_username', 'incorrect_password', 'invalid_email'];

    /** The same, on the lost-password form. */
    public const ENUMERATING_LOSTPASSWORD_CODES = ['invalidcombo', 'invalid_email'];

    /** Marker: the one-time trusted-proxies upgrade notice has been shown. */
    public const PROXY_NOTICE_OPTION = 'zpdock_zp-security_proxy_notice';

    public static function id(): string
    {
        return 'login-guard';
    }

    public static function defaultEnabled(): bool
    {
        return true;
    }

    public function settingsSchema(): array
    {
        return [
            'max_attempts'    => ['type' => 'int', 'default' => 5],
            'window_minutes'  => ['type' => 'int', 'default' => 15],
            'lockout_minutes' => ['type' => 'int', 'default' => 20],
            'trust_proxy'     => ['type' => 'bool', 'default' => false],
            'whitelist'       => ['type' => 'string[]', 'default' => []],
            // IPs / CIDRs / the keyword `cloudflare`; read only while trust_proxy
            // is on, and only through Ip::resolve().
            'trusted_proxies' => ['type' => 'string[]', 'default' => []],
        ];
    }

    public function register(): void
    {
        // Block a locked identity even with the correct password: run after core's
        // own authenticate (priority 20) so we have the resolved username.
        add_filter('authenticate', [$this, 'enforce'], 30, 2);
        add_action('wp_login_failed', [$this, 'onFailed'], 10, 1);
        add_action('wp_login', [$this, 'onSuccess'], 10, 2);

        // The unlock-by-email link works whether or not the visitor is logged in.
        add_action('admin_post_nopriv_' . self::UNLOCK_ACTION, [$this, 'handleUnlock']);
        add_action('admin_post_' . self::UNLOCK_ACTION, [$this, 'handleUnlock']);

        add_action('admin_notices', [$this, 'proxyUpgradeNotice']);

        // pilot-fixes: the unlock link's outcome, and no username hints in the
        // login / lost-password errors. All three run inside wp-login.php, so
        // they hold on login-url's private slug as on the stock path.
        add_filter('login_message', [$this, 'unlockMessage']);
        // After core's authenticate (20) and enforce() (30): the codes exist by now.
        add_filter('authenticate', [$this, 'genericLoginErrors'], 40, 1);
        add_filter('lostpassword_errors', [$this, 'genericLostPasswordErrors'], 10, 2);
    }

    /** Turning the guard off must not leave anyone locked out. */
    public function onDisable(): void
    {
        (new Lockouts())->clearAll();
    }

    // --- enforcement --------------------------------------------------------

    /**
     * @param \WP_User|\WP_Error|null $user
     * @return \WP_User|\WP_Error|null
     */
    public function enforce($user, string $username)
    {
        if (Recovery::isActive()) {
            return $user;
        }
        $ip = $this->clientIp();
        if ($this->isWhitelisted($ip)) {
            return $user;
        }
        if ((new Lockouts())->isLocked($ip, $this->normalizeUser($username))) {
            return new \WP_Error(
                'zpdock_security_locked',
                __('<strong>Too many failed attempts.</strong> This login is temporarily locked. Try again later, or use the unlock link we emailed you.', 'zp-security')
            );
        }

        return $user;
    }

    public function onFailed(string $username): void
    {
        if (Recovery::isActive()) {
            return;
        }
        $ip = $this->clientIp();
        if ($this->isWhitelisted($ip)) {
            return;
        }

        $username = $this->normalizeUser($username);
        $newLocks = (new Lockouts())->recordFailure($ip, $username, $this->config());

        foreach ($newLocks as $lock) {
            do_action('zpdock_security_event', 'login.lockout', [
                'severity' => 3,
                'ip'       => $lock['ip'],
                'username' => $lock['username'],
                'object'   => $lock['dimension'] === 'ip' ? 'IP locked' : 'account locked',
            ]);
            if ($lock['dimension'] === 'user') {
                $this->emailUnlock($lock['username'], $lock['token'], $lock['until']);
            }
        }
    }

    /** @param \WP_User $user */
    public function onSuccess(string $username, $user): void
    {
        $ip = $this->clientIp();
        $login = $user instanceof \WP_User ? $user->user_login : $username;
        (new Lockouts())->clear($ip, $this->normalizeUser($login));
    }

    // --- trusted-proxies upgrade notice ------------------------------------

    /**
     * One-time notice for sites that had `trust_proxy` on before the walk
     * changed from the left-most to the right-most X-Forwarded-For entry. Shown
     * to an admin on the first admin screen where the flag is on and the
     * list is empty; the marker is written only once it has actually rendered,
     * so an ajax/admin-post request or a non-admin cannot use it up.
     */
    public function proxyUpgradeNotice(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        if (get_option(self::PROXY_NOTICE_OPTION)) {
            return;
        }
        if (!$this->setting('trust_proxy', false)) {
            return;
        }
        $list = $this->setting('trusted_proxies', []);
        if (is_array($list) && array_filter(array_map('trim', array_map('strval', $list))) !== []) {
            return;
        }

        Notice::render(
            esc_html__('ZP Security: "Site is behind a proxy" now reads the client IP from the right of X-Forwarded-For, so a visitor can no longer choose it. If more than one proxy sits in front of this site (for example Cloudflare and a load balancer), list them under Trusted proxies.', 'zp-security'),
            [
                'tone'        => Notice::WARNING,
                'dismissible' => true,
                'cta'         => admin_url('admin.php?page=zp-security&tab=login'),
                'ctaLabel'    => __('Open Login settings', 'zp-security'),
            ]
        );
        update_option(self::PROXY_NOTICE_OPTION, time(), false);
    }

    // --- unlock-by-email ----------------------------------------------------

    public function handleUnlock(): void
    {
        $token = isset($_GET['token']) ? sanitize_text_field(wp_unslash((string) $_GET['token'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the token is the credential (an emailed one-time link)
        $row   = (new Lockouts())->releaseByToken($token);
        if ($row) {
            // activity-log: only when a row was really released.
            do_action('zpdock_security_event', 'login.release', [
                'severity' => 1,
                'object'   => 'lockout #' . (int) $row['id'],
                'meta'     => ['via' => 'email'],
            ]);
        }

        // Always land on the login screen; the flag drives a neutral notice so a
        // guessed/expired token reveals nothing about which accounts are locked.
        wp_safe_redirect(wp_login_url() . (strpos(wp_login_url(), '?') === false ? '?' : '&') . 'zpsec_unlocked=' . ($row ? '1' : '0'));
        exit;
    }

    /**
     * `login_message`: render the outcome of the unlock link (`zpsec_unlocked`
     * set by handleUnlock()). Neither sentence names an account or says whether
     * one exists or is locked.
     */
    public function unlockMessage($message): string
    {
        $message = is_string($message) ? $message : '';
        if (!isset($_GET['zpsec_unlocked'])) {
            return $message;
        }
        $ok   = is_string($_GET['zpsec_unlocked']) && sanitize_text_field(wp_unslash($_GET['zpsec_unlocked'])) === '1';
        $text = $ok
            ? __('Your account has been unlocked — you can log in now.', 'zp-security')
            : __('That unlock link is invalid or has already been used.', 'zp-security');

        return $message . sprintf(
            '<p class="message" id="zpsec-unlock-message" data-unlocked="%s">%s</p>',
            $ok ? '1' : '0',
            esc_html($text)
        );
    }

    // --- generic login errors (pilot-fixes) ------------------------------

    /**
     * `authenticate` at 40: the messages of core's enumerating codes become one
     * sentence; the codes stay (wp_login_failed, the form's shake, other
     * plugins key on them). zpdock_security_locked and every other code pass.
     *
     * @param \WP_User|\WP_Error|null $user
     * @return \WP_User|\WP_Error|null
     */
    public function genericLoginErrors($user)
    {
        if (!$user instanceof \WP_Error) {
            return $user;
        }
        $text = '<strong>' . __('Error:', 'zp-security') . '</strong> '
            . __('The username or password you entered is incorrect.', 'zp-security')
            . ' <a href="' . esc_url(wp_lostpassword_url()) . '">' . __('Lost your password?', 'zp-security') . '</a>';

        return self::rewrite($user, self::ENUMERATING_LOGIN_CODES, $text);
    }

    /**
     * `lostpassword_errors`: make the lost-password flow shape-neutral. For a
     * login that matches no account core answers 200 + the form + an error
     * (`invalidcombo` for a username, `invalid_email` for an address), but a
     * known login gets a 302 to `checkemail=confirm` — so the response shape
     * alone confirmed the account. On wp-login.php (stock path or the armed
     * login-url slug — both fire `login_init`) a no-account request whose only
     * errors are those two codes is sent where a known login goes, through
     * core's own expression, so the Location header is identical too.
     *
     * Any other error (empty_username, a captcha from another plugin) stays an
     * error. Outside wp-login.php (retrieve_password() from code) nothing
     * redirects: the error gets the neutral sentence instead.
     *
     * @param \WP_Error $errors
     * @param \WP_User|false $userData
     * @return \WP_Error
     */
    public function genericLostPasswordErrors($errors, $userData = false)
    {
        if (!$errors instanceof \WP_Error) {
            return $errors;
        }
        $text = __('If an account matches, a reset link is on its way.', 'zp-security');
        if (!$userData && !array_diff($errors->get_error_codes(), self::ENUMERATING_LOSTPASSWORD_CODES)) {
            if (did_action('login_init') && !wp_doing_ajax()) {
                // Mirrors wp-login.php `case 'lostpassword'` after a successful retrieve_password().
                // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- core's lostpassword form, read as core reads it
                $to = !empty($_REQUEST['redirect_to']) ? esc_url_raw(wp_unslash((string) $_REQUEST['redirect_to'])) : 'wp-login.php?checkemail=confirm';
                wp_safe_redirect($to);
                exit;
            }
            if (!$errors->has_errors()) {
                // Core adds invalidcombo only AFTER this filter; add it with the neutral text.
                $errors->add('invalidcombo', $text);

                return $errors;
            }
        }

        return self::rewrite($errors, self::ENUMERATING_LOSTPASSWORD_CODES, $text);
    }

    /**
     * Replace the messages of $codes in $error, keeping each code, its data
     * and the original code order — rebuilt into a fresh WP_Error, so
     * get_error_code() still names the same first code for a multi-code error
     * (remove() + add() would move a rewritten code to the end).
     *
     * @param array<int,string> $codes
     */
    private static function rewrite(\WP_Error $error, array $codes, string $text): \WP_Error
    {
        if (!array_intersect($codes, $error->get_error_codes())) {
            return $error;
        }
        $out = new \WP_Error();
        foreach ($error->get_error_codes() as $code) {
            $messages = in_array($code, $codes, true) ? [$text] : $error->get_error_messages($code);
            foreach ($messages as $message) {
                $out->add($code, $message);
            }
            foreach ($error->get_all_error_data($code) as $data) {
                $out->add_data($data, $code);
            }
        }

        return $out;
    }

    /** Email the affected user a one-time unlock link. */
    private function emailUnlock(string $username, string $token, int $until): void
    {
        $user = get_user_by('login', $username);
        if (!$user || empty($user->user_email)) {
            return;
        }
        $url = add_query_arg(
            ['action' => self::UNLOCK_ACTION, 'token' => $token],
            admin_url('admin-post.php')
        );
        $mins    = max(1, (int) round(($until - time()) / 60));
        $site    = wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES);
        /* translators: %s: site name */
        $subject = sprintf(__('[%s] Your account was temporarily locked', 'zp-security'), $site);
        $body    = sprintf(
            /* translators: 1: minutes, 2: unlock URL */
            __("There were too many failed login attempts for your account, so it was locked for about %1\$d minutes.\n\nIf this was you, you can unlock it now:\n%2\$s\n\nIf it wasn't you, you can ignore this email — the lock will lift on its own.", 'zp-security'),
            $mins,
            $url
        );
        wp_mail($user->user_email, $subject, $body);
    }

    // --- helpers ------------------------------------------------------------

    /** @return array<string,mixed> */
    public function config(): array
    {
        return [
            'max_attempts'    => (int) $this->setting('max_attempts', 5),
            'window_minutes'  => (int) $this->setting('window_minutes', 15),
            'lockout_minutes' => (int) $this->setting('lockout_minutes', 20),
        ];
    }

    private function clientIp(): string
    {
        return $this->store ? Ip::resolve($this->store) : Ip::client(false);
    }

    private function isWhitelisted(string $ip): bool
    {
        $list = (array) $this->setting('whitelist', []);

        return $ip !== '' && Ip::inList($ip, $list);
    }

    private function normalizeUser(string $username): string
    {
        // Match on the canonical login so 'Admin' and 'admin' share a lockout row.
        return strtolower(trim($username));
    }
}
