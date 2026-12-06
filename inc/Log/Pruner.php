<?php

namespace Zpdock\Security\Log;

use Zpdock\Framework\Settings\Store;

/**
 * Retention for the activity log (features/activity-log.md "Behaviour";
 * build/activity-log.md slice `pruner`).
 *
 * One window from one setting: the site's retention_days, 14–90, is what
 * /events and /state show and what this pruner keeps — in both builds, licensed
 * or not (`security-review-round1`, owner 2026-12-04). No licence state is read
 * here: a tier cap on history was a time-limited feature, and a lapsed Pro site
 * must never keep less than the free build.
 *
 * tick() hangs on the shared queue heartbeat (`zpdock_queue_kick`, 60 s) in the
 * framework Sweeper's shape: a claim-first daily throttle on an option so N
 * copies dispatch once, then bounded inline deletes (500 × at most 20). A tick
 * that stops at its budget re-arms for the next hour. No job rows.
 */
final class Pruner
{
    public const LAST_OPTION   = 'zpdock_security_log_last_prune';
    public const STATUS_OPTION = 'zpdock_security_log_status';

    /** The setting's range, in days. */
    public const MIN_DAYS      = 14;
    public const MAX_DAYS      = 90;
    public const DEFAULT_DAYS  = 90;

    private const INTERVAL     = DAY_IN_SECONDS;
    private const RETRY        = HOUR_IN_SECONDS;
    private const MAX_CHUNKS   = 20;

    private ?Store $store;
    private Events $events;

    public function __construct(?Store $store, ?Events $events = null)
    {
        $this->store  = $store;
        $this->events = $events ?? new Events();
    }

    /** The stored setting, clamped 14–90 at read (the schema stays a plain int). */
    public static function retentionDays(?Store $store): int
    {
        $raw = $store ? $store->get('activity-log', 'retention_days', self::DEFAULT_DAYS) : self::DEFAULT_DAYS;

        return max(self::MIN_DAYS, min(self::MAX_DAYS, (int) $raw));
    }

    /** @return array<string,mixed> */
    public static function status(): array
    {
        $s = get_option(self::STATUS_OPTION, []);

        return is_array($s) ? $s : [];
    }

    // --- the heartbeat ------------------------------------------------------

    /**
     * Throttled entry point on `zpdock_queue_kick`. The slot is claimed BEFORE
     * deleting, so copies firing on the same tick do not all prune; a loser in
     * a race affects zero rows. @return bool whether a prune ran
     */
    public function tick(?int $now = null): bool
    {
        $now  = $now ?? time();
        $last = (int) get_option(self::LAST_OPTION, 0);
        if ($now - $last < self::INTERVAL) {
            return false;
        }
        update_option(self::LAST_OPTION, $now, false);

        try {
            $this->prune($now);
        } catch (\Throwable $e) {
            do_action('zpdock_security_log_error', 'prune', $e);
        }

        return true;
    }

    /**
     * Delete rows past retention_days, then rows beyond the cap — bounded. Writes
     * the status option; a run that stopped at its budget re-arms in an hour.
     *
     * @return array<string,mixed> the status written
     */
    public function prune(int $now): array
    {
        $keep      = self::retentionDays($this->store);
        $cutoff    = $now - $keep * DAY_IN_SECONDS;

        $deleted   = 0;
        $statements = 0;
        $lastFull  = false;

        while ($statements < self::MAX_CHUNKS) {
            $n = $this->events->deleteOlderThan($cutoff, Events::CHUNK);
            $statements++;
            $deleted += $n;
            $lastFull = $n >= Events::CHUNK;
            if (!$lastFull) {
                break;
            }
        }
        if (!$lastFull) {
            $floor = $this->events->capFloor();
            while ($floor !== null && $statements < self::MAX_CHUNKS) {
                $n = $this->events->deleteBeyondCap($floor, Events::CHUNK);
                $statements++;
                $deleted += $n;
                $lastFull = $n >= Events::CHUNK;
                if (!$lastFull) {
                    break;
                }
            }
        }

        if ($lastFull) {
            // Did not converge: come back in an hour, not a day.
            update_option(self::LAST_OPTION, $now - self::INTERVAL + self::RETRY, false);
        }

        $status = [
            'at'            => $now,
            'deleted'       => $deleted,
            'rows'          => $this->events->count(),
            'converged'     => !$lastFull,
        ];
        update_option(self::STATUS_OPTION, $status, false);

        return $status;
    }
}
