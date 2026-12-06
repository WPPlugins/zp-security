<?php

namespace Zpdock\Security\Support;

/**
 * Which build is this, and what is actually in it.
 *
 * ZP Security ships twice from one source tree: the Pro zip (everything) and the
 * wordpress.org "Lite" zip, from which the release builder physically deletes
 * every Pro file named in `lite.json`. Free code therefore cannot assume a Pro
 * class exists — and must never decide by asking the licence instead, because
 * Lite has no licence stack at all and must not look as if it wants one
 * (wp.org guideline 5). See docs/features/licensing-gates.md.
 *
 * {@see has()} is the single seam for that question. One place on purpose: the
 * test suite runs against the Pro tree, where every Pro file is present, so the
 * degraded path would otherwise only be reachable by deleting files.
 * {@see pretendAbsent()} makes the seam answer "not in this build" for named
 * classes, which is how the Free side's absence cases are exercised.
 */
final class Edition
{
    /** @var array<class-string,true> Classes the current test case hides. */
    private static array $absent = [];

    /**
     * Is this the wordpress.org build? Reads the one stamped constant — the
     * builder rewrites `EDITION` exactly the way it rewrites `VERSION`, so
     * nothing here ever sniffs for files or asks the licence.
     */
    public static function isLite(): bool
    {
        return defined('Zpdock\Security\EDITION') && \Zpdock\Security\EDITION === 'lite';
    }

    /**
     * Is this class part of the build? Ask with `::class` (compile-time, so it
     * is safe to name a class the manifest drops) — never with `new` first.
     *
     * Answers from the file, never by autoloading: the main file builds its
     * module list through this at include time, before the framework election
     * has registered any `Zpdock\Framework\` autoloader, and loading e.g. `IpRules`
     * (which extends `AbstractModule`) there would be a fatal on every real zip
     * (framework-negotiation, "building the config must autoload nothing").
     * A class already loaded is present; otherwise its PSR-4 file under `inc/`
     * is — the file Lite's manifest deletes is exactly the fact asked about.
     *
     * @param class-string $class
     */
    public static function has(string $class): bool
    {
        if (isset(self::$absent[$class])) {
            return false;
        }
        if (class_exists($class, false)) {
            return true;
        }
        $prefix = 'Zpdock\\Security\\';
        if (strpos($class, $prefix) !== 0) {
            return false;
        }

        return is_file(dirname(__DIR__) . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php');
    }

    /**
     * Filter a class list down to what this build ships — the module list in
     * the main file is built this way, so a Lite registry simply never hears
     * about the modules whose files are gone.
     *
     * @param array<class-string> $classes
     * @return array<class-string>
     */
    public static function present(array $classes): array
    {
        return array_values(array_filter($classes, [self::class, 'has']));
    }

    /**
     * Test-only seam: make {@see has()} report these classes as dropped, so a
     * case can prove the Free side degrades. Call with `[]` to restore — the
     * suite's per-case reset helper does that before every case.
     *
     * @param array<class-string> $classes
     */
    public static function pretendAbsent(array $classes): void
    {
        self::$absent = array_fill_keys($classes, true);
    }
}
