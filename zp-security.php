<?php

/**
 * Plugin Name:       ZP Security
 * Plugin URI:        https://zpdock.com/security
 * Description:       Hardening, login protection, security headers and an activity log — a ZP Suite app on zp-framework.
 * Version:           1.0.3
 * Requires at least: 6.6
 * Requires PHP:      8.0
 * Author:            ZP Dock
 * Author URI:        https://zpdock.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       zp-security
 *
 * @package Zpdock\Security
 */

namespace Zpdock\Security;

use Zpdock\Framework\Admin\ActionLinks;
use Zpdock\Framework\Lifecycle\Activator;
use Zpdock\Framework\Plugin;
use Zpdock\Security\Admin\Page;
use Zpdock\Security\Modules\ActivityLog;
use Zpdock\Security\Modules\Hardening;
use Zpdock\Security\Modules\Headers;
use Zpdock\Security\Modules\IntegrityScan;
use Zpdock\Security\Modules\IpRules;
use Zpdock\Security\Modules\LoginGuard;
use Zpdock\Security\Modules\LoginUrl;
use Zpdock\Security\Modules\TwoFactor;
use Zpdock\Security\Rest\Controller;
use Zpdock\Security\Rest\ProController;
use Zpdock\Security\Support\Edition;
use Zpdock\Security\Support\Prefix;
use Zpdock\Security\Support\UploadsGuard;

if (!defined('ABSPATH')) {
    exit;
}

const SLUG    = 'zp-security';
const VERSION = '1.0.3';

/**
 * Which of the two builds this is: `'pro'` in the source tree and in the Pro
 * zip, `'lite'` in the wordpress.org zip, where the release builder rewrites
 * this line and deletes every path `lite.json` names (ip-rules and the CSV
 * export; activity-log retention is the same in both builds since
 * `security-review-round1`). Everything Pro-only below hangs off
 * this constant or off `Edition::has()` — never off a licence check, because
 * Lite has no licence stack and must not look as if it wants one
 * (`security-wporg`, root docs/build/wporg-suite-readiness.md).
 */
const EDITION = 'lite';

require __DIR__ . '/autoload.php';

/**
 * Boot the shared PHP-only framework: the module registry (on init), the
 * settings REST at `zp-security/v1` (on rest_api_init), and — in the Pro build
 * only, where `license` is set — the licence REST, its re-verify cron and the
 * update path. Wired in both builds: hardening, headers, login-guard, login-url,
 * activity-log (14–90 days, as the site sets it). The Pro build adds ip-rules and
 * the activity log's CSV export (Rest\ProController); the Lite build has
 * neither file, so nothing in it is locked or asks anything. 2fa and integrity-scan are not in
 * this release — held by their blockers(), no settings, /scan answers
 * not-available (`honest-shells`). This plugin owns its own menu +
 * UI below. Docs: docs/README.md (specs, build plans, roadmap).
 *
 * Booted through the loader (`zpdock_framework_boot()`, framework-negotiation): the
 * framework election at `plugins_loaded`:0 boots the newest embedded copy, then runs
 * the callback. Nothing at include time — this config included — may touch a
 * Zpdock\Framework class, which is why `Edition::has()` checks for the file rather
 * than autoloading the class (IpRules extends a framework class).
 */
zpdock_framework_boot([
    'slug'    => SLUG,
    'file'    => __FILE__,
    // Gate Pro sub-features behind the zpdock activation + wire /license.
    // The version travels with the license calls, so support can see what a site is
    // actually running. The framework never reads a plugin constant to find it.
    //
    // Lite passes `false`: no /license route is registered, no `license` block is
    // injected into /state, and no request ever leaves for zpdock.
    'license' => EDITION === 'pro' ? ['version' => VERSION] : false,
    'edition' => EDITION,
    // Moves a site's pre-zpdock rows (options and the two tables) before any module
    // or Schema::install() reads them (root docs/build/zpdock-prefix.md §3,
    // `security-prefix`). New names only.
    'prefix_plan' => Prefix::plan(),
    // Filtered through the build, so the Pro module (ip-rules) simply never reaches a
    // Lite registry: its file is gone, and naming a missing class there would fatal.
    'modules' => Edition::present([
        Hardening::class,
        Headers::class,
        LoginGuard::class,
        LoginUrl::class,
        TwoFactor::class,
        ActivityLog::class,
        IntegrityScan::class,
        // After ActivityLog, always: Registry::boot() registers in this order and
        // IpRules enforces inline from its register() at init:0, while the only
        // subscriber of `zpdock_security_event` (Log\Listener) is wired from
        // ActivityLog::register(). Listed earlier, `ip.blocked` would fire into
        // an empty hook and no row would ever exist (features/ip-rules.md).
        IpRules::class,
    ]),
], static function (Plugin $plugin): void {
    $GLOBALS['zpdock_security'] = $plugin;

    // Plugin-owned REST: /lockouts, /events, /scan, plus the `/state` filter that
    // injects the lockouts/events/activity/scan/ip_rules/summary blocks.
    $controller = new Controller($plugin);
    $controller->register();
    // The Pro routes inside Free modules (/events/export). Absent from the Lite zip.
    if (Edition::has(ProController::class)) {
        (new ProController($controller))->register();
    }

    ActionLinks::add(__FILE__, admin_url('admin.php?page=' . SLUG));
});

register_activation_hook(__FILE__, static function () {
    Activator::activate(SLUG);
    // The login-guard lockouts table + the activity-log events table.
    Schema::install();
    // The uploads PHP block, from stored state: a headless activate never
    // toggles hardening, so its onEnable() would not write it (pilot-fixes).
    // Normally booted by now: activate_plugin() includes this file after
    // plugins_loaded, so zpdock_framework_boot() boots at once. No booted plugin
    // (defensive) → the admin_init one-shot below.
    $plugin = $GLOBALS['zpdock_security'] ?? null;
    if ($plugin instanceof Plugin) {
        UploadsGuard::syncStored($plugin->registry(), $plugin->store());
    }
});

// Keep the schema current on upgrades without needing a re-activation, and
// re-sync the uploads artifacts once per VERSION (a file-copy upgrade fires no
// activation hook).
add_action('admin_init', static function () {
    Schema::install();
    // activity-log: a dropped/renamed events table is re-created once here
    // (install() returns early on an equal version) — never on the write path.
    Schema::eventsTableOk();
    $plugin = $GLOBALS['zpdock_security'] ?? null;
    if ($plugin instanceof Plugin) {
        UploadsGuard::syncOncePerVersion($plugin->registry(), $plugin->store());
    }
});

register_deactivation_hook(__FILE__, static function () {
    // Unschedules the shared queue kicker only if we are the last consumer.
    \Zpdock\Framework\Lifecycle\Deactivator::deactivate(SLUG);
});

// Attach "ZP Security" as a submenu under the shared "ZP Dock" hub.
add_action('admin_menu', [Page::class, 'register']);
