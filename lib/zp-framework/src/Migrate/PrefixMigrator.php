<?php

namespace Zpdock\Framework\Migrate;

use Zpdock\Framework\Queue\Kicker;
use Zpdock\Framework\Queue\Runner;
use Zpdock\Framework\Queue\Schema as QueueSchema;

/**
 * Moves a site's data from the old names to the new ones, once per scope
 * (root docs/build/zpdock-prefix.md §3; spec features/prefix-migrator.md).
 *
 * Called from {@see \Zpdock\Framework\Plugin::boot()} before any module, schema or
 * activator reads or writes a new name. Forward-only (§3.4): nothing is copied back.
 *
 * - **Gate.** `zpdock_prefix_migrated` (autoloaded) holds `{scope: VERSION}`. A scope at
 *   VERSION returns `'skipped'` after one array lookup — the whole cost afterwards.
 * - **Lock.** One row per scope, inserted with `INSERT IGNORE` (option_name is UNIQUE,
 *   so exactly one request wins; core's add_option() upserts and cannot be a lock). A
 *   lock under LOCK_TTL seconds old means another request is migrating: `'held'`, and
 *   the caller boots inert for this request. An older one is taken over.
 * - **Idempotent.** Every step looks before it acts, so a re-run after a crash finishes
 *   the job; a scope is marked only once every step has run.
 * - **Never fatal.** A step that throws releases the lock, records the message under
 *   `errors` in the gate option and answers `'failed'`; the caller boots inert and the
 *   next request tries again.
 */
final class PrefixMigrator
{
    public const GATE     = 'zpdock_prefix_migrated';
    public const LOCK     = 'zpdock_prefix_lock_';
    public const VERSION  = 1;
    public const LOCK_TTL = 300;

    /** The coexistence set-up's gate key (§4: the new world's own queue + crypto copy). */
    public const COEXIST_SCOPE = 'framework:coexist';

    private string $scope;
    private Plan $plan;

    /** @var list<string> */
    private array $conflicts = [];

    /** @var list<string> */
    private array $touched = [];

    private bool $touchedMeta = false;

    private function __construct(string $scope, Plan $plan)
    {
        $this->scope = $scope;
        $this->plan  = $plan;
    }

    /** @return 'done'|'held'|'skipped'|'failed' */
    public static function run(string $scope, Plan $plan): string
    {
        if (self::isDone($scope)) {
            return 'skipped';
        }

        return self::locked($scope, static function () use ($scope, $plan): array {
            $migrator = new self($scope, $plan);
            $migrator->migrate();

            return $migrator->conflicts;
        });
    }

    /**
     * §4: an old-world copy is still active, so the shared scope waits. The new world
     * gets its own queue (table, token, heartbeat) and a COPY of the crypto fallback —
     * the old copy still reads the original, and moving it would make that copy mint new
     * key material and lose every token it holds. The old queue rows are left alone.
     *
     * @return 'done'|'held'|'skipped'|'failed'
     */
    public static function coexist(): string
    {
        if (self::isDone(self::COEXIST_SCOPE)) {
            return 'skipped';
        }

        return self::locked(self::COEXIST_SCOPE, static function (): array {
            $new = 'zpdock_framework_crypto_fallback';
            $old = self::rawOption(Legacy::of($new));
            if ($old !== null && self::rawOption($new) === null) {
                add_option($new, maybe_unserialize($old), '', 'no');
            }
            QueueSchema::install();
            Runner::ensureToken();
            Kicker::install();

            return [];
        });
    }

    public static function isDone(string $scope): bool
    {
        $gate = get_option(self::GATE, []);

        return is_array($gate) && (int) ($gate[$scope] ?? 0) >= self::VERSION;
    }

    /**
     * @param callable():list<string> $work
     * @return 'done'|'held'|'failed'
     */
    private static function locked(string $scope, callable $work): string
    {
        if (!self::lock($scope)) {
            return 'held';
        }
        try {
            $conflicts = $work();
        } catch (\Throwable $e) {
            self::unlock($scope);
            self::mark($scope, null, [], $e->getMessage());
            if (defined('WP_DEBUG') && WP_DEBUG) {
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- debug-only diagnostics
                error_log(sprintf('ZP Framework: prefix migration "%s" failed: %s', $scope, $e->getMessage()));
            }

            return 'failed';
        }
        self::mark($scope, self::VERSION, $conflicts, null);
        self::unlock($scope);

        return 'done';
    }

    private function migrate(): void
    {
        $this->tables();
        $this->step('tables');
        $this->options();
        $this->step('options');
        $this->meta();
        $this->step('meta');
        $this->cron();
        $this->step('cron');
        $this->caps();
        $this->step('caps');
        $this->flush();
        if ($this->plan->after !== null) {
            ($this->plan->after)();
        }
        $this->step('after');
    }

