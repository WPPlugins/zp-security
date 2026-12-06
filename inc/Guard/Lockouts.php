<?php

namespace Zpdock\Security\Guard;

use Zpdock\Security\Schema;

/**
 * The login-guard data layer over {$prefix}zpdock_security_lockouts. Two dimensions
 * per attempt (implementation plan §4.1): a row keyed (ip, '') counts an IP's
 * failures across usernames; a row keyed ('', username) counts a username's
 * failures across IPs. Either dimension reaching the threshold trips a lock, and
 * an active lock on either blocks the login.
 *
 * All datetimes are stored in UTC and compared in PHP against gmdate(), so the
 * behaviour is independent of the site's timezone or the DB server clock offset.
 */
final class Lockouts
{
    private const MAX_LOCK_SECONDS = DAY_IN_SECONDS;

    private string $table;

    public function __construct()
    {
        $this->table = Schema::lockoutsTable();
    }

    /**
     * Record a failed attempt on both dimensions. Returns the locks that were
     * NEWLY created by this call (so the caller can email the user / log it).
     *
     * @param array<string,mixed> $cfg max_attempts, window_minutes, lockout_minutes
     * @return array<int,array{dimension:string,ip:string,username:string,token:string,until:int}>
     */
    public function recordFailure(string $ip, string $username, array $cfg): array
    {
        $new = [];
        if ($ip !== '') {
            $lock = $this->bump($ip, '', $cfg);
            if ($lock) {
                $new[] = $lock + ['dimension' => 'ip'];
            }
        }
        if ($username !== '') {
            $lock = $this->bump('', $username, $cfg);
            if ($lock) {
                $new[] = $lock + ['dimension' => 'user'];
            }
        }

        return $new;
    }

    /** Is this (ip, username) pair blocked right now on either dimension? */
    public function isLocked(string $ip, string $username): bool
    {
        if ($ip !== '' && $this->activeLock($ip, '') !== null) {
            return true;
        }
        if ($username !== '' && $this->activeLock('', $username) !== null) {
            return true;
        }

        return false;
    }

    /** Clear both dimensions after a successful login (valid creds = trusted). */
    public function clear(string $ip, string $username): void
    {
        global $wpdb;
        if ($ip !== '') {
            $wpdb->delete($this->table, ['ip' => $ip, 'username' => ''], ['%s', '%s']);
        }
        if ($username !== '') {
            $wpdb->delete($this->table, ['ip' => '', 'username' => $username], ['%s', '%s']);
        }
    }

    /**
     * One row by id, in the API shape, or null — what ip-rules'
     * `/lockouts/{id}/ban` reads before it promotes the row to a deny.
     *
     * @return array<string,mixed>|null
     */
    public function get(int $id): ?array
    {
        global $wpdb;
        $row = $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM {$this->table} WHERE id = %d", $id),
            ARRAY_A
        );

