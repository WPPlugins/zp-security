<?php

namespace Zpdock\Framework\Queue;

/**
 * Public facade for the F2 job queue. See zp-backup-implementation.md §2.3.
 *
 * Plugins register their Job classes at boot:
 *     Queue::registerHandler('zp-backup', BackupJob::class);
 * and dispatch work:
 *     $id = Queue::dispatch('zp-backup', 'backup.create', $payload);
 */
final class Queue
{
    /** @var array<string,class-string<Job>> type => Job class */
    private static array $handlers = [];

    /** @param class-string<Job> $jobClass */
    public static function registerHandler(string $plugin, string $jobClass): void
    {
        self::$handlers[$jobClass::type()] = $jobClass;
    }

    /** @return class-string<Job>|null */
    public static function handlerFor(string $type): ?string
    {
        return self::$handlers[$type] ?? null;
    }

    /**
     * Every job type this request can run — the keys of the handler map.
     *
     * The jobs table is shared by every suite plugin, but the handler map is
     * built per request from whichever plugins happen to be loaded. The runner
     * claims only these types ({@see Runner::claim()}), so a job whose plugin is
     * not loaded in this request — the activation window, where WordPress runs
     * the activation hook before it writes `active_plugins` — waits for a
     * request that has its handler instead of being dead-lettered.
     *
     * @return list<string>
     */
    public static function registeredTypes(): array
    {
        return array_map('strval', array_keys(self::$handlers));
    }

    /**
     * Enqueue a job and kick the runner. Returns the new job id.
     *
     * @param array<string,mixed>                             $payload
     * @param array{run_at?:int,max_attempts?:int}            $opts
     */
    public static function dispatch(string $plugin, string $type, array $payload, array $opts = []): int
    {
        global $wpdb;

        $now   = gmdate('Y-m-d H:i:s');
        $runAt = isset($opts['run_at'])
            ? gmdate('Y-m-d H:i:s', $opts['run_at'])
            : $now;

        $wpdb->insert(Schema::table(), [
            'plugin'       => $plugin,
            'type'         => $type,
            'status'       => 'pending',
            'payload'      => wp_json_encode($payload),
            'state'        => wp_json_encode([]),
            'progress'     => 0,
            'message'      => '',
            'attempts'     => 0,
            'max_attempts' => (int) ($opts['max_attempts'] ?? 3),
            'run_at'       => $runAt,
            'lease_until'  => null,
            'created_at'   => $now,
            'updated_at'   => $now,
        ]);

        $id = (int) $wpdb->insert_id;

        Runner::spawn();

        return $id;
    }

    /**
     * Request cancellation. Pending jobs go straight to `cancelled`; running
     * jobs get the row's cancel flag raised — the Runner checks it before every
     * slice, and steps can poll it mid-slice via JobState::isCancelRequested()
     * (returning FAIL then terminates as `cancelled`, not a retry).
     */
    public static function cancel(int $id): bool
    {
        return Runner::requestCancel($id);
    }

    /**
     * The first pending/running job for a plugin (payload/state decoded), or
     * null. Status-filtered on the indexed (plugin, status) key — unlike
     * recent(), an old long-running job can never fall out of the window.
     *
     * @return array<string,mixed>|null
     */
    public static function active(string $plugin): ?array
    {
        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM %i
                  WHERE plugin = %s AND status IN ('pending', 'running')
               ORDER BY id ASC
                  LIMIT 1",
                Schema::table(),
                $plugin
            ),
            ARRAY_A
        );
        if (!$row) {
            return null;
        }

        $row['payload'] = json_decode((string) $row['payload'], true) ?: [];
        $row['state']   = json_decode((string) $row['state'], true) ?: [];

        return $row;
    }

    /** @return array<string,mixed>|null Row with payload/state decoded. */
    public static function get(int $id): ?array
    {
        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare('SELECT * FROM %i WHERE id = %d', Schema::table(), $id),
            ARRAY_A
        );
        if (!$row) {
            return null;
        }

        $row['payload'] = json_decode((string) $row['payload'], true) ?: [];
        $row['state']   = json_decode((string) $row['state'], true) ?: [];

        return $row;
    }

    /**
     * Sweep terminal jobs past their retention window (and past the per-plugin
     * cap). Normally runs itself off the queue kicker — call it directly to
     * force a pass, e.g. after a bulk run or from a test.
     *
     * The window is a contract, not an implementation detail: see
     * {@see Sweeper} and docs/features/queue.md before showing job history in a
     * UI.
     *
     * @return int rows deleted
     */
    public static function prune(): int
    {
        return Sweeper::sweep();
    }

    /**
     * Delete every job row belonging to a plugin — for `uninstall.php`, not for
     * housekeeping. The shared table itself survives; other suite plugins are
     * using it.
     *
     * @return int rows deleted
     */
    public static function forget(string $plugin): int
    {
        return Sweeper::forget($plugin);
    }

    /** @return array<int,array<string,mixed>> Recent jobs for a plugin (Diagnostics). */
    public static function recent(string $plugin, int $limit = 20): array
    {
        global $wpdb;

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT id, type, status, progress, message, attempts, run_at, updated_at
                   FROM %i
                  WHERE plugin = %s
               ORDER BY id DESC
                  LIMIT %d',
                Schema::table(),
                $plugin,
                $limit
            ),
            ARRAY_A
        );

        return $rows ?: [];
    }
}
