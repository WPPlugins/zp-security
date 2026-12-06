<?php

namespace Zpdock\Security\Modules;

use Zpdock\Framework\Modules\AbstractModule;

/**
 * File integrity scanner — will compare WordPress core files against the
 * official wordpress.org checksums and report anything altered, never
 * modifying files (docs/features/integrity-scan.md, chunk
 * docs/build/integrity-scan.md).
 *
 * ⚠ NOT IN THIS RELEASE (`honest-shells`, 2026-10-29): no queue job, no
 * checksum fetch, no findings. The module is *held* — blockers() keeps the
 * Registry from enabling it (`/modules` answers 409 `zpdock_module_blocked`) — and
 * declares no settings, so nothing can be stored for it. `/scan` answers the
 * not-available shape (Rest\Controller::scanBlock()). All of it goes with the
 * chunk's first slice.
 */
final class IntegrityScan extends AbstractModule
{
    /** The one sentence every surface shows (the 409 message, /scan, the tab). */
    public const NOT_IN_RELEASE = 'The file integrity scanner is not in this release of ZP Security.';

    public static function id(): string
    {
        return 'integrity-scan';
    }

    public static function defaultEnabled(): bool
    {
        return false;
    }

    public function blockers(): array
    {
        return [[
            'id'     => 'not-in-this-release',
            'label'  => 'Not in this release',
            'reason' => self::NOT_IN_RELEASE,
        ]];
    }

    public function register(): void
    {
        // TODO(checksum-sources): the chunked queue job that fetches core
        // checksums and diffs them. Drop blockers() and restore the settings
        // schema (schedule, email report — Pro) with the slices that read them.
    }
}
