<?php

namespace Zpdock\Security\Support;

use Zpdock\Framework\Migrate\Legacy;

/**
 * The escape hatch that guarantees an admin can always get back in. Defining
 * `ZPDOCK_SECURITY_DISABLE` (truthy) in wp-config.php turns off every enforcement
 * that can keep the admin out — the lockout check, the custom login URL, and
 * ip-rules' deny list (widened from "login-facing" 2026-10-23, ip-rules
 * `enforcement`) — so a misconfigured lockout, a forgotten custom slug or a
 * deny entry covering the admin's own address is never terminal
 * (implementation plan §1.4). It bypasses enforcement only: the REST routes
 * stay, so the admin can delete the entry that locked them out.
 *
 * Read through `Legacy::constant()`: the users' wp-config files are never
 * edited, so the constant from before the zpdock rename (`ZP_` + the rest of
 * the name) keeps working as the same rescue switch (root
 * docs/build/zpdock-prefix.md §3.3, `security-prefix`).
 *
 * It deliberately does NOT touch the hardening/headers tweaks: those can't lock
 * anyone out, and leaving them on keeps the site protected while recovering.
 */
final class Recovery
{
    public static function isActive(): bool
    {
        return (bool) Legacy::constant('ZPDOCK_SECURITY_DISABLE');
    }
}
