<?php

/**
 * ZP Security — release autoloader. GENERATED, DO NOT EDIT.
 *
 * Written by `tools/build-plugin.mjs` from `tools/templates/release-autoload.php`
 * and only ever exists inside a built zip. The workspace keeps a different
 * `autoload.php` — the dev one, which hops to `../../packages/zp-framework/src`
 * and dies anywhere but this monorepo. This file replaces it at build time.
 *
 * Two jobs:
 *
 * 1. PSR-4 for the plugin's own `Zpdock\Security\` → `inc/`. Unconditional.
 * 2. Register the copy of `Zpdock\Framework\` embedded at `lib/zp-framework/src` as a
 *    *candidate* — framework 0.7.0 — and load nothing from it.
 *
 * Why (2) is an election and not a claim. The embedded framework is **not**
 * namespace-prefixed (`release-pipeline` blueprint, deviation 1), so N suite
 * plugins on one site each ship a copy of the same `Zpdock\Framework\` classes, and
 * exactly one may be loaded: the framework keeps cross-plugin registries in class
 * statics (`Queue::$handlers`, `Admin\Dock::$registered`). Loader protocol 1
 * (inlined below from `packages/zp-framework/loader/protocol.php`) picks that one
 * copy at `plugins_loaded`:0 — **the highest framework version present boots,
 * whatever order WordPress included the plugins in** (tie → first registered) —
 * and only then boots every plugin, through the `zpdock_framework_boot()` each main
 * file calls instead of `Plugin::boot()`. Spec:
 * packages/zp-framework/docs/features/framework-negotiation.md.
 *
 * Mixed with a zip built before negotiation: that loader claims `Zpdock\Framework\` at
 * include time and its main file boots at include time, so its copy wins by
 * include order; the election defers to it and the "built against a newer
 * framework" notice says so.
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * ZP Framework loader protocol 1 — register, elect, deferred boot.
 *
 * Spec: docs/features/framework-negotiation.md. Blueprint: docs/build/release-pipeline.md
 * "Framework negotiation — the newest copy boots".
 *
 * ONE SOURCE, TWO CONSUMERS. Every plugin's dev `autoload.php` `require_once`s this file;
 * `tools/build-plugin.mjs` inlines it into each generated release `autoload.php` (the
 * template's LOADER_PROTOCOL slot). So a zip and a workspace checkout run the same
 * protocol, and a site with N suite plugins defines these functions once — whichever
 * loader is included first — because every definition is `function_exists()`-guarded.
 *
 * Plain global functions on purpose, never a `Zpdock\Framework\` class: a class would have to
 * be loaded from *some* embedded copy before the election picks one, which is exactly
 * the thing being removed. Nothing here may touch a `Zpdock\Framework\` class with autoload
 * on before `zpdock_framework_elect()` has registered the winner's autoloader.
 *
 * The contract (protocol 1):
 *
 * - `zpdock_framework_register($version, $dir, $plugin, $name)` — a loader's only include-time
 *   act for the framework: append a candidate `{version, dir, plugin, name}` to
 *   `$GLOBALS['zpdock_framework_candidates']`. Registers no autoloader. The first call hooks
 *   the election on `plugins_loaded`:0; a call after `plugins_loaded` has fired elects
 *   at once (late include: uninstall.php, activate_plugin(), WP-CLI) or, when the
 *   election already ran, simply joins the recorded winner.
 * - `zpdock_framework_boot(array $config, ?callable $then)` — what a main file calls instead
 *   of `Plugin::boot()`. Queued until the election, then `Plugin::boot($config)` on the
 *   winning copy and `$then($plugin)`, in registration order. After the election it
 *   boots at once.
 * - `zpdock_framework_elect()` — runs once. Highest `version_compare()` wins, tie → first
 *   registered. If a `Zpdock\Framework\` copy is already loaded or claimed (a pre-negotiation
 *   loader won by include order) it defers to that copy instead of electing. Writes
 *   `$GLOBALS['zpdock_framework_loader']` = `{version, dir, plugin, preloaded}` — the keys the
 *   old claim used, plus `preloaded`: the `Zpdock\Framework\*` classes already declared when
 *   the election ran (`[]` on a healthy site; anything else is a main file that loaded
 *   the framework before the election). `$GLOBALS['zpdock_framework_elected']` records how:
 *   `'elected'` or `'deferred'`.
 *
 * An incompatible change to any of this is a NEW function name (`zpdock_framework_boot_2()`),
 * with the old one kept answering — the first loader included may be the oldest, so
 * reading a protocol number out of a global is not enough.
 */

