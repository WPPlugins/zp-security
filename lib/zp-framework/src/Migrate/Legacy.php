<?php

namespace Zpdock\Framework\Migrate;

/**
 * The one rule, backwards (root docs/build/zpdock-prefix.md §3). Every code-level name
 * the suite renamed gained `dock` after its leading `zp` mechanically, so an old name is
 * never written down anywhere — not in code, not in a comment: it is derived from the
 * new one, here, and only here. The rule drops the `dock` again from the leading stem
 * of `zpdock_…`, `_zpdock_…`, `zpdock-…`, `ZPDOCK_…`, `zpdock<Name>` and the
 * `Zpdock\<Name>\…` namespaces (whose two segments fold back into one).
 *
 * A name that does not start with a renamed stem comes back unchanged.
 */
final class Legacy
{
    /**
     * The function an old-world (pre-0.7.0) framework copy defines from its loader.
     * A property, not a constant, only so the framework's own tests can point the probe
     * at a fixture function; nothing in a release writes it.
     *
     * @internal
     */
    public static string $probe = 'zpdock_framework_register';

    public static function of(string $new): string
    {
        foreach (['_zpdock' => '_zp', 'zpdock' => 'zp', 'ZPDOCK' => 'ZP'] as $stem => $old) {
            if (strncmp($new, $stem, strlen($stem)) === 0) {
                $rest = substr($new, strlen($stem));
                // `zpdock_…`, `zpdock-…`, `ZPDOCK_…`, `zpdock<Name>` (JS globals): a stem
                // followed by a separator or an upper-case letter. `zpdockx` is no rename.
                if ($rest === '' || strpbrk($rest[0], '_-') !== false || ctype_upper($rest[0])) {
                    return $old . $rest;
                }
            }
        }
        // Namespaces: the two leading segments fold back into one.
        if (preg_match('/^(\\\\?)Zpdock\\\\([A-Z][A-Za-z0-9]*)(.*)$/s', $new, $m)) {
            return $m[1] . 'Zp' . $m[2] . $m[3];
        }

        return $new;
    }

    /**
     * A wp-config constant under its new name, else under its old one. Users' wp-config
     * files are never edited, so a rescue switch (zp-security's `…_SECURITY_DISABLE`)
     * must keep working after the rename.
     *
     * @return mixed null when neither is defined
     */
    public static function constant(string $new)
    {
        if (defined($new)) {
            return constant($new);
        }
        $old = self::of($new);

        return $old !== $new && defined($old) ? constant($old) : null;
    }

    /**
     * True while a plugin built on the old framework (whose loader defines the old
     * name of `zpdock_framework_register()`) is still active. Reliable from
     * `plugins_loaded` on: every active plugin file has been included by then, and each
     * old loader defines the function at include time.
     */
    public static function oldWorldActive(): bool
    {
        return function_exists(self::of(self::$probe));
    }

    /**
     * The plugin names the old-world copy registered as candidates (the old name of
     * `$GLOBALS['zpdock_framework_candidates']`), for the coexistence notice.
     *
     * @return list<string>
     */
    public static function oldWorldPlugins(): array
    {
        $candidates = $GLOBALS[self::of('zpdock_framework_candidates')] ?? [];
        $names      = [];
        foreach (is_array($candidates) ? $candidates : [] as $candidate) {
            if (is_array($candidate)) {
                $name = (string) ($candidate['name'] ?? ($candidate['plugin'] ?? ''));
                if ($name !== '') {
                    $names[$name] = true;
                }
            }
        }

        return array_keys($names);
    }
}