    /** Fired after each step; the framework's own tests use it to crash a scope mid-way. */
    private function step(string $step): void
    {
        do_action('zpdock_prefix_migrator_step', $this->scope, $step);
    }

    // --- steps -----------------------------------------------------------------------

    private function tables(): void
    {
        global $wpdb;

        foreach ($this->plan->tables as $new => $merger) {
            $newTable = $wpdb->prefix . $new;
            $oldTable = $wpdb->prefix . Legacy::of((string) $new);
            if ($oldTable === $newTable || !self::tableExists($oldTable)) {
                continue;
            }
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names are ours
            if (self::tableExists($newTable)) {
                $rows = (int) $wpdb->get_var("SELECT COUNT(*) FROM `{$newTable}`");
                if ($rows > 0) {
                    if (is_callable($merger)) {
                        $merger($oldTable, $newTable);
                    } else {
                        $this->conflicts[] = 'table:' . $oldTable;
                    }
                    continue;
                }
                // An empty new table is a default someone created early: the old one wins.
                $wpdb->query("DROP TABLE `{$newTable}`");
            }
            if ($wpdb->query("RENAME TABLE `{$oldTable}` TO `{$newTable}`") === false) {
                throw new \RuntimeException(esc_html("could not rename table {$oldTable}"));
            }
            // phpcs:enable
        }
    }

