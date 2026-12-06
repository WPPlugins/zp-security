<?php

namespace Zpdock\Security\Admin;

use Zpdock\Framework\Admin\Dock;
use Zpdock\Framework\Admin\Notice;
use Zpdock\Framework\Suite\Catalog;

/**
 * Plugin-owned admin page. Registers "ZP Security" as a submenu under the shared
 * "ZP Dock" hub and mounts the React admin-ui built from `admin-ui/` into
 * `assets/admin-ui/` as a classic script behind WordPress's own React handles
 * (react-externals: the bundle ships no React of its own). Mirrors ZP Backup's Page
 * (see zp-backup/inc/Admin/Page.php).
 */
final class Page
{
    private const HANDLE = 'zpdock-security-admin-ui';

    /**
     * The boot spinner's CSS (`boot-style`, wporg-suite-readiness). Attached to the
     * bundle's style handle, which is enqueued on this page only and prints in the
     * head, so the spinner is styled before the footer script runs. No style tag
     * is printed from PHP (zp-speed Admin\Page, same shape).
     */
    private const BOOT_CSS = '#zp-security-root .zp-boot{display:flex;flex-direction:column;align-items:center;'
        . 'justify-content:center;min-height:60vh;gap:14px;color:#50575e}'
        . '#zp-security-root .zp-boot-spinner{width:36px;height:36px;border:3px solid #dcdcde;'
        . 'border-top-color:#0A65F7;border-radius:50%;animation:zp-boot-spin .8s linear infinite}'
        . '#zp-security-root .zp-boot p{margin:0;font-size:13px}'
        . '@keyframes zp-boot-spin{to{transform:rotate(360deg)}}';

    public static function register(): void
    {
        Dock::register([
            'page_title' => 'ZP Security',
            'menu_title' => 'ZP Security',
            'slug'       => 'zp-security',
            'callback'   => [self::class, 'render'],
        ]);

        add_action('admin_enqueue_scripts', [self::class, 'enqueue']);
    }

    public static function render(): void
    {
        echo '<div class="wrap">'
            . '<div id="zp-security-root">'
            . '<div class="zp-boot" role="status" aria-live="polite">'
            . '<span class="zp-boot-spinner" aria-hidden="true"></span>'
            . '<p>Loading ZP Security…</p>'
            . '</div>'
            . '</div>'
            . '</div>';
    }

    public static function enqueue(string $hook): void
    {
        if (strpos($hook, 'zp-security') === false) {
            return;
        }

        $plugin = $GLOBALS['zpdock_security'] ?? null;
        if (!$plugin) {
            return;
        }

        $url     = $plugin->url();
        $dir     = $plugin->dir();
        $jsPath  = $dir . 'assets/admin-ui/admin-ui.js';
        $cssPath = $dir . 'assets/admin-ui/admin-ui.css';

        if (!file_exists($jsPath)) {
            Notice::render(
                'ZP Security admin UI is not built. '
                . 'Run <code>npm run build</code> in <code>admin-ui/</code>.',
                ['tone' => Notice::ERROR]
            );
            return;
        }

        wp_enqueue_script(
            self::HANDLE,
            $url . 'assets/admin-ui/admin-ui.js',
            // WordPress's React (6.6+ for react-jsx-runtime); the IIFE reads the
            // React / ReactDOM / ReactJSXRuntime / wp.element globals.
            ['react', 'react-dom', 'react-jsx-runtime', 'wp-element'],
            (string) filemtime($jsPath),
            true
        );

        // The bundle's stylesheet when the build emitted one, otherwise a
        // file-less handle, so the boot CSS always has somewhere to attach.
        wp_enqueue_style(
            self::HANDLE,
            file_exists($cssPath) ? $url . 'assets/admin-ui/admin-ui.css' : false,
            [],
            file_exists($cssPath) ? (string) filemtime($cssPath) : false
        );
        wp_add_inline_style(self::HANDLE, self::BOOT_CSS);

        // REST bridge read by admin-ui/src/api/http.ts (window.zpdockSecurity).
        wp_localize_script(self::HANDLE, 'zpdockSecurity', [
            'root'    => esc_url_raw(rest_url('zp-security/v1')),
            'nonce'   => wp_create_nonce('wp_rest'),
            'version' => defined('Zpdock\\Security\\VERSION') ? \Zpdock\Security\VERSION : '',
            // Sibling apps for the "More from ZP Dock" cross-sell.
            'suite'   => Catalog::forBridge('zp-security'),
        ]);
    }
}
