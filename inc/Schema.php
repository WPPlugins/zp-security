<?php

namespace Zpdock\Security;

/**
 * Plugin-owned custom tables: the login-guard lockouts table (M1) and the
 * activity-log events table (`events-table`, DB_VERSION 2). Installed on
 * activation and by the admin_init version check (idempotent dbDelta), and
 * dropped on uninstall when the user opted into data deletion.
 */
final class Schema
{
    /** Bump when a table's columns change so install() re-runs dbDelta. */
    public const DB_VERSION = 2;
    private const VERSION_OPTION = 'zpdock_security_db_version';

    public static function lockoutsTable(): string
    {
        global $wpdb;

        return $wpdb->prefix . 'zpdock_security_lockouts';
    }

    public static function eventsTable(): string
    {
        global $wpdb;

        return $wpdb->prefix . 'zpdock_security_events';
    }

    /** Per-request memo for eventsTableOk(); null = not asked yet. */
    private static ?bool $eventsOk = null;
    /** forceInstall() from the self-heal path runs at most once per request. */
    private static bool $healed = false;

    /**
     * Is the events table there? A cheap `SHOW TABLES LIKE`, memoised per
     * request. When it answers false the table is re-created ONCE through
     * forceInstall() — install() cannot, it returns early while the stored
     * version equals DB_VERSION — and false is still returned for this read,
     * so the UI can say rows were lost (features/activity-log.md, Behaviour).
     * Called from /state and the admin_init check only, never from the
     * listener's write path.
     */
    public static function eventsTableOk(): bool
    {
        if (self::$eventsOk !== null) {
            return self::$eventsOk;
        }
        global $wpdb;
        $table = self::eventsTable();
        $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
        $ok    = ($found === $table);
        if (!$ok && !self::$healed) {
            self::$healed = true;
            self::forceInstall();
        }
        // Memoise this read's answer: the request that healed still reports
        // false, the next one (a fresh process) sees the re-created table.
        self::$eventsOk = $ok;

        return $ok;
    }

    /** Forget the per-request memo (tests: one PHP process plays many requests). */
    public static function resetMemo(): void
    {
        self::$eventsOk = null;
        self::$healed   = false;
    }

    /**
     * Create/upgrade the tables. Safe to call repeatedly; only runs dbDelta when
     * the stored version is behind (dbDelta is comparatively expensive).
     *
     * The version is recorded only once every table is really there: dbDelta
     * reports no failure, so a CREATE the database refused (permissions, a full
     * disk) would otherwise be marked done and never retried. With a table
     * missing the version stays unrecorded and the next admin_init tries again
     * (`security-review-round1`).
     */
    public static function install(): void
    {
        if ((int) get_option(self::VERSION_OPTION) === self::DB_VERSION) {
            return;
        }
        self::forceInstall();
        if (self::tablesExist()) {
            update_option(self::VERSION_OPTION, self::DB_VERSION, false);
        }
    }

    /** Are both plugin tables present? One `SHOW TABLES LIKE` per table, no memo. */
    public static function tablesExist(): bool
    {
        global $wpdb;
        foreach ([self::lockoutsTable(), self::eventsTable()] as $table) {
            $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
            if ($found !== $table) {
                return false;
            }
        }

        return true;
    }

    /** Run dbDelta unconditionally (tests call this to guarantee the table). */
    public static function forceInstall(): void
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $table   = self::lockoutsTable();
        $charset = $wpdb->get_charset_collate();

        // One row per (ip, username) dimension: a row with username='' counts an
        // IP's failures across all usernames; a row with ip='' counts a
        // username's failures across all IPs. Either dimension can trip a lock.
        $sql = "CREATE TABLE {$table} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  ip varchar(45) NOT NULL DEFAULT '',
  username varchar(60) NOT NULL DEFAULT '',
  fail_count smallint(5) unsigned NOT NULL DEFAULT 0,
  lockout_count smallint(5) unsigned NOT NULL DEFAULT 0,
  window_start datetime DEFAULT NULL,
  lockout_until datetime DEFAULT NULL,
  last_fail_at datetime DEFAULT NULL,
  release_token varchar(64) DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY ip_user (ip,username),
  KEY lockout_until (lockout_until),
  KEY release_token (release_token)
) {$charset};";

        dbDelta($sql);

        // activity-log: one row per security event. Composite (<filter>, ts)
        // keys so a filtered page is an index range scan already sorted by
        // time (InnoDB appends id to every secondary key). VARCHAR(45) IP per
        // the M1 deviation. Spec: features/activity-log.md "Storage".
        $events = self::eventsTable();
        dbDelta("CREATE TABLE {$events} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  ts datetime NOT NULL,
  type varchar(48) NOT NULL DEFAULT '',
  severity tinyint(3) unsigned NOT NULL DEFAULT 0,
  user_id bigint(20) unsigned DEFAULT NULL,
  username varchar(60) NOT NULL DEFAULT '',
  ip varchar(45) NOT NULL DEFAULT '',
  object varchar(190) NOT NULL DEFAULT '',
  meta longtext,
  PRIMARY KEY  (id),
  KEY ts (ts),
  KEY type_ts (type,ts),
  KEY user_ts (username,ts),
  KEY ip_ts (ip,ts),
  KEY sev_ts (severity,ts)
) {$charset};");

        self::$eventsOk = null;
    }

    /** Drop the tables + version marker (uninstall, data-deletion opt-in only). */
    public static function drop(): void
    {
        global $wpdb;
        foreach ([self::lockoutsTable(), self::eventsTable()] as $table) {
            $wpdb->query("DROP TABLE IF EXISTS {$table}"); // phpcs:ignore WordPress.DB
        }
        delete_option(self::VERSION_OPTION);
        self::$eventsOk = null;
    }
}