    private function options(): void
    {
        global $wpdb;

        foreach ($this->plan->options as $entry) {
            [$newBase, $family] = self::entry($entry);
            $oldBase = Legacy::of($newBase);
            if ($oldBase === $newBase) {
                continue;
            }

            $names = $family
                ? $wpdb->get_col($wpdb->prepare(
                    "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
                    $wpdb->esc_like($oldBase) . '%'
                ))
                : (self::rawOption($oldBase) !== null ? [$oldBase] : []);

            foreach ($names as $oldName) {
                $newName = $newBase . substr((string) $oldName, strlen($oldBase));
                $this->renameOption((string) $oldName, $newName, $this->plan->merge[$entry] ?? null);
            }

            // Transients are a cache: deleted under the old name, rebuilt under the new.
            foreach (['_transient_', '_transient_timeout_'] as $stem) {
                $like = $wpdb->esc_like($stem . $oldBase) . ($family ? '%' : '');
                $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $like));
            }
            $this->touched[] = $oldBase;
            $this->touched[] = $newBase;
        }
    }

    private function renameOption(string $old, string $new, ?callable $merge): void
    {
        global $wpdb;

        $this->touched[] = $old;
        $this->touched[] = $new;

        $current = self::rawOption($new);
        if ($current === null) {
            $wpdb->query($wpdb->prepare(
                "UPDATE {$wpdb->options} SET option_name = %s WHERE option_name = %s",
                $new,
                $old
            ));

            return;
        }
        if ($merge !== null) {
            $merged = $merge(maybe_unserialize((string) self::rawOption($old)), maybe_unserialize($current));
            $wpdb->update($wpdb->options, ['option_value' => maybe_serialize($merged)], ['option_name' => $new]);
            $wpdb->delete($wpdb->options, ['option_name' => $old]);

            return;
        }
        if ($this->plan->dropOld) {
            $wpdb->delete($wpdb->options, ['option_name' => $old]);

            return;
        }
        // Both exist: the new one wins, the old row stays, the name is recorded.
        $this->conflicts[] = 'option:' . $old;
    }

    private function meta(): void
    {
        global $wpdb;

        foreach ($this->plan->meta as $table => $keys) {
            $metaTable = $wpdb->prefix . $table;
            if (!self::tableExists($metaTable)) {
                continue;
            }
            foreach ((array) $keys as $entry) {
                [$newBase, $family] = self::entry((string) $entry);
                $oldBase = Legacy::of($newBase);
                if ($oldBase === $newBase) {
                    continue;
                }
                // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is ours
                $done = $family
                    ? $wpdb->query($wpdb->prepare(
                        "UPDATE `{$metaTable}` SET meta_key = CONCAT(%s, SUBSTRING(meta_key, %d)) WHERE meta_key LIKE %s",
                        $newBase,
                        strlen($oldBase) + 1,
                        $wpdb->esc_like($oldBase) . '%'
                    ))
                    : $wpdb->query($wpdb->prepare(
                        "UPDATE `{$metaTable}` SET meta_key = %s WHERE meta_key = %s",
                        $newBase,
                        $oldBase
                    ));
                // phpcs:enable
                if ($done === false) {
                    throw new \RuntimeException(esc_html("could not rename meta {$oldBase} in {$metaTable}"));
                }
                if ($done > 0) {
                    $this->touchedMeta = true;
                }
            }
        }
    }

    private function cron(): void
    {
        if (!$this->plan->cron || !function_exists('_get_cron_array')) {
            return;
        }
        $matchers = [];
        foreach ($this->plan->cron as $entry) {
            [$newBase, $family] = self::entry($entry);
            $oldBase = Legacy::of($newBase);
            if ($oldBase !== $newBase) {
                $matchers[] = [$oldBase, $family];
            }
        }
        $crons = _get_cron_array();
        foreach (is_array($crons) ? $crons : [] as $timestamp => $hooks) {
            foreach ((array) $hooks as $hook => $events) {
                foreach ($matchers as [$old, $family]) {
                    $hit = $family ? strncmp((string) $hook, $old, strlen($old)) === 0 : $hook === $old;
                    if (!$hit) {
                        continue;
                    }
                    foreach ((array) $events as $event) {
                        wp_unschedule_event((int) $timestamp, (string) $hook, (array) ($event['args'] ?? []));
                    }
                }
            }
        }
    }

    private function caps(): void
    {
        global $wpdb;

        foreach ($this->plan->caps as $new) {
            $old = Legacy::of($new);
            if ($old === $new) {
                continue;
            }
            foreach (wp_roles()->roles as $name => $role) {
                if (array_key_exists($old, (array) ($role['capabilities'] ?? []))) {
                    $object = get_role((string) $name);
                    if ($object !== null) {
                        $object->add_cap($new, (bool) $role['capabilities'][$old]);
                        $object->remove_cap($old);
                    }
                }
            }
            $users = $wpdb->get_col($wpdb->prepare(
                "SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = %s AND meta_value LIKE %s",
                $wpdb->get_blog_prefix() . 'capabilities',
                '%' . $wpdb->esc_like('"' . $old . '"') . '%'
            ));
            foreach ($users as $id) {
                $user = new \WP_User((int) $id);
                if (array_key_exists($old, $user->caps)) {
                    $user->add_cap($new, (bool) $user->caps[$old]);
                    $user->remove_cap($old);
                }
            }
        }
    }

    private function flush(): void
    {
        foreach (array_unique($this->touched) as $name) {
            wp_cache_delete($name, 'options');
        }
        wp_cache_delete('alloptions', 'options');
        wp_cache_delete('notoptions', 'options');
        if ($this->touchedMeta) {
            wp_cache_flush();
        }
    }

    // --- plumbing --------------------------------------------------------------------

    /** @return array{0:string,1:bool} the entry's base name, and whether it is a family */
    private static function entry(string $entry): array
    {
        return substr($entry, -1) === '*' ? [substr($entry, 0, -1), true] : [$entry, false];
    }

    /** The stored (serialized) value straight from the table, past every cache. */
    private static function rawOption(string $name): ?string
    {
        global $wpdb;

        $value = $wpdb->get_var($wpdb->prepare(
            "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
            $name
        ));

        return $value === null ? null : (string) $value;
    }

    private static function tableExists(string $table): bool
    {
        global $wpdb;

        return $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) === $table;
    }

    private static function lock(string $scope): bool
    {
        global $wpdb;

        $name = self::LOCK . $scope;
        $now  = time();
        $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
            $name,
            (string) $now
        ));
        if ((int) $wpdb->rows_affected === 1) {
            return true;
        }

        $held = self::rawOption($name);
        if ($held !== null && $now - (int) $held < self::LOCK_TTL) {
            return false;
        }
        // Stale (a request that died mid-scope): take it over, compare-and-swap so two
        // requests that both found it stale cannot both win.
        $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
            (string) $now,
            $name,
            (string) $held
        ));

        return (int) $wpdb->rows_affected === 1;
    }

    private static function unlock(string $scope): void
    {
        global $wpdb;

        $wpdb->delete($wpdb->options, ['option_name' => self::LOCK . $scope]);
        wp_cache_delete(self::LOCK . $scope, 'options');
    }

    /** @param list<string> $conflicts */
    private static function mark(string $scope, ?int $version, array $conflicts, ?string $error): void
    {
        // Another scope may have written the gate meanwhile: read it past the cache.
        wp_cache_delete(self::GATE, 'options');
        wp_cache_delete('alloptions', 'options');
        $raw  = self::rawOption(self::GATE);
        $gate = $raw !== null ? maybe_unserialize($raw) : [];
        $gate = is_array($gate) ? $gate : [];

        if ($version !== null) {
            $gate[$scope] = $version;
            unset($gate['errors'][$scope]);
        }
        if ($conflicts) {
            $gate['conflicts'][$scope] = $conflicts;
        }
        if ($error !== null) {
            $gate['errors'][$scope] = $error;
        }
        if (isset($gate['errors']) && $gate['errors'] === []) {
            unset($gate['errors']);
        }
        update_option(self::GATE, $gate, true);
    }
}
