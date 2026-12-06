<?php

namespace Zpdock\Framework\Admin;

use Zpdock\Framework\Contracts;
use Zpdock\Framework\License\LicenseController;
use Zpdock\Framework\Suite\Catalog;

/**
 * The "ZP Dock" hub — a shared top-level admin menu that first-party apps
 * (ZP Speed, and others to come) hang their own submenu under. It is the one
 * home for the suite: every app lives here, and each one owns its own
 * licensing (see {@see \Zpdock\Framework\License\LicenseManager}) and ships updates
 * through WordPress core.
 *
 * Any app registers itself with one call on `admin_menu`:
 *
 *   Dock::register([
 *       'page_title' => 'ZP Speed',
 *       'menu_title' => 'ZP Speed',
 *       'slug'       => 'zp-speed',
 *       'callback'   => [Page::class, 'render'],
 *   ]);
 *
 * The parent is created lazily and idempotently, so the order apps load in — and
 * how many there are — doesn't matter.
 */
final class Dock
{
    /** Top-level hub slug (cross-plugin contract — every app races to create it). */
    public const SLUG = Contracts::DOCK_MENU_SLUG;

    /** The admin_enqueue_scripts hook suffix for the ZP Dock landing page. */
    private const PAGE_HOOK = 'toplevel_page_zpdock_dock';

    /** Bootstrap global the Dock admin-ui reads on load. */
    private const BOOT_VAR = 'zpdockDock';

    /** Handle/id stem for the Dock's inline admin-ui assets. */
    private const ASSET_HANDLE = 'zpdock-dock-admin-ui';

    /** The boot spinner landing() paints until the bundle mounts; inlined by bootAssets(). */
    private const BOOT_CSS = '#zp-dock-root .zp-boot{display:flex;flex-direction:column;align-items:center;'
        . 'justify-content:center;min-height:60vh;gap:14px;color:#50575e}'
        . '#zp-dock-root .zp-boot-spinner{width:36px;height:36px;border:3px solid #dcdcde;'
        . 'border-top-color:#0A65F7;border-radius:50%;animation:zp-dock-boot-spin .8s linear infinite}'
        . '#zp-dock-root .zp-boot p{margin:0;font-size:13px}'
        . '@keyframes zp-dock-boot-spin{to{transform:rotate(360deg)}}';

    private static bool $parentDone = false;

    /**
     * Apps that have registered a submenu this request — i.e. the plugins that
     * are installed and active — keyed by slug, in registration order, each with
     * the `menu_title` it registered under. The suite catalog reads the keys to
     * mark apps "active" vs "available"; the Licences section reads the names.
     *
     * @var array<string,array{name:string}>
     */
    private static array $registered = [];

    /**
     * Slugs whose plugin booted the framework's `License/` stack this request.
     * Marked by {@see \Zpdock\Framework\Plugin::boot()} (features/dock-licenses.md).
     * Like `$registered`, it lives on the one elected copy of this class.
     *
     * @var array<string,true>
     */
    private static array $licensed = [];

    /**
     * The edition each booted plugin declared ('pro' unless its main file said
     * `'edition' => 'lite'`), licensed or not — a Lite build boots without
     * `License/`, and its row must still say "Lite build".
     *
     * @var array<string,string>
     */
    private static array $editions = [];

    /**
     * The main plugin file each booted plugin passed to `Plugin::boot()`, keyed by
     * slug. Read only by {@see licenses()}, for the `Plugin Name` header of a
     * licensed plugin that registered no Dock submenu (slice `licensed-without-page`).
     *
     * @var array<string,string>
     */
    private static array $files = [];

    /**
     * Slugs that booted inert this request because the prefix migrator was moving their
     * data (features/prefix-migrator.md): their row says "updating" instead of offering
     * a key.
     *
     * @var array<string,true>
     */
    private static array $updating = [];

    /**
     * Register an app as a submenu under ZP Dock (creating the hub if needed).
     *
     * @param array{
     *   page_title:string, menu_title:string, slug:string, callback:callable,
     *   capability?:string, position?:int|null
     * } $app
     */
    public static function register(array $app): void
    {
        self::ensureParent();

        self::$registered[$app['slug']] = ['name' => (string) $app['menu_title']];

        add_submenu_page(
            self::SLUG,
            $app['page_title'],
            $app['menu_title'],
            $app['capability'] ?? 'manage_options',
            $app['slug'],
            $app['callback'],
            $app['position'] ?? null
        );
    }

    /**
     * The apps active this request (they registered a submenu), keyed by slug.
     *
     * @return array<string,array{name:string}>
     */
    public static function registered(): array
    {
        return self::$registered;
    }

