<?php

namespace Zpdock\Framework\Lifecycle;

use Zpdock\Framework\Contracts;
use Zpdock\Framework\Queue\Kicker;
use Zpdock\Framework\Queue\Sweeper;

/**
 * Per-plugin deactivation cleanup. Wire from the plugin's deactivation hook:
 *
 *     register_deactivation_hook(__FILE__, fn() => Deactivator::deactivate(SLUG));
 *
 * The shared queue kicker cron is only removed when the LAST suite plugin
 * using the queue deactivates (the zpdock_jobs table and its jobs are shared).
 */
final class Deactivator
{
    public static function deactivate(string $slug): void
    {
        $consumers = get_option(Contracts::QUEUE_CONSUMERS_OPTION, []);
        $consumers = is_array($consumers) ? $consumers : [];
        unset($consumers[$slug]);

        if ($consumers) {
            update_option(Contracts::QUEUE_CONSUMERS_OPTION, $consumers, false);
            return;
        }

        delete_option(Contracts::QUEUE_CONSUMERS_OPTION);
        Kicker::uninstall();
        Sweeper::uninstall();
    }
}
