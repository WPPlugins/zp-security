<?php

namespace Zpdock\Security\Log;

use Zpdock\Security\Guard\Ip;
use Zpdock\Security\Schema;

/**
 * Every statement against {$prefix}zpdock_security_events lives here — nothing else
 * in the plugin touches the table with $wpdb (features/activity-log.md,
 * "Storage"; build/activity-log.md slice `events-table`).
 *
 * insert() is the fire-and-forget path the listener calls from inside login,
 * user and REST flows: it never throws, never runs dbDelta and never prints a DB
 * error. A failed insert is handed to `zpdock_security_log_error` and dropped.
 *
 * Times are stored as UTC DATETIME and handed out as unix seconds.
 */
final class Events
{
    /** Hard row cap — the table's size bound next to the retention window. */
    public const CAP = 100000;

    /** Rows per bounded DELETE. */
    public const CHUNK = 500;

    /** One insert in this many runs the inline cap backstop (amortised). */
    public const BACKSTOP_EVERY = 500;

    /** The `zpdock_security_log_error` type a failed inline backstop reports under (the row itself was kept). */
    public const BACKSTOP_ERROR = 'events.backstop';

    /** Column widths — every string is clamped to its column before insert. */
    private const WIDTH = ['type' => 48, 'username' => 60, 'ip' => 45, 'object' => 190];

    private string $table;
    private int $cap;
    private int $backstopEvery;

    /**
     * @param int $cap           rows kept regardless of age (tests pass a small one)
     * @param int $backstopEvery 1 = run the backstop on every insert (tests)
     */
    public function __construct(int $cap = self::CAP, int $backstopEvery = self::BACKSTOP_EVERY)
    {
        $this->table         = Schema::eventsTable();
        $this->cap           = max(1, $cap);
        $this->backstopEvery = max(1, $backstopEvery);
    }

    public function cap(): int
    {
        return $this->cap;
    }

    /**
     * Write one already-normalised row. Fire-and-forget: returns the new id, or
     * false when the write failed — after `zpdock_security_log_error`, never a throw.
     *
     * @param array{ts?:int,type:string,severity?:int,user_id?:int|null,username?:string,ip?:string,object?:string,meta?:array<string,mixed>|null} $row
     * @return int|false
     */
    public function insert(array $row)
    {
        global $wpdb;
        $type     = (string) ($row['type'] ?? '');
        $suppress = $wpdb->suppress_errors(true);
        try {
            $meta = isset($row['meta']) && is_array($row['meta']) && $row['meta'] !== []
                ? wp_json_encode($row['meta'])
                : null;
            $data = [
                'ts'       => gmdate('Y-m-d H:i:s', (int) ($row['ts'] ?? time())),
                'type'     => self::clamp($type, self::WIDTH['type']),
                'severity' => max(0, min(3, (int) ($row['severity'] ?? 1))),
                'username' => self::clamp((string) ($row['username'] ?? ''), self::WIDTH['username']),
                'ip'       => self::clamp((string) ($row['ip'] ?? ''), self::WIDTH['ip']),
                'object'   => self::clamp((string) ($row['object'] ?? ''), self::WIDTH['object']),
                'meta'     => is_string($meta) ? $meta : null,
            ];
            $fmt = ['%s', '%s', '%d', '%s', '%s', '%s', '%s'];
            $uid = $row['user_id'] ?? null;
            if ($uid !== null && (int) $uid > 0) {
                $data['user_id'] = (int) $uid;
                $fmt[]           = '%d';
            }
            $ok = $wpdb->insert($this->table, $data, $fmt);
            if ($ok === false) {
                throw new \RuntimeException('zpdock_security_events insert failed: ' . ($wpdb->last_error ?: 'unknown error'));
            }
            $id = (int) $wpdb->insert_id;
        } catch (\Throwable $e) {
            /**
             * A dropped log row. A no-op in production; the test harness hooks
             * it so a broken listener cannot pass as "logging is off".
             */
            do_action('zpdock_security_log_error', $type, $e);
            $wpdb->suppress_errors($suppress);

            return false;
        }

        // The row is written: a failing backstop must not report it as dropped.
        try {
            if (random_int(1, max(1, $this->backstopEvery)) === 1) {
                $this->backstop();
            }
        } catch (\Throwable $e) {
            do_action('zpdock_security_log_error', self::BACKSTOP_ERROR, $e);
        } finally {
            $wpdb->suppress_errors($suppress);
        }

        return $id;
    }

