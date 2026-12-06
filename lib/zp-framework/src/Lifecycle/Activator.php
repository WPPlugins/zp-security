<?php

namespace Zpdock\Framework\Lifecycle;

use Zpdock\Framework\Contracts;
use Zpdock\Framework\Queue\Kicker;
use Zpdock\Framework\Queue\Runner;
use Zpdock\Framework\Queue\Schema as QueueSchema;

/** Seed default options on activation. Wire from the plugin's activation hook. */
final class Activator
{
    /** @param array<string,array<string,mixed>> $settingsDefaults */
    public static function activate(string $slug, array $settingsDefaults = []): void
    {
        if (get_option("zpdock_{$slug}_modules", null) === null) {
            add_option("zpdock_{$slug}_modules", []);
        }
        if (get_option("zpdock_{$slug}_settings", null) === null) {
            add_option("zpdock_{$slug}_settings", $settingsDefaults, '', 'no');
        }

        // Shared F2 queue infrastructure (idempotent — safe from every suite plugin).
        QueueSchema::install();
        Runner::ensureToken();
        Kicker::install();

        // Track queue consumers so Deactivator only unschedules the kicker when
        // the LAST suite plugin using the shared queue deactivates.
        $consumers        = get_option(Contracts::QUEUE_CONSUMERS_OPTION, []);
        $consumers        = is_array($consumers) ? $consumers : [];
        $consumers[$slug] = true;
        update_option(Contracts::QUEUE_CONSUMERS_OPTION, $consumers, false);
    }
}
