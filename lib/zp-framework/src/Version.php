<?php

namespace Zpdock\Framework;

/**
 * The embedded copy's own version — and the number the framework election compares.
 *
 * Only interesting because the framework is embedded rather than installed: a
 * site can carry N copies (one per suite plugin) while exactly **one** of them
 * is ever loaded. Since 0.3.0 that one is chosen by election, not by load order:
 * every plugin's loader registers its copy as a candidate under this version, and
 * at `plugins_loaded`:0 the highest version present boots, whatever order
 * WordPress included the plugins in (tie → first registered). See loader
 * protocol 1 in `loader/protocol.php` and docs/features/framework-negotiation.md.
 * The one exception is a site still carrying a zip built before negotiation: that
 * copy loads at include time, the election defers to it, and a notice says so.
 *
 * Bumped by hand, with the framework's own semver — never stamped by the build,
 * because a build stamp would make every plugin's embedded copy claim a
 * different version of the same code. Additive within 0.x: a plugin built
 * against 0.3.0 runs on any later 0.x; removing or renaming public surface a main
 * file reaches is a loader-protocol bump (`zpdock_framework_boot_2()`), not a minor.
 */
final class Version
{
    public const VERSION = '0.7.0';

    /**
     * The version of the copy that is actually loaded — which, on a site with
     * several suite plugins, may not be the copy shipped inside the plugin
     * asking. Among negotiation-aware plugins it is the highest copy present,
     * by construction.
     */
    public static function current(): string
    {
        return self::VERSION;
    }
}
