<?php

namespace Zpdock\Framework\Queue;

/**
 * Retention for the shared jobs table — the thing it never had.
 *
 * Feature: docs/features/queue.md · Chunk: docs/build/queue-pruning.md
 * (`retention-policy` + `sweeper` slices).
 *
 * `{prefix}zpdock_jobs` had no deletion path at all: every job dispatched since the
 * queue shipped was still there, which is why consumers grew their own
 * `DELETE`s and why zp-commerce's `derive` — thousands of rows per derivation,
 * replayed on every template edit — treated this as a hard blocker.
 *
 * ## The policy
 *
 * A job row is a **receipt**, so this is a contract consumers read (a job list
 * in a plugin's UI is showing rows this class is allowed to remove), not an
 * implementation detail:
 *
 *  - **`done` and `cancelled` are kept 30 days.** Long enough that a job list
 *    stays useful, short enough that a 10k-item bulk run does not outlive the
 *    month it ran in.
 *  - **`dead` is kept 90 days.** A failure is evidence; deleting it destroys
 *    the only record of what went wrong, so it outlives its successful
 *    siblings by design.
 *  - **`pending` and `running` are never swept**, however old. A stalled job is
 *    a bug to see, not a row to hide — and reclaiming crashed work is the
 *    Runner's job, on the lease.
 *  - **A cap backstops the window** (newest 5,000 successful rows per plugin).
 *    Age alone does not protect a table from a producer that writes 100k rows
 *    in an afternoon, which is exactly the shape `derive` has. The cap spares
 *    `dead` for the same reason the window does.
 *
 * Every number above is filterable — `zpdock_queue_retention_days` (per status),
 * `zpdock_queue_retention_cap` (per plugin), `zpdock_queue_prune_interval` — because
 * retention is a site policy and one of these plugins backs up a site for a
 * living. The window is table-wide and the cap is not, on purpose: time passes
 * at the same rate for every plugin, but "how many rows is too many" is a
 * property of whichever one is producing them.
 *
 * ## Why it is safe to run from N plugins at once
 *
 * The table is shared and every suite plugin embeds its own framework copy, so
 * this runs concurrently by default. Two properties make that a non-event:
 * every delete is a bounded `DELETE … LIMIT` over row-locked terminal rows, so
 * a row is removed exactly once and a loser simply affects zero rows; and the
 * sweep is throttled through a shared option, so the usual case is one sweep an
 * hour no matter how many copies are installed.
 */
final class Sweeper
{
    /**
     * Statuses a job never leaves. Everything else is live work — and note
     * that `dead` is terminal but `pending` after a retry is not, which is why
     * this list is the status column and not a guess about attempts.
     */
    public const TERMINAL = ['done', 'cancelled', 'dead'];

    /** Statuses the cap applies to: success is bulk, failure is evidence. */
    private const CAPPED = ['done', 'cancelled'];

    /** Default retention window per terminal status, in days. */
    private const RETENTION = [
        'done'      => 30,
        'cancelled' => 30,
        'dead'      => 90,
    ];

    /** Newest successful rows kept per plugin regardless of age. 0 disables. */
    private const CAP = 5000;

    /** Rows per DELETE, and how many of those one sweep will run. */
    private const CHUNK      = 500;
    private const MAX_CHUNKS = 20;

    /** How often the kicker actually sweeps, in seconds. */
    private const INTERVAL = 3600;

    /**
     * Not in Contracts: nothing outside the framework reads it, and the string
     * literal is identical in every embedded copy whether or not the class name
     * gets prefixed at build. Same reasoning as `zpdock_jobs_db_version`.
     */
    private const LAST_RUN_OPTION = 'zpdock_jobs_last_prune';

    /**
     * Throttled entry point, hung on the queue kicker so the whole suite shares
     * one scheduled event rather than adding a second global cron.
     *
     * The slot is claimed *before* sweeping, so N framework copies firing on the
     * same tick do not all sweep. Two copies reading the same stale timestamp in
     * the same instant is possible and harmless — the sweep is idempotent.
     */
    public static function tick(): void
    {
        $now  = time();
        $last = (int) get_option(self::LAST_RUN_OPTION, 0);

        if ($now - $last < self::interval()) {
            return;
        }

        update_option(self::LAST_RUN_OPTION, $now, false);

        self::sweep();
    }

