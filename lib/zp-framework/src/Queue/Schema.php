<?php

namespace Zpdock\Framework\Queue;

use Zpdock\Framework\Contracts;

/**
 * Owns the shared `wp_zpdock_jobs` table (name from Contracts::JOBS_TABLE — a
 * cross-plugin, deliberately-unprefixed contract). Every suite plugin calls
 * install() from its activation hook; dbDelta makes it idempotent so it is
 * safe to run from many plugins.
 *
 * See zp-backup-implementation.md §2.1.
 */
final class Schema
{
    /**
     * Bump when the table shape changes; stored in option `zpdock_jobs_db_version`.
     *
     * 3 — `sweep (status, updated_at)`, the index {@see Sweeper} deletes on.
     *     No column changed: retention keys on `updated_at`, which for a
     *     terminal row is exactly when it became terminal (Runner::terminate()
     *     writes it), so the dedicated `finished_at` the chunk plan weighed up
     *     buys nothing.
     */
    public const DB_VERSION = 3;

    private const VERSION_OPTION = 'zpdock_jobs_db_version';

    public static function table(): string
    {
        global $wpdb;

        return $wpdb->prefix . Contracts::JOBS_TABLE;
    }

    /** Create/upgrade the table. Idempotent (dbDelta). */
    public static function install(): void
    {
        global $wpdb;

        // Only ever migrate FORWARD. The option is shared by every suite plugin
        // embedding its own framework copy; a plugin carrying an older framework
        // must never re-run its older dbDelta or write a lower version back
        // (that would flip-flop the shared table on each activation).
        $installed = (int) get_option(self::VERSION_OPTION, 0);
        if ($installed >= self::DB_VERSION) {
            return;
        }

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $table   = self::table();
        $charset = $wpdb->get_charset_collate();

        // NB: dbDelta is whitespace/format sensitive — two spaces after PRIMARY
        // KEY, KEY names lowercased, one field per line.
        $sql = "CREATE TABLE {$table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            plugin VARCHAR(32) NOT NULL,
            type VARCHAR(64) NOT NULL,
            status VARCHAR(16) NOT NULL DEFAULT 'pending',
            payload LONGTEXT NULL,
            state LONGTEXT NULL,
            progress TINYINT UNSIGNED NOT NULL DEFAULT 0,
            message VARCHAR(255) NOT NULL DEFAULT '',
            attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
            max_attempts TINYINT UNSIGNED NOT NULL DEFAULT 3,
            cancel_requested TINYINT UNSIGNED NOT NULL DEFAULT 0,
            run_at DATETIME NOT NULL,
            lease_until DATETIME NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            KEY claim (status, run_at, lease_until),
            KEY plugin_status (plugin, status),
            KEY sweep (status, updated_at)
        ) {$charset};";

        dbDelta($sql);

        // dbDelta reports nothing usable on failure (no privilege, a full disk, a
        // storage engine refusing the row format), so look for the table itself.
        // Record the version only once it exists: an unwritten option is what makes
        // the next activation or upgrade check try again.
        if (!self::exists($table)) {
            if (defined('WP_DEBUG') && WP_DEBUG) {
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- debug-only diagnostics
                error_log(sprintf(
                    'ZP Framework: could not create the jobs table %s (%s); will retry on the next activation.',
                    $table,
                    $wpdb->last_error !== '' ? $wpdb->last_error : 'no database error reported'
                ));
            }

            return;
        }

        update_option(self::VERSION_OPTION, self::DB_VERSION, false);
    }

    /** Whether `$table` exists in the site's database. */
    private static function exists(string $table): bool
    {
        global $wpdb;

        $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));

        return is_string($found) && strcasecmp($found, $table) === 0;
    }
}