        return $row ? $this->shape($row) : null;
    }

    /** Release a single lockout row by id (admin one-click unlock). */
    public function release(int $id): bool
    {
        global $wpdb;

        return (bool) $wpdb->delete($this->table, ['id' => $id], ['%d']);
    }

    /**
     * Release by one-time token (the unlock-by-email link).
     *
     * @return array<string,mixed>|null the row that was released, or null.
     */
    public function releaseByToken(string $token): ?array
    {
        global $wpdb;
        if ($token === '') {
            return null;
        }
        $row = $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM {$this->table} WHERE release_token = %s", $token),
            ARRAY_A
        );
        if (!$row) {
            return null;
        }
        $wpdb->delete($this->table, ['id' => (int) $row['id']], ['%d']);

        return $row;
    }

    /**
     * Active lockouts for the UI, newest first. Prunes expired rows first so the
     * table (and the "active lockouts" stat) stays truthful.
     *
     * @return array<int,array<string,mixed>>
     */
    public function active(): array
    {
        global $wpdb;
        $this->pruneExpired();
        $now = gmdate('Y-m-d H:i:s');

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$this->table} WHERE lockout_until IS NOT NULL AND lockout_until > %s ORDER BY lockout_until DESC",
                $now
            ),
            ARRAY_A
        ) ?: [];

        return array_map([$this, 'shape'], $rows);
    }

    /** Count of currently-active lockouts (for the Overview stat). */
    public function activeCount(): int
    {
        global $wpdb;
        $this->pruneExpired();
        $now = gmdate('Y-m-d H:i:s');

        return (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM {$this->table} WHERE lockout_until IS NOT NULL AND lockout_until > %s",
                $now
            )
        );
    }

    /** Delete rows whose lockout has expired and whose failure window is stale. */
    public function pruneExpired(): int
    {
        global $wpdb;
        $now = gmdate('Y-m-d H:i:s');

        // A row is dead when it holds no active lock and its last activity is old
        // enough that its failure window has certainly elapsed (24h is safely past
        // any window). Keeps the table from accumulating one-off failures forever.
        $cutoff = gmdate('Y-m-d H:i:s', time() - self::MAX_LOCK_SECONDS);

        return (int) $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$this->table}
                 WHERE (lockout_until IS NULL OR lockout_until <= %s)
                   AND (last_fail_at IS NULL OR last_fail_at <= %s)",
                $now,
                $cutoff
            )
        );
    }

    /** Remove everything (module disable / tests). */
    public function clearAll(): void
    {
        global $wpdb;
        $wpdb->query("DELETE FROM {$this->table}"); // phpcs:ignore WordPress.DB
    }

    // --- internals ----------------------------------------------------------

    /**
     * Bump one dimension's counter and lock it if it crosses the threshold.
     * Returns the new-lock descriptor when THIS call created a lock, else null.
     *
     * @param array<string,mixed> $cfg
     * @return array{ip:string,username:string,token:string,until:int}|null
     */
    private function bump(string $ip, string $username, array $cfg): ?array
    {
        global $wpdb;

        $max      = max(2, (int) ($cfg['max_attempts'] ?? 5));
        $windowS  = max(60, (int) ($cfg['window_minutes'] ?? 15) * 60);
        $baseLock = max(60, (int) ($cfg['lockout_minutes'] ?? 20) * 60);

        $nowTs  = time();
        $nowStr = gmdate('Y-m-d H:i:s', $nowTs);
        $row    = $this->find($ip, $username);

        // Already locked → just record activity; don't escalate mid-lock (stops an
        // attacker hammering a locked account into an ever-longer ban).
        if ($row && $row['lockout_until'] && strtotime($row['lockout_until'] . ' UTC') > $nowTs) {
            $wpdb->update(
                $this->table,
                ['last_fail_at' => $nowStr, 'updated_at' => $nowStr],
                ['id' => (int) $row['id']],
                ['%s', '%s'],
                ['%d']
            );

            return null;
        }

        // Continue the window if it's still open, else start a fresh one.
        $windowOpen = $row
            && $row['window_start']
            && (strtotime($row['window_start'] . ' UTC') + $windowS) > $nowTs;
        $failCount = ($windowOpen ? (int) $row['fail_count'] : 0) + 1;
        $windowStart = $windowOpen ? $row['window_start'] : $nowStr;

        $lockUntil = null;
        $token     = '';
        $newLock   = null;

        if ($failCount >= $max) {
            $lockoutCount = ($row ? (int) $row['lockout_count'] : 0) + 1;
            $duration     = (int) min(self::MAX_LOCK_SECONDS, $baseLock * (2 ** ($lockoutCount - 1)));
            $untilTs      = $nowTs + $duration;
            $lockUntil    = gmdate('Y-m-d H:i:s', $untilTs);
            $token        = bin2hex(random_bytes(16));
            $failCount    = 0; // reset the within-window counter now that it's locked

            $newLock = [
                'ip'       => $ip,
                'username' => $username,
                'token'    => $token,
                'until'    => $untilTs,
            ];

            $data = [
                'fail_count'    => 0,
                'lockout_count' => $lockoutCount,
                'window_start'  => $windowStart,
                'lockout_until' => $lockUntil,
                'last_fail_at'  => $nowStr,
                'release_token' => $token,
                'updated_at'    => $nowStr,
            ];
            $fmt = ['%d', '%d', '%s', '%s', '%s', '%s', '%s'];
        } else {
            $data = [
                'fail_count'   => $failCount,
                'window_start' => $windowStart,
                'last_fail_at' => $nowStr,
                'updated_at'   => $nowStr,
            ];
            $fmt = ['%d', '%s', '%s', '%s'];
        }

        if ($row) {
            $wpdb->update($this->table, $data, ['id' => (int) $row['id']], $fmt, ['%d']);
        } else {
            $wpdb->insert(
                $this->table,
                $data + [
                    'ip'         => $ip,
                    'username'   => $username,
                    'created_at' => $nowStr,
                ],
                array_merge($fmt, ['%s', '%s', '%s'])
            );
        }

        return $newLock;
    }

    /** @return array<string,mixed>|null */
    private function find(string $ip, string $username): ?array
    {
        global $wpdb;
        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM {$this->table} WHERE ip = %s AND username = %s",
                $ip,
                $username
            ),
            ARRAY_A
        );

        return $row ?: null;
    }

    /** @return array<string,mixed>|null the row if it holds an active lock. */
    private function activeLock(string $ip, string $username): ?array
    {
        $row = $this->find($ip, $username);
        if ($row && $row['lockout_until'] && strtotime($row['lockout_until'] . ' UTC') > time()) {
            return $row;
        }

        return null;
    }

    /**
     * Row → API shape for the UI (unix timestamps, no internal columns).
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function shape(array $row): array
    {
        return [
            'id'            => (int) $row['id'],
            'ip'            => (string) $row['ip'],
            'username'      => (string) $row['username'],
            'fail_count'    => (int) $row['lockout_count'], // times locked, more meaningful than 0
            'lockout_until' => $row['lockout_until'] ? strtotime($row['lockout_until'] . ' UTC') : null,
            'last_fail_at'  => $row['last_fail_at'] ? strtotime($row['last_fail_at'] . ' UTC') : null,
        ];
    }
}