    /**
     * Record that `$slug` booted the licence stack. Idempotent: a second call
     * overwrites with what the plugin declared. A registered slug never marked
     * gets a "nothing to activate" row on the Dock; a marked slug gets a key row
     * whether or not it registered a submenu. `$file` is the plugin's main file,
     * the source of a page-less row's name.
     */
    public static function markLicensed(string $slug, string $edition = 'pro', string $file = ''): void
    {
        self::$licensed[$slug] = true;
        self::markEdition($slug, $edition, $file);
    }

    /** Record the edition (and main file) a plugin booted with, licensed or not. Idempotent. */
    public static function markEdition(string $slug, string $edition, string $file = ''): void
    {
        self::$editions[$slug] = $edition === 'lite' ? 'lite' : 'pro';
        if ($file !== '') {
            self::$files[$slug] = $file;
        }
    }

    /** Record that `$slug` booted inert while its data moves to the new names. Idempotent. */
    public static function markUpdating(string $slug, string $file = ''): void
    {
        self::$updating[$slug] = true;
        if ($file !== '') {
            self::$files[$slug] = $file;
        }
    }

    /**
     * One row per registered app (registration order), then one per plugin that
     * booted the licence stack without registering a submenu (boot order), for
     * the Dock's Licences section. `page` says whether the row's plugin has a
     * Dock submenu. A licensed row carries the same non-secret snapshot
     * `GET <slug>/v1/license` returns; never a key, never a token. Pure read.
     *
     * @return list<array{slug:string,name:string,page:bool,licensed:bool,edition:string,license:array<string,mixed>|null,updating:bool}>
     */
    public static function licenses(): array
    {
        $rows = [];
        foreach (self::$registered as $slug => $app) {
            $rows[] = self::licenseRow((string) $slug, $app['name'], true);
        }
        foreach (self::$licensed + self::$updating as $slug => $_) {
            $slug = (string) $slug;
            if (!isset(self::$registered[$slug])) {
                $rows[] = self::licenseRow($slug, self::headerName($slug), false);
            }
        }

        return $rows;
    }

    /** @return array{slug:string,name:string,page:bool,licensed:bool,edition:string,license:array<string,mixed>|null,updating:bool} */
    private static function licenseRow(string $slug, string $name, bool $page): array
    {
        $licensed = isset(self::$licensed[$slug]);

        return [
            'slug'     => $slug,
            'name'     => $name,
            'page'     => $page,
            'licensed' => $licensed,
            'edition'  => self::$editions[$slug] ?? 'pro',
            'license'  => $licensed ? LicenseController::snapshot($slug) : null,
            'updating' => isset(self::$updating[$slug]),
        ];
    }

    /** A page-less plugin's `Plugin Name` header, else its slug. */
    private static function headerName(string $slug): string
    {
        $file = self::$files[$slug] ?? '';
        if ($file === '' || !is_readable($file) || !function_exists('get_file_data')) {
            return $slug;
        }
        $name = trim((string) (get_file_data($file, ['Name' => 'Plugin Name'])['Name'] ?? ''));

        return $name !== '' ? $name : $slug;
    }

    /** Create the ZP Dock top-level once per request. */
    public static function ensureParent(): void
    {
        if (self::$parentDone || isset($GLOBALS['admin_page_hooks'][self::SLUG])) {
            self::$parentDone = true;
            return;
        }

        // Serve the landing's React admin-ui. The framework lives outside the
        // webroot (it is loaded via a path hop, then namespace-prefixed per
        // plugin on release), so its built bundle has no public URL — we inline
        // it straight from disk, the same trick brandIconDataUri() uses.
        add_action('admin_enqueue_scripts', [self::class, 'bootAssets']);

        // Brand the hub with the ZP Dock mark. Pass the SVG straight to WP as a
        // base64 `data:` URI — its native, most-compatible icon path (rendered as
        // `.wp-menu-image.svg`). We ship a mono-white mark so it reads on the dark
        // menu. Falls back to a dashicon if the packaged SVG can't be read (e.g. a
        // slimmed vendor build).
        $icon = self::brandIconDataUri();

        add_menu_page(
            'ZP Dock',
            'ZP Dock',
            'manage_options',
            self::SLUG,
            [self::class, 'landing'],
            $icon !== '' ? $icon : 'dashicons-screenoptions',
            71
        );

        // Rename the auto-created first child ("ZP Dock") to "Dashboard" so the
        // hub's own landing reads cleanly alongside the app submenus.
        add_submenu_page(
            self::SLUG,
            'ZP Dock',
            'Dashboard',
            'manage_options',
            self::SLUG,
            [self::class, 'landing']
        );

        self::$parentDone = true;
    }