if (!function_exists('zpdock_framework_register')) {
    /**
     * Register this copy as a candidate. Call once per plugin, inside the loader's
     * per-slug idempotency guard, so a second `require` adds no second candidate.
     */
    function zpdock_framework_register(string $version, string $dir, string $plugin, string $name = ''): void
    {
        $GLOBALS['zpdock_framework_candidates'][] = [
            'version' => $version,
            'dir'     => $dir,
            'plugin'  => $plugin,
            'name'    => $name !== '' ? $name : $plugin,
        ];

        if (!empty($GLOBALS['zpdock_framework_elected'])) {
            return; // late include after the election: join the recorded winner
        }
        if (function_exists('did_action') && did_action('plugins_loaded')) {
            zpdock_framework_elect(); // late include, no election yet: elect now
            return;
        }
        if (empty($GLOBALS['zpdock_framework_election_hooked'])) {
            $GLOBALS['zpdock_framework_election_hooked'] = true;
            add_action('plugins_loaded', 'zpdock_framework_elect', 0);
        }
    }
}

if (!function_exists('zpdock_framework_boot')) {
    /**
     * Boot a plugin on the winning framework copy. `$config` is what `Plugin::boot()`
     * takes; building it must autoload nothing (it is evaluated at include time).
     * `$then` receives the `Zpdock\Framework\Plugin` instance — everything a main file used
     * to do with `Plugin::boot()`'s return value goes there.
     */
    function zpdock_framework_boot(array $config, ?callable $then = null): void
    {
        if (empty($GLOBALS['zpdock_framework_elected']) && function_exists('did_action') && did_action('plugins_loaded')) {
            zpdock_framework_elect();
        }
        if (empty($GLOBALS['zpdock_framework_elected'])) {
            $GLOBALS['zpdock_framework_boot_queue'][] = [$config, $then];
            return;
        }
        zpdock_framework_boot_now($config, $then);
    }
}

if (!function_exists('zpdock_framework_boot_now')) {
    /** @internal the election's (and a late boot's) one way into `Plugin::boot()`. */
    function zpdock_framework_boot_now(array $config, ?callable $then = null): void
    {
        $plugin = \Zpdock\Framework\Plugin::boot($config);
        // Inert (the prefix migrator is moving this plugin's data in another request):
        // the main file's after-boot work waits for a request where the plugin boots.
        if ($then !== null && !(method_exists($plugin, 'inert') && $plugin->inert())) {
            $then($plugin);
        }
    }
}

