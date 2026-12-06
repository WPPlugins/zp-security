<?php

namespace Zpdock\Security\Modules;

use Zpdock\Framework\Modules\AbstractModule;

/**
 * Two-factor authentication — a second step after the password. Free in full
 * since the 2026-10-24 pricing reset (docs/features/2fa.md); built by the
 * `two-factor` chunk (docs/build/two-factor.md).
 *
 * ⚠ NOT IN THIS RELEASE (`honest-shells`, 2026-10-29): no enrolment, no
 * challenge, no enforcement. So the module is *held* — blockers() keeps the
 * Registry from enabling it (`/modules` answers 409 `zpdock_module_blocked` with
 * the reason below) — and it declares no settings, so the framework settings
 * REST answers 404 `zpdock_unknown_module` for `2fa` instead of storing options
 * nothing reads. Both come back with the `two-factor` chunk's first slice.
 */
final class TwoFactor extends AbstractModule
{
    /** The one sentence every surface shows (the 409 message, the module row). */
    public const NOT_IN_RELEASE = 'Two-factor authentication is not in this release of ZP Security. It will be free when it ships.';

    public static function id(): string
    {
        return '2fa';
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
        // TODO(per-user-state): the `two-factor` chunk — per-user state, email OTP, TOTP, recovery codes and
        // the enforcement policy, with the recovery constant always bypassing so
        // the last admin can't be locked out. Drop blockers() in the same slice.
    }
}