    /**
     * ZP Dock landing — the suite "storefront". Mounts the React admin-ui built
     * from packages/zp-framework/admin-ui into #zp-dock-root; the bundle is
     * inlined by bootAssets() on this page. Falls back to a plain apps list when
     * the bundle hasn't been built.
     */
    public static function landing(): void
    {
        $built = is_readable(self::bundlePath('js'));

        // WP relocates admin notices to just after the first <h1> in .wrap — or,
        // when present, after a `.wp-header-end` marker (which takes priority).
        // The React app renders its own <h1>, so without this marker WP injects
        // notices *inside* the app header and mangles it. The marker parks them
        // cleanly above the mounted app instead.
        echo '<div class="wrap">'
            . '<h1 class="screen-reader-text">ZP Dock</h1>'
            . '<hr class="wp-header-end">'
            . '<div id="zp-dock-root">'
            . '<div class="zp-boot" role="status" aria-live="polite">'
            . '<span class="zp-boot-spinner" aria-hidden="true"></span>'
            . '<p>Loading ZP Dock…</p>'
            . '</div>'
            . '</div>'
            . '</div>';

        if (!$built) {
            Notice::render(
                'ZP Dock landing is not built. Run <code>npm install &amp;&amp; npm run build</code> in '
                . '<code>packages/zp-framework/admin-ui/</code>.',
                ['tone' => Notice::WARNING]
            );
        }
    }

    /**
     * On the ZP Dock landing page only, inline the built admin-ui bundle + a
     * bootstrap global holding the suite catalog. Bundle assets (logos) are
     * inlined into the JS at build time, so JS + CSS are fully self-contained.
     */
    public static function bootAssets(string $hook): void
    {
        if ($hook !== self::PAGE_HOOK) {
            return;
        }

        // The CSS handle is src-less and carries two inline blocks: the boot
        // spinner landing() paints before the bundle mounts, then the bundle's
        // own CSS. Registered ahead of the bundle check so the spinner is styled
        // even when only the "not built" notice follows it.
        wp_register_style(self::ASSET_HANDLE, false, [], null);
        wp_enqueue_style(self::ASSET_HANDLE);
        wp_add_inline_style(self::ASSET_HANDLE, self::BOOT_CSS);

        $js = @file_get_contents(self::bundlePath('js'));
        if ($js === false || $js === '') {
            return; // landing() already showed the "not built" notice
        }
        $css = @file_get_contents(self::bundlePath('css'));

        $boot = [
            'apps'     => Catalog::forBridge(),
            'proUrl'   => Catalog::SITE,
            // The Licences section (features/dock-licenses.md): first paint is
            // inlined, actions go to each plugin's own `<slug>/v1/license`.
            'rest'     => [
                'root'  => esc_url_raw(rest_url()),
                'nonce' => wp_create_nonce('wp_rest'),
            ],
            'licenses' => self::licenses(),
        ];

        // CSS and the bootstrap global go out through the enqueue pipeline on
        // src-less handles — the documented way to emit inline assets, so the
        // markup is core's and nothing is echoed by hand.
        if (is_string($css) && $css !== '') {
            wp_add_inline_style(self::ASSET_HANDLE, $css);
        }

        wp_register_script(self::ASSET_HANDLE . '-boot', false, [], null, false);
        wp_enqueue_script(self::ASSET_HANDLE . '-boot');
        wp_add_inline_script(
            self::ASSET_HANDLE . '-boot',
            'window.' . self::BOOT_VAR . '=' . wp_json_encode($boot) . ';'
        );

        // The bundle is a classic script (IIFE) that carries no React of its own:
        // it reads WordPress's `React`, `ReactDOM`, `ReactJSXRuntime` and
        // `wp.element` globals (react-externals, docs/build/react-externals.md).
        // So it goes out on a src-less handle like the two above, depending on the
        // core handles and on the boot global; core prints all of them first, in
        // order, then this one as `<script id="zpdock-dock-admin-ui-js-after">`.
        wp_register_script(
            self::ASSET_HANDLE,
            false,
            ['react', 'react-dom', 'react-jsx-runtime', 'wp-element', self::ASSET_HANDLE . '-boot'],
            null,
            true
        );
        wp_enqueue_script(self::ASSET_HANDLE);
        wp_add_inline_script(self::ASSET_HANDLE, $js);
    }

    /** Absolute path to a built Dock admin-ui asset ('js' or 'css'). */
    private static function bundlePath(string $ext): string
    {
        return __DIR__ . '/../../assets/admin-ui/admin-ui.' . $ext;
    }

    /**
     * The ZP Dock mark as a base64 `data:image/svg+xml` URI for use as the
     * top-level menu icon, or '' if the packaged SVG can't be read. Cached per
     * request.
     */
    private static function brandIconDataUri(): string
    {
        static $uri = null;
        if ($uri !== null) {
            return $uri;
        }

        $file = __DIR__ . '/../../assets/dock-icon.svg';
        $svg  = is_readable($file) ? (string) file_get_contents($file) : '';
        $uri  = $svg !== '' ? 'data:image/svg+xml;base64,' . base64_encode($svg) : '';

        return $uri;
    }
}