if (!function_exists('zpdock_framework_elect')) {
    /** The election. Hooked on `plugins_loaded`:0 by the first loader; runs once. */
    function zpdock_framework_elect(): void
    {
        if (!empty($GLOBALS['zpdock_framework_elected'])) {
            return;
        }

        $candidates = $GLOBALS['zpdock_framework_candidates'] ?? [];
        $preloaded  = array_values(array_filter(
            get_declared_classes(),
            static fn(string $class): bool => strpos($class, 'Zpdock\\Framework\\') === 0
        ));

        if (class_exists('Zpdock\\Framework\\Plugin', false) || isset($GLOBALS['zpdock_framework_loader'])) {
            // A pre-negotiation copy got there first (its loader claimed at include time,
            // its main file booted at include time). It cannot be undone in-request:
            // record it as the winner and register nothing.
            $claim = is_array($GLOBALS['zpdock_framework_loader'] ?? null) ? $GLOBALS['zpdock_framework_loader'] : null;
            if ($claim !== null) {
                $winner = [
                    'version' => (string) ($claim['version'] ?? ''),
                    'dir'     => (string) ($claim['dir'] ?? ''),
                    'plugin'  => (string) ($claim['plugin'] ?? ''),
                ];
            } else {
                // Loaded without a claim (a dev loader, or a build older than the claim).
                // Autoload is fine here: that copy's own autoloader serves the question.
                $file   = (new \ReflectionClass('Zpdock\\Framework\\Plugin'))->getFileName();
                $winner = [
                    'version' => class_exists('Zpdock\\Framework\\Version') ? (string) \Zpdock\Framework\Version::VERSION : '',
                    'dir'     => $file !== false ? dirname($file) . '/' : '',
                    'plugin'  => '',
                ];
            }
            $GLOBALS['zpdock_framework_elected'] = 'deferred';
        } else {
            $best = null;
            foreach ($candidates as $candidate) {
                if ($best === null || version_compare($candidate['version'], $best['version'], '>')) {
                    $best = $candidate; // strictly greater: a tie keeps the first registered
                }
            }
            if ($best === null) {
                // Nothing registered and nothing preloaded: no copy to boot from. Say so
                // instead of returning quietly, or a late zpdock_framework_boot() would queue
                // forever with no trace (a main file that calls it without requiring a
                // loader that registers a candidate).
                trigger_error('zpdock_framework_boot(): no framework candidate registered', E_USER_WARNING);
                return;
            }
            $dir = $best['dir'];
            spl_autoload_register(static function (string $class) use ($dir): void {
                if (strpos($class, 'Zpdock\\Framework\\') !== 0) {
                    return;
                }
                $file = $dir . str_replace('\\', '/', substr($class, strlen('Zpdock\\Framework\\'))) . '.php';
                if (file_exists($file)) {
                    require $file;
                }
            });
            $winner = ['version' => $best['version'], 'dir' => $dir, 'plugin' => $best['plugin']];
            $GLOBALS['zpdock_framework_elected'] = 'elected';
        }

        $GLOBALS['zpdock_framework_loader'] = $winner + ['preloaded' => $preloaded];

        // The floor notice: one per candidate built against a newer framework than the one
        // that runs. Among negotiation-aware copies the winner is never older than any
        // candidate, so this only ever speaks when a pre-negotiation copy won.
        foreach ($candidates as $candidate) {
            if ($winner['version'] !== '' && version_compare($candidate['version'], $winner['version'], '>')) {
                zpdock_framework_floor_notice($candidate, $winner);
            }
        }

        $queue = $GLOBALS['zpdock_framework_boot_queue'] ?? [];
        $GLOBALS['zpdock_framework_boot_queue'] = [];
        foreach ($queue as [$config, $then]) {
            zpdock_framework_boot_now($config, $then);
        }
    }
}

if (!function_exists('zpdock_framework_floor_notice')) {
    /**
     * @internal queue the "built against a newer framework" notice for one candidate.
     *
     * @param array{version:string,plugin:string,name:string} $candidate
     * @param array{version:string,plugin:string}             $winner
     */
    function zpdock_framework_floor_notice(array $candidate, array $winner): void
    {
        $mine   = $candidate['version'];
        $theirs = $winner['version'];
        $owner  = $winner['plugin'];
        $name   = $candidate['name'];

        add_action('admin_notices', static function () use ($mine, $theirs, $owner, $name): void {
            if (!current_user_can('activate_plugins') || !class_exists('Zpdock\\Framework\\Admin\\Notice')) {
                return;
            }

            $source = $owner !== ''
                ? sprintf('supplied by %s', esc_html($owner))
                : 'already loaded on this site';

            \Zpdock\Framework\Admin\Notice::render(
                sprintf(
                    '<strong>%s</strong> was built against ZP Framework %s, but this site is running %s (%s). Update the other ZP plugins to their matching build — until then some features here may be missing or misbehave.',
                    esc_html($name),
                    esc_html($mine),
                    esc_html($theirs),
                    $source
                ),
                ['tone' => \Zpdock\Framework\Admin\Notice::WARNING]
            );
        });
    }
}

/*
 * Idempotent by construction: `uninstall.php` requires this file too, and does
 * so in a request where the plugin's main file may already have run. The
 * candidate is appended inside the guard, so a second `require` is not a second
 * entry in the election.
 */
if (!isset($GLOBALS['zpdock_autoload_zp-security'])) {
    $GLOBALS['zpdock_autoload_zp-security'] = true;

    // No file-scope variable here: this file is required at global scope, so any
    // `$name` it sets becomes a global the directory counts against the prefix.
    // `__DIR__` is resolved at compile time, inside the closure too.
    spl_autoload_register(static function (string $class): void {
        $prefix = 'Zpdock\Security\\';
        if (strpos($class, $prefix) !== 0) {
            return;
        }
        $relative = substr($class, strlen($prefix));
        $file     = __DIR__ . '/inc/' . str_replace('\\', '/', $relative) . '.php';
        if (file_exists($file)) {
            require $file;
        }
    });

    zpdock_framework_register('0.7.0', __DIR__ . '/lib/zp-framework/src/', 'zp-security', 'ZP Security');
}
