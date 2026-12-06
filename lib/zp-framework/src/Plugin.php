<?php

namespace Zpdock\Framework;

use Zpdock\Framework\Admin\Dock;
use Zpdock\Framework\License\Entitlement;
use Zpdock\Framework\License\LicenseController;
use Zpdock\Framework\Migrate\Legacy;
use Zpdock\Framework\Migrate\Plan;
use Zpdock\Framework\Migrate\PrefixMigrator;
use Zpdock\Framework\Modules\Registry;
use Zpdock\Framework\Queue\Kicker;
use Zpdock\Framework\Queue\Runner;
use Zpdock\Framework\Rest\SettingsController;
use Zpdock\Framework\Settings\Schema;
use Zpdock\Framework\Settings\Store;
use Zpdock\Framework\Updates\Checker;
use Zpdock\Framework\Updates\Downloader;
use Zpdock\Framework\Updates\Info;

/**
 * Framework entrypoint. **Called by the loader, never by a main file** (loader
 * protocol 1, docs/features/framework-negotiation.md): a main file hands its
 * config and an after-boot callback to `zpdock_framework_boot()`, and the framework
 * election calls `Plugin::boot()` on the winning copy at `plugins_loaded`:0 — or
 * at once, for a plugin included after the election:
 *
 *   zpdock_framework_boot([
 *       'slug'    => 'zp-speed',
 *       'file'    => __FILE__,
 *       'modules' => [ PageCache::class, LazyLoad::class ],  // building this must autoload nothing
 *   ], static function (\Zpdock\Framework\Plugin $plugin): void {
 *       $GLOBALS['zpdock_speed'] = $plugin;
 *   });
 *
 * Calling it from a main file at include time loads this class from whichever
 * copy is included first — the pre-negotiation behaviour the election removes.
 *
 * PHP-only: wires the module registry (on `init`) and the settings REST (on
 * `rest_api_init`). No menu, no assets — the plugin owns its UI (spec §2.3).
 */
final class Plugin
{
    private string $slug;
    private string $file;
    private string $dir;
    private string $url;
    private Registry $registry;
    private Schema $schema;
    private Store $store;
    private bool $inert = false;

    /**
     * The shared migrator scope's outcome this request (`zpdock-prefix` §3.1): it runs in
     * the first boot only, and a `'held'`/`'failed'` keeps every plugin inert.
     */
    private static ?string $sharedScope = null;

    private function __construct(string $slug, string $file)
    {
        $this->slug = $slug;
        $this->file = $file;
        $this->dir  = plugin_dir_path($file);
        $this->url  = plugin_dir_url($file);
    }

    /**
     * @param array{slug:string,file:string,modules?:array<class-string>,license?:bool|array{version?:string},edition?:'pro'|'lite'} $config
     *        `license` accepts `true` (licensing on, no version reported) or a config
     *        array — `['version' => VERSION]` is what puts *this* plugin's version on the
     *        wire. The framework never reads a plugin constant to find it.
     *        `edition` (optional, default `pro`) only tells the ZP Dock Licences
     *        section what kind of build this is, so a Lite build that boots
     *        `'license' => false` reads "Lite build" there (features/dock-licenses.md).
     *        `prefix_plan` (optional) is the plugin's own rename scope for the prefix
     *        migrator — an array of {@see Plan} keys or a callable returning a Plan, so
     *        writing it at include time autoloads nothing (features/prefix-migrator.md).
     */
    public static function boot(array $config): self
    {
        $plugin = new self($config['slug'], $config['file']);
        $plugin->store    = new Store($plugin->slug);
        $plugin->schema   = new Schema();

        // Old names → new, before anything below reads or writes one (zpdock-prefix §3.1).
        // A scope another request is migrating, or one that failed, boots this plugin
        // inert for this request: no modules, no REST, a Dock row that says "updating".
        if (!self::migrate($plugin->slug, $config)) {
            $plugin->inert    = true;
            $plugin->registry = new Registry($plugin->slug, [], $plugin->schema, $plugin->store, null);
            Dock::markUpdating($plugin->slug, $plugin->file);

            return $plugin;
        }

        // Opt-in licensing: gate Pro modules behind the entitlement resolver and
        // wire the license REST + daily re-verify cron. Plugins without it are
        // fully unaffected (resolver defaults to always-entitled).
        $slug     = $plugin->slug;
        $entitled = !empty($config['license'])
            ? static fn(): bool => Entitlement::isPro($slug)
            : null;

        $plugin->registry = new Registry(
            $plugin->slug,
            $config['modules'] ?? [],
            $plugin->schema,
            $plugin->store,
            $entitled
        );

        if (!empty($config['license'])) {
            $license = is_array($config['license']) ? $config['license'] : [];
            (new LicenseController($plugin->slug, null, $license))->register();

            // Pro updates over core's update path (features/updates.md). No second boot
            // key: a licensed plugin has updates. Core only ever fires the check filter
            // for a main file whose `Update URI` names Checker::HOST, so a dev checkout
            // or a pre-release (`Update URI: false`) registers these and is never asked;
            // a Lite build boots `'license' => false` and registers nothing at all.
            (new Checker($plugin->slug, plugin_basename($plugin->file)))->register();
            (new Info($plugin->slug, $plugin->file))->register();
            (new Downloader($plugin->slug))->register();
        }

        // The ZP Dock Licences row (features/dock-licenses.md): a licensed plugin gets a
        // key input; any other says why there is nothing to paste — "Lite build" when the
        // main file declared `'edition' => 'lite'`, which a Lite build passes alongside
        // `'license' => false`, so the edition is recorded on both branches.
        $edition = ($config['edition'] ?? 'pro') === 'lite' ? 'lite' : 'pro';
        if (!empty($config['license'])) {
            Dock::markLicensed($plugin->slug, $edition, $plugin->file);
        } else {
            Dock::markEdition($plugin->slug, $edition, $plugin->file);
        }

        // Priority 0 — modules must be able to hook things that happen EARLY in
        // init. `wp_widgets_init` runs at init:1 and, on any site with widget-
        // registering plugins (WooCommerce), that is what first instantiates
        // WP_Scripts and fires `wp_default_scripts`. Booting at the default 10
        // meant a module could no longer touch script registration, heartbeat
        // settings, or anything else hooked below priority 10 — the callback was
        // added after the action had already fired, so it silently never ran.
        add_action('init', [$plugin->registry, 'boot'], 0);
        add_action('rest_api_init', static function () use ($plugin) {
            (new SettingsController(
                $plugin->slug,
                $plugin->registry,
                $plugin->schema,
                $plugin->store
            ))->register();
        });

        // Shared F2 queue wiring (idempotent across suite plugins): the WP-Cron
        // kicker and the token-gated loopback runner route. See spec §2.4.
        Kicker::boot();
        add_action('rest_api_init', [Runner::class, 'registerRoute']);

        return $plugin;
    }

