<?php

namespace Zpdock\Framework\Migrate;

use Zpdock\Framework\Contracts;
use Zpdock\Framework\License\LicenseManager;
use Zpdock\Framework\Queue\Kicker;
use Zpdock\Framework\Queue\Runner;

/**
 * What one migrator scope moves (root docs/build/zpdock-prefix.md §2–§3). Every entry is a
 * NEW name; {@see Legacy::of()} derives the old one, so a plan never spells an old name.
 * A trailing `*` makes an entry a family: every name that starts with it.
 *
 * - `options`  renamed in place (value and autoload kept byte for byte); the matching
 *              `_transient_` / `_transient_timeout_` rows are deleted, not renamed.
 * - `tables`   new name without `$wpdb->prefix` => an optional merger
 *              `fn(string $oldTable, string $newTable): void`, called when both exist and
 *              the new one already has rows (the merger drops the old table).
 * - `meta`     meta table without prefix (`postmeta`, `usermeta`,
 *              `woocommerce_order_itemmeta`, `wc_orders_meta`) => key families; only
 *              `meta_key` changes, a table that does not exist is skipped.
 * - `cron`     hooks to unschedule (args kept, so every event goes); the module that owns
 *              a hook re-schedules its new name on boot.
 * - `caps`     capabilities moved on every role and every user holding them directly.
 * - `merge`    option => `fn(mixed $old, mixed $new): mixed`, for an option both worlds
 *              wrote (the shared queue consumers).
 * - `dropOld`  when old and new both exist and there is no merger: true deletes the old
 *              row (the new one was written on purpose), false keeps both and records a
 *              conflict.
 * - `after`    file or schedule work once the data has moved.
 */
final class Plan
{
    /**
     * @param list<string>                         $options
     * @param array<string,callable|null>          $tables
     * @param array<string,list<string>>           $meta
     * @param list<string>                         $cron
     * @param list<string>                         $caps
     * @param array<string,callable>               $merge
     */
    public function __construct(
        public array $options = [],
        public array $tables = [],
        public array $meta = [],
        public array $cron = [],
        public array $caps = [],
        public array $merge = [],
        public bool $dropOld = false,
        public ?\Closure $after = null
    ) {
    }

    /**
     * A plugin's `prefix_plan` boot key, in the shape a main file can write at include
     * time without autoloading anything: an array with the constructor's keys, or a
     * callable that returns a Plan. A Plan instance is accepted as is.
     *
     * @param mixed $spec
     */
    public static function from($spec): ?self
    {
        if ($spec instanceof self) {
            return $spec;
        }
        if (is_callable($spec)) {
            $plan = $spec();

            return $plan instanceof self ? $plan : null;
        }
        if (is_array($spec)) {
            $after = $spec['after'] ?? null;

            return new self(
                (array) ($spec['options'] ?? []),
                (array) ($spec['tables'] ?? []),
                (array) ($spec['meta'] ?? []),
                (array) ($spec['cron'] ?? []),
                (array) ($spec['caps'] ?? []),
                (array) ($spec['merge'] ?? []),
                !empty($spec['dropOld']),
                is_callable($after) ? \Closure::fromCallable($after) : null
            );
        }

        return null;
    }

    /**
     * The suite-wide rows every plugin shares: the jobs table, the queue options, the
     * crypto fallback. Runs only once no old-world copy is active (§4): the new world has
     * by then written its own copies on purpose, so the old rows yield (`dropOld`), the
     * queue consumers merge, and pending jobs move into the new table.
     */
    public static function shared(): self
    {
        return new self(
            [
                Contracts::QUEUE_CONSUMERS_OPTION,
                Runner::TOKEN_OPTION,
                Runner::PROBE_TRANSIENT,
                'zpdock_jobs_db_version',
                'zpdock_jobs_last_prune',
                'zpdock_framework_crypto_fallback',
            ],
            [Contracts::JOBS_TABLE => [self::class, 'mergeJobs']],
            [],
            [Kicker::HOOK],
            [],
            [Contracts::QUEUE_CONSUMERS_OPTION => [self::class, 'mergeArrays']],
            true,
            static function (): void {
                // The old heartbeat is gone and activation (the only other place that
                // schedules it) does not run on an update: re-arm the new one. This scope
                // only runs from a suite plugin's boot, so the queue has a consumer.
                Kicker::install();
            }
        );
    }

    /** The framework's per-plugin keys (`zpdock_<slug>_*`), automatic for every plugin. */
    public static function perSlug(string $slug): self
    {
        $options = [];
        foreach (['modules', 'settings', 'license', 'license_token', 'installation_id', 'delete_data', 'notices', 'updates', 'license_verifying', 'license_recheck'] as $key) {
            $options[] = "zpdock_{$slug}_{$key}";
        }

        return new self(
            $options,
            [],
            [],
            [sprintf(LicenseManager::CRON_HOOK, $slug)],
            [],
            [],
            false,
            static function () use ($slug): void {
                // While an old-world copy still runs, the shared consumers option stays
                // under its old name (§4); carry this plugin's entry into the new one so
                // the new queue knows it has a consumer. The shared scope merges the rest.
                $old = get_option(Legacy::of(Contracts::QUEUE_CONSUMERS_OPTION));
                if (is_array($old) && isset($old[$slug])) {
                    $new        = get_option(Contracts::QUEUE_CONSUMERS_OPTION, []);
                    $new        = is_array($new) ? $new : [];
                    $new[$slug] = true;
                    update_option(Contracts::QUEUE_CONSUMERS_OPTION, $new, false);
                }
                // The licence re-verify is re-armed by LicenseManager::ensureScheduled()
                // on `init` (it reads the token this scope just moved).
            }
        );
    }

    /**
     * @param mixed $old
     * @param mixed $new
     * @return mixed
     */
    public static function mergeArrays($old, $new)
    {
        return (is_array($new) ? $new : []) + (is_array($old) ? $old : []);
    }

    /**
     * Both jobs tables exist and the new one has rows (the coexistence window): move the
     * old table's unfinished jobs over — a `running` one goes back to `pending`, its
     * lease cleared, so the new runner claims it — then drop the old table. Ids are not
     * kept: they would collide with the new table's own.
     */
    public static function mergeJobs(string $oldTable, string $newTable): void
    {
        global $wpdb;

        $cols = 'plugin, type, payload, state, progress, message, attempts, max_attempts, cancel_requested, run_at, created_at, updated_at';
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names are ours
        $copied = $wpdb->query(
            "INSERT INTO `{$newTable}` (status, lease_until, {$cols}) "
            . "SELECT 'pending', NULL, {$cols} FROM `{$oldTable}` WHERE status IN ('pending','running')"
        );
        if ($copied === false) {
            throw new \RuntimeException(esc_html("could not copy unfinished jobs from {$oldTable}"));
        }
        $wpdb->query("DROP TABLE `{$oldTable}`");
        // phpcs:enable
    }
}
