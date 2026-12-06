<?php

namespace Zpdock\Framework\Lifecycle;

use Zpdock\Framework\License\LicenseManager;
use Zpdock\Framework\License\LicenseStore;
use Zpdock\Framework\Migrate\Legacy;
use Zpdock\Framework\Updates\Cache as UpdatesCache;

/**
 * Remove all plugin data. Call from the plugin's uninstall.php, and only when
 * the "delete data on uninstall" setting is on (default off — spec §2.7).
 *
 * License state goes too (features/lifecycle.md "Uninstall purges the license state"):
 * the cached state and the encrypted token, the updates offer cached from the last
 * verify, and the daily verify cron. `zpdock_{slug}_installation_id` is KEPT on purpose — a
 * random UUID, not user data — so a reinstall that re-enters the key takes the dock's
 * 409 `already_active` re-issue path instead of a 403 `installation_mismatch`. Local
 * only: nothing here calls the dock.
 */
final class Uninstaller
{
    public static function purge(string $slug): void
    {
        // Every name goes under its new AND its old spelling (Legacy::of()): an uninstall
        // on a site the prefix migrator never ran on must leave nothing behind either.
        foreach (["zpdock_{$slug}_modules", "zpdock_{$slug}_settings", "zpdock_{$slug}_license", "zpdock_{$slug}_license_token"] as $option) {
            delete_option(Legacy::of($option));
        }
        delete_option("zpdock_{$slug}_modules");
        delete_option("zpdock_{$slug}_settings");
        delete_transient("zpdock_{$slug}_notices");
        delete_transient(Legacy::of("zpdock_{$slug}_notices"));
        delete_transient(Legacy::of(UpdatesCache::key($slug)));

        (new LicenseStore($slug))->clearAll();   // _license + _license_token, never _installation_id
        UpdatesCache::forget($slug);
        // purge() is static and has no manager: format the hook LicenseManager::cronHook() builds.
        wp_clear_scheduled_hook(sprintf(LicenseManager::CRON_HOOK, $slug));
        wp_clear_scheduled_hook(Legacy::of(sprintf(LicenseManager::CRON_HOOK, $slug)));
        // Extended per plugin: custom tables, workspace dir, scheduled events.
    }
}