    /**
     * One filtered page, newest first, plus the matching total from the same
     * WHERE. `$from` is the caller's (already window-clamped) lower bound.
     *
     * @param array{type?:string,user?:string,ip?:string,severity?:int|null,to?:int|null} $filters
     * @return array{events:array<int,array<string,mixed>>,total:int}
     */
    public function query(array $filters, int $from, int $page = 1, int $perPage = 20): array
    {
        global $wpdb;
        [$where, $args, $index] = $this->where($filters, $from);
        $perPage = max(1, $perPage);
        $offset  = (max(1, $page) - 1) * $perPage;

        // phpcs:disable WordPress.DB.PreparedSQL -- $where is built from placeholders only.
        $total = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$this->table} FORCE INDEX ({$index}) WHERE {$where}",
            ...$args
        ));
        $rows = $total === 0 ? [] : ($wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$this->table} FORCE INDEX ({$index}) WHERE {$where} ORDER BY ts DESC, id DESC LIMIT %d, %d",
            ...array_merge($args, [$offset, $perPage])
        ), ARRAY_A) ?: []);
        // phpcs:enable

        return ['events' => array_map([self::class, 'shape'], $rows), 'total' => $total];
    }

    /** The SQL query() runs for a page — for the EXPLAIN gate. @param array<string,mixed> $filters */
    public function pageSql(array $filters, int $from, int $page = 1, int $perPage = 20): string
    {
        global $wpdb;
        [$where, $args, $index] = $this->where($filters, $from);

        return $wpdb->prepare(
            "SELECT * FROM {$this->table} FORCE INDEX ({$index}) WHERE {$where} ORDER BY ts DESC, id DESC LIMIT %d, %d",
            ...array_merge($args, [(max(1, $page) - 1) * $perPage, $perPage])
        );
    }

    /**
     * Rows for the CSV export, newest first, keyset-paginated on (ts, id): pass
     * the last row of the previous page as `$after` (`['ts' => unix s, 'id' => int]`),
     * null for the first page. Same filters, window and chosen index as query();
     * the index ends in the implicit primary key, so `ORDER BY ts DESC, id DESC`
     * is an index range scan with no filesort at any depth.
     *
     * @param array<string,mixed> $filters
     * @param array{ts:int,id:int}|null $after
     * @return array<int,array<string,mixed>>
     */
    public function exportPage(array $filters, int $from, ?array $after, int $limit = 1000): array
    {
        global $wpdb;

        return array_map([self::class, 'shape'], $wpdb->get_results($this->exportSql($filters, $from, $after, $limit), ARRAY_A) ?: []); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- exportSql() returns $wpdb->prepare() output
    }

    /** The SQL exportPage() runs — for the EXPLAIN gate. @param array<string,mixed> $filters @param array{ts:int,id:int}|null $after */
    public function exportSql(array $filters, int $from, ?array $after, int $limit = 1000): string
    {
        global $wpdb;
        [$where, $args, $index] = $this->where($filters, $from);
        if ($after !== null) {
            // (ts, id) < (last.ts, last.id), spelled so the leading `ts <=` is a range.
            $ts     = gmdate('Y-m-d H:i:s', (int) $after['ts']);
            $where .= ' AND ts <= %s AND (ts < %s OR id < %d)';
            array_push($args, $ts, $ts, (int) $after['id']);
        }
        $args[] = max(1, $limit);

        // phpcs:ignore WordPress.DB.PreparedSQL -- placeholders only.
        return $wpdb->prepare(
            "SELECT * FROM {$this->table} FORCE INDEX ({$index}) WHERE {$where} ORDER BY ts DESC, id DESC LIMIT %d",
            ...$args
        );
    }

    /** Rows since $since (unix s) — the Overview's events_today. */
    public function countSince(int $since): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$this->table} WHERE ts >= %s", // phpcs:ignore WordPress.DB.PreparedSQL
            gmdate('Y-m-d H:i:s', $since)
        ));
    }

    /** Highest severity since $since, 0 when none — events_peak_severity. */
    public function peakSince(int $since): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT MAX(severity) FROM {$this->table} WHERE ts >= %s", // phpcs:ignore WordPress.DB.PreparedSQL
            gmdate('Y-m-d H:i:s', $since)
        ));
    }

    /** Total rows — the pruner's walk only, never the read path. */
    public function count(): int
    {
        global $wpdb;

        return (int) $wpdb->get_var("SELECT COUNT(*) FROM {$this->table}"); // phpcs:ignore WordPress.DB
    }

    /**
     * Is there a `$type` row for (ip, object, severity) newer than $seconds?
     * The `rest.write` throttle, read on the (ip, ts) key — no extra storage.
     * A null `$object` drops that condition (an unmatched pre-dispatch 401
     * throttles on the client alone); a null `$severity` drops that one.
     */
    public function recentFor(string $ip, ?string $object, int $seconds, ?int $severity = null, string $type = 'rest.write'): bool
    {
        global $wpdb;
        $where = 'ip = %s AND ts >= %s AND type = %s';
        $args  = [
            self::clamp($ip, self::WIDTH['ip']),
            gmdate('Y-m-d H:i:s', time() - max(1, $seconds)),
            $type,
        ];
        if ($object !== null) {
            $where .= ' AND object = %s';
            $args[] = self::clamp($object, self::WIDTH['object']);
        }
        if ($severity !== null) {
            $where .= ' AND severity = %d';
            $args[] = max(0, min(3, $severity));
        }

        // phpcs:ignore WordPress.DB.PreparedSQL -- placeholders only.
        return (bool) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$this->table} FORCE INDEX (ip_ts) WHERE {$where} LIMIT 1", ...$args));
    }

    /** One bounded DELETE of rows older than $cutoff (unix s). @return int rows deleted */
    public function deleteOlderThan(int $cutoff, int $limit = self::CHUNK): int
    {
        global $wpdb;

        return max(0, (int) $wpdb->query($wpdb->prepare(
            "DELETE FROM {$this->table} WHERE ts < %s ORDER BY ts LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL
            gmdate('Y-m-d H:i:s', $cutoff),
            $limit
        )));
    }

    /**
     * The newest id the cap does NOT keep (offset `cap` = the (cap+1)-th newest
     * row), or null when the table is under the cap. Sweeper::enforceCap()'s
     * floor query.
     */
    public function capFloor(): ?int
    {
        global $wpdb;
        $floor = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$this->table} ORDER BY id DESC LIMIT 1 OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL
            $this->cap
        ));

        return $floor === null ? null : (int) $floor;
    }

    /** One bounded DELETE of rows at or below the cap floor. @return int rows deleted */
    public function deleteBeyondCap(int $floor, int $limit = self::CHUNK): int
    {
        global $wpdb;

        return max(0, (int) $wpdb->query($wpdb->prepare(
            "DELETE FROM {$this->table} WHERE id <= %d ORDER BY id LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL
            $floor,
            $limit
        )));
    }

    /**
     * The inline cap backstop: one floor query and at most one bounded DELETE,
     * so the table stays bounded with WP-Cron dead. A race with the pruner
     * affects zero rows rather than blocking. @return int rows deleted
     */
    public function backstop(): int
    {
        $floor = $this->capFloor();

        return $floor === null ? 0 : $this->deleteBeyondCap($floor);
    }

    /**
     * Is $ip a leading-wildcard pattern the prefix filter refuses? REST refuses
     * it with a 400 before it gets here; this layer refuses it too so nothing
     * can smuggle a `LIKE '%x'` scan past.
     */
    public static function isLeadingWildcard(string $ip): bool
    {
        $ip = trim($ip);

        return $ip !== '' && in_array($ip[0], ['%', '*', '_'], true);
    }

    // --- internals ----------------------------------------------------------

    /**
     * WHERE clause + args + the index that serves it. The index is chosen, not
     * left to the optimiser: an equality filter's (col, ts) key when there is
     * one, else the bare `ts` key — a range on `ip` (prefix) or `severity`
     * (minimum) as the leading column would sort the page with a filesort.
     * The other filters are applied as row conditions on the chosen range.
     *
     * @param array<string,mixed> $filters
     * @return array{0:string,1:array<int,mixed>,2:string}
     */
    private function where(array $filters, int $from): array
    {
        global $wpdb;
        $where = ['ts >= %s'];
        $args  = [gmdate('Y-m-d H:i:s', max(0, $from))];
        $index = 'ts';

        $type = isset($filters['type']) ? (string) $filters['type'] : '';
        $user = isset($filters['user']) ? (string) $filters['user'] : '';
        $ip   = isset($filters['ip']) ? trim((string) $filters['ip']) : '';

        if ($type !== '') {
            $where[] = 'type = %s';
            $args[]  = $type;
            $index   = 'type_ts';
        }
        if ($user !== '') {
            $where[] = 'username = %s';
            $args[]  = $user;
            if ($index === 'ts') {
                $index = 'user_ts';
            }
        }
        if ($ip !== '') {
            if (self::isLeadingWildcard($ip)) {
                throw new \InvalidArgumentException('A leading wildcard is not a prefix.');
            }
            // A complete address is an exact match (equality on ip_ts); anything
            // else is a prefix — LIKE 'x%' with % and _ escaped.
            if (Ip::normalize($ip) !== '') {
                $where[] = 'ip = %s';
                $args[]  = Ip::normalize($ip);
                if ($index === 'ts') {
                    $index = 'ip_ts';
                }
            } else {
                $where[] = 'ip LIKE %s';
                $args[]  = $wpdb->esc_like($ip) . '%';
            }
        }
        if (isset($filters['severity']) && $filters['severity'] !== null && $filters['severity'] !== '') {
            $where[] = 'severity >= %d';
            $args[]  = max(0, min(3, (int) $filters['severity']));
        }
        if (isset($filters['to']) && $filters['to'] !== null && $filters['to'] !== '') {
            $where[] = 'ts <= %s';
            $args[]  = gmdate('Y-m-d H:i:s', (int) $filters['to']);
        }

        return [implode(' AND ', $where), $args, $index];
    }

    /**
     * Row → API shape (unix seconds, decoded meta).
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    public static function shape(array $row): array
    {
        $meta = isset($row['meta']) && is_string($row['meta']) && $row['meta'] !== ''
            ? json_decode($row['meta'], true)
            : null;

        return [
            'id'       => (int) $row['id'],
            'ts'       => (int) strtotime($row['ts'] . ' UTC'),
            'type'     => (string) $row['type'],
            'severity' => (int) $row['severity'],
            'user_id'  => isset($row['user_id']) && $row['user_id'] !== null ? (int) $row['user_id'] : null,
            'username' => (string) $row['username'],
            'ip'       => (string) $row['ip'],
            'object'   => (string) $row['object'],
            'meta'     => is_array($meta) ? $meta : null,
        ];
    }

    /** Clamp to a column width, multibyte-safe. */
    public static function clamp(string $value, int $width): string
    {
        if (function_exists('mb_substr')) {
            return mb_substr($value, 0, $width, 'UTF-8');
        }

        return substr($value, 0, $width);
    }
}
