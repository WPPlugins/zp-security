<?php

namespace Zpdock\Framework;

/**
 * Cross-plugin shared strings. These are the ONLY symbols deliberately NOT
 * namespace-prefixed at build (spec §3) — they are the contract between two
 * suite plugins that may embed different framework versions. APPEND-ONLY:
 * renaming any of these is a suite-wide breaking change (spec §4).
 */
final class Contracts
{
    /** Shared custom table for the F2 job queue (unprefixed on purpose). */
    public const JOBS_TABLE = 'zpdock_jobs';

    /**
     * Option tracking which suite plugins currently use the shared queue
     * ([slug => true]). Activation registers, deactivation unregisters; the
     * cron kicker is only unscheduled when the LAST consumer deactivates.
     */
    public const QUEUE_CONSUMERS_OPTION = 'zpdock_queue_consumers';

    /** Event-bus topic prefix: do_action(Contracts::event('backup.started')). */
    public const EVENT_PREFIX = 'zpdock_suite/';

    /**
     * Top-level admin menu slug owned by the ZP Dock hub ({@see Admin\Dock}).
     * Every suite app attaches its page as a submenu under it, whichever app
     * creates the parent first.
     */
    public const DOCK_MENU_SLUG = 'zpdock_dock';

    public static function event(string $topic): string
    {
        return self::EVENT_PREFIX . $topic;
    }

    private function __construct()
    {
    }
}