    /**
     * Delete terminal rows past their window, then enforce the cap.
     *
     * Bounded on purpose: at most CHUNK × MAX_CHUNKS rows per status per call,
     * so the first sweep on a site with a 200k-row backlog cannot blow the
     * request that happened to trigger it — it converges over the next few
     * ticks instead.
     *
     * @return int rows deleted
     */
    public static function sweep(): int
    {
        global $wpdb;

        $table   = Schema::table();
        $now     = gmdate('Y-m-d H:i:s');
        $deleted = 0;

        foreach (self::TERMINAL as $status) {
            $days = self::retention($status);
            if ($days <= 0) {
                continue; // a site that filtered the window to nothing keeps everything
            }

            $cutoff = gmdate('Y-m-d H:i:s', time() - ($days * DAY_IN_SECONDS));

            for ($pass = 0; $pass < self::MAX_CHUNKS; $pass++) {
                $rows = (int) $wpdb->query(
                    $wpdb->prepare(
                        // phpcs:ignore WordPress.DB.PreparedSQL -- $table is ours.
                        "DELETE FROM {$table}
                          WHERE status = %s
                            AND updated_at < %s
                            AND (lease_until IS NULL OR lease_until < %s)
                          LIMIT %d",
                        $status,
                        $cutoff,
                        // A lease outlives its status only when a worker died
                        // mid-terminate. Belt and braces: never delete a row
                        // another process might still hold.
                        $now,
                        self::CHUNK
                    )
                );

                $deleted += max(0, $rows);

                if ($rows < self::CHUNK) {
                    break;
                }
            }
        }

        return $deleted + self::enforceCap();
    }

    /**
     * Keep only the newest N successful rows per plugin.
     *
     * Per plugin rather than per table, so one busy producer cannot evict a
     * quiet plugin's history — the job list zp-backup shows is not collateral
     * for a zp-commerce derivation.
     */
    private static function enforceCap(): int
    {
        global $wpdb;

        $table    = Schema::table();
        $now      = gmdate('Y-m-d H:i:s');
        $statuses = "'" . implode("', '", self::CAPPED) . "'";
        $deleted  = 0;

        // phpcs:ignore WordPress.DB.PreparedSQL -- $table is ours.
        $plugins = $wpdb->get_col("SELECT DISTINCT plugin FROM {$table}") ?: [];

        foreach ($plugins as $plugin) {
            // Per plugin, unlike the window: time is the same for everybody,
            // but volume is a property of the producer, and so is how much
            // history that producer's UI wants to show.
            $cap = (int) apply_filters('zpdock_queue_retention_cap', self::CAP, $plugin);
            if ($cap <= 0) {
                continue;
            }

            // The newest row we are NOT keeping — offset `cap` is the
            // (cap+1)-th newest. Ids are monotonic, so "older than the cap-th
            // newest" is an id comparison and needs no dates.
            $floor = $wpdb->get_var(
                $wpdb->prepare(
                    // phpcs:ignore WordPress.DB.PreparedSQL -- $statuses is a literal list.
                    "SELECT id FROM {$table}
                      WHERE plugin = %s AND status IN ({$statuses})
                   ORDER BY id DESC
                      LIMIT 1 OFFSET %d",
                    $plugin,
                    $cap
                )
            );

            if ($floor === null) {
                continue; // under the cap
            }

            for ($pass = 0; $pass < self::MAX_CHUNKS; $pass++) {
                $rows = (int) $wpdb->query(
                    $wpdb->prepare(
                        // phpcs:ignore WordPress.DB.PreparedSQL -- as above.
                        "DELETE FROM {$table}
                          WHERE plugin = %s
                            AND status IN ({$statuses})
                            AND id <= %d
                            AND (lease_until IS NULL OR lease_until < %s)
                          LIMIT %d",
                        $plugin,
                        (int) $floor,
                        $now,
                        self::CHUNK
                    )
                );

                $deleted += max(0, $rows);

                if ($rows < self::CHUNK) {
                    break;
                }
            }
        }

        return $deleted;
    }

    /**
     * Every row belonging to one plugin, gone — for uninstall, where the
     * question is not "how long do we keep this" but "this plugin is leaving".
     *
     * Here rather than in each consumer's `uninstall.php` because the shared
     * table is the framework's, and two plugins hand-rolling the same `DELETE`
     * against it is how the housekeeping leaked out in the first place. Note
     * what it does NOT do: drop the table. Other suite plugins are still using
     * it.
     *
     * @return int rows deleted
     */
    public static function forget(string $plugin): int
    {
        global $wpdb;

        $table   = Schema::table();
        $deleted = 0;

        // Chunked, but uncapped: uninstall means all of them, and leaving a
        // remainder behind would be worse than the work.
        do {
            $rows = (int) $wpdb->query(
                $wpdb->prepare(
                    // phpcs:ignore WordPress.DB.PreparedSQL -- $table is ours.
                    "DELETE FROM {$table} WHERE plugin = %s LIMIT %d",
                    $plugin,
                    self::CHUNK
                )
            );
            $deleted += max(0, $rows);
        } while ($rows === self::CHUNK);

        return $deleted;
    }

    /** Retention window for a terminal status, in days. */
    private static function retention(string $status): int
    {
        return (int) apply_filters(
            'zpdock_queue_retention_days',
            self::RETENTION[$status] ?? 0,
            $status
        );
    }

    private static function interval(): int
    {
        return max(60, (int) apply_filters('zpdock_queue_prune_interval', self::INTERVAL));
    }

    /** Called when the last queue consumer deactivates. */
    public static function uninstall(): void
    {
        delete_option(self::LAST_RUN_OPTION);
    }
}