    /**
     * Run the prefix migrator scopes for one boot. False when this plugin must boot inert.
     *
     * @param array<string,mixed> $config
     */
    private static function migrate(string $slug, array $config): bool
    {
        if (self::$sharedScope === null) {
            if (Legacy::oldWorldActive()) {
                // §4: a plugin on the old framework build is still active. The shared rows
                // stay where that copy reads them; the new world gets its own queue and a
                // copy of the crypto fallback, and the admin is told.
                self::$sharedScope = PrefixMigrator::coexist();
                add_action('admin_notices', [self::class, 'coexistenceNotice']);
            } else {
                self::$sharedScope = PrefixMigrator::run('framework', Plan::shared());
            }
        }
        if (in_array(self::$sharedScope, ['held', 'failed'], true)) {
            return false;
        }

        $states = [PrefixMigrator::run("{$slug}:framework", Plan::perSlug($slug))];
        if (isset($config['prefix_plan'])) {
            $plan = Plan::from($config['prefix_plan']);
            if ($plan !== null) {
                $states[] = PrefixMigrator::run($slug, $plan);
            }
        }

        return !array_intersect($states, ['held', 'failed']);
    }

    /** @internal the §4 guard's notice, hooked once per request by {@see migrate()}. */
    public static function coexistenceNotice(): void
    {
        if (!current_user_can('activate_plugins')) {
            return;
        }
        $names = Legacy::oldWorldPlugins();
        $one   = count($names) === 1;

        Admin\Notice::render(
            sprintf(
                '<strong>Finish updating your ZP plugins.</strong> %s still %s an older build. Until %s updated, ZP Dock shows twice and cross-plugin cache purges are paused.',
                $names ? implode(', ', array_map('esc_html', $names)) : 'Some ZP plugins',
                $one ? 'runs' : 'run',
                $one ? 'it is' : 'they are'
            ),
            [
                'tone'     => Admin\Notice::WARNING,
                'cta'      => admin_url('plugins.php'),
                'ctaLabel' => 'Go to Plugins',
            ]
        );
    }

    /** True when this boot skipped modules and REST because a migration is in flight. */
    public function inert(): bool
    {
        return $this->inert;
    }

    /** @internal tests only: forget this request's shared-scope outcome. */
    public static function resetMigrationState(): void
    {
        self::$sharedScope = null;
    }

    public function slug(): string
    {
        return $this->slug;
    }

    public function dir(): string
    {
        return $this->dir;
    }

    public function url(): string
    {
        return $this->url;
    }

    public function registry(): Registry
    {
        return $this->registry;
    }

    public function store(): Store
    {
        return $this->store;
    }

    public function schema(): Schema
    {
        return $this->schema;
    }
}
