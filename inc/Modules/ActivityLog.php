<?php

namespace Zpdock\Security\Modules;

use Zpdock\Framework\Modules\AbstractModule;
use Zpdock\Framework\Queue\Kicker;
use Zpdock\Security\Log\Listener;
use Zpdock\Security\Log\Pruner;

/**
 * Activity log — every security-relevant event becomes one row in a capped,
 * indexed table (`zpdock_security_events`), shown on the Activity tab. It shows
 * and keeps retention_days (14–90, the site's choice) in every build; Pro adds
 * only the CSV export (the in-place gate lives in Rest\ProController). Spec: docs/features/activity-log.md · chunk:
 * docs/build/activity-log.md.
 *
 * register() wires the listener and the heartbeat pruner; module off = zero
 * hooks. The REST reads stay registered in Rest\Controller either way — the
 * rows are facts that happened.
 */
final class ActivityLog extends AbstractModule
{
    public static function id(): string
    {
        return 'activity-log';
    }

    public static function defaultEnabled(): bool
    {
        return true;
    }

    public function settingsSchema(): array
    {
        return [
            // Days to show and keep, 14–90 (clamped at read, Log\Pruner::retentionDays);
            // no tier caps it (`security-review-round1`).
            'retention_days' => ['type' => 'int', 'default' => Pruner::DEFAULT_DAYS],
            // Also record post.published / post.trashed (editorial, off by default).
            'log_posts'      => ['type' => 'bool', 'default' => false],
            // Zero the last IPv4 octet / last 80 IPv6 bits before storing.
            'anonymize_ip'   => ['type' => 'bool', 'default' => false],
        ];
    }

    public function register(): void
    {
        (new Listener($this->store))->register();

        $pruner = new Pruner($this->store);
        add_action(Kicker::HOOK, static function () use ($pruner): void {
            $pruner->tick();
        });
    }

    /**
     * The resume row, written directly: the module was off, so its hooks are
     * not wired yet in this request (Registry::activate() runs after this).
     */
    public function onEnable(): void
    {
        if (!Listener::wired()) {
            (new Listener($this->store))->record('settings.changed', [
                'severity' => 1,
                'object'   => self::id() . ' enabled',
            ]);
        }
    }

    /**
     * The last row. When the listener is wired in this request the modules-option
     * adapter has already written it (update_option fires before onDisable());
     * only an unwired request writes it here. The rows themselves stay —
     * retention resumes on re-enable.
     */
    public function onDisable(): void
    {
        if (!Listener::wired()) {
            (new Listener($this->store))->record('settings.changed', [
                'severity' => 1,
                'object'   => self::id() . ' disabled',
            ]);
        }
    }
}
