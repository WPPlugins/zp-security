<?php

namespace Zpdock\Framework\Queue;

/**
 * WP-Cron "kicker": a 60s heartbeat that calls {@see Runner::spawn()} so the
 * queue still drains when nothing is actively dispatching (and as the fallback
 * when loopback POSTs are blocked). See zp-backup-implementation.md §2.4.
 *
 * Shared hook across the suite — install() is idempotent.
 */
final class Kicker
{
    public const HOOK     = 'zpdock_queue_kick';
    private const EVERY   = 'zpdock_minutely';

    /** Register the schedule + handlers. Call once at framework boot. */
    public static function boot(): void
    {
        add_filter('cron_schedules', [self::class, 'addInterval']);
        add_action(self::HOOK, [Runner::class, 'spawn']);
        // Retention rides the heartbeat rather than scheduling a second global
        // event — the Sweeper throttles itself to roughly hourly, so a 60s tick
        // costs one option read.
        add_action(self::HOOK, [Sweeper::class, 'tick']);
    }

    /** Schedule the recurring kick. Call from each plugin's Activator (idempotent). */
    public static function install(): void
    {
        if (!wp_next_scheduled(self::HOOK)) {
            wp_schedule_event(time() + 60, self::EVERY, self::HOOK);
        }
    }

    public static function uninstall(): void
    {
        $ts = wp_next_scheduled(self::HOOK);
        if ($ts) {
            wp_unschedule_event($ts, self::HOOK);
        }
    }

    /** @param array<string,array<string,mixed>> $schedules */
    public static function addInterval(array $schedules): array
    {
        $schedules[self::EVERY] = [
            'interval' => 60,
            'display'  => 'Every minute (ZP queue)',
        ];

        return $schedules;
    }
}
