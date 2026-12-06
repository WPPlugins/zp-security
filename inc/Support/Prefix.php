<?php

namespace Zpdock\Security\Support;

/**
 * zp-security's own scope for the framework's prefix migrator (root
 * docs/build/zpdock-prefix.md §2–§3, slice `security-prefix`): the names a site
 * running a build before the zpdock rename holds, listed by their NEW spelling
 * only. The framework derives each old name with `Legacy::of()`, so no old name
 * ships as a literal.
 *
 * Plain data, so the main file can pass it as the `prefix_plan` boot key at
 * include time without touching a framework class. zp-security writes no
 * transients, meta or cron hooks of its own; the framework's per-slug scope
 * covers `zpdock_zp-security_{modules,settings,license,…}`.
 */
final class Prefix
{
    /** @return array<string,mixed> the `Plan::from()` array shape */
    public static function plan(): array
    {
        return [
            // ip_rules, ip_rules_index, ip_rules_hits, log_status, log_last_prune,
            // db_version — renamed with the tables, so Schema::install() sees
            // "installed" and runs no dbDelta.
            'options' => [
                'zpdock_security_*',
                // Plugin-owned keys under the framework's per-slug spelling, which
                // Plan::perSlug() does not list (UploadsGuard, LoginGuard).
                'zpdock_zp-security_artifacts_version',
                'zpdock_zp-security_proxy_notice',
            ],
            // Login-guard lockouts and the activity-log events (Schema).
            'tables'  => [
                'zpdock_security_lockouts' => null,
                'zpdock_security_events'   => null,
            ],
        ];
    }
}
