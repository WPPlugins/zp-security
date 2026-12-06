<?php

namespace Zpdock\Security\Support;

use Zpdock\Framework\Modules\Registry;
use Zpdock\Framework\Settings\Store;

/**
 * The one hardening tweak that needs filesystem artifacts: block PHP execution
 * inside wp-content/uploads via a `.htaccess` rule (Apache/LiteSpeed) and a
 * `web.config` (IIS). nginx cannot be covered from PHP — the UI shows the rule
 * to copy into the server config instead (implementation plan §3.1).
 *
 * Reversibility contract (plan §1.2): we only ever manage our own marker block
 * inside `.htaccess` (user content is preserved), and we only delete a
 * `web.config` we created ourselves.
 */
final class UploadsGuard
{
    /** The marker name insert_with_markers() writes as `# BEGIN ZP Security` … `# END ZP Security`. */
    private const MARKER = 'ZP Security';
    private const BEGIN  = '# BEGIN ' . self::MARKER;
    private const END    = '# END ' . self::MARKER;

    /** Marker inside the web.config XML that identifies it as ours. */
    private const IIS_MARK = 'ZP Security';

    /** Plugin VERSION the artifacts were last synced for (the admin_init one-shot). */
    public const VERSION_OPTION = 'zpdock_zp-security_artifacts_version';

    public static function sync(bool $on): void
    {
        $on ? self::install() : self::remove();
    }

    /**
     * Sync from *stored* state, never a module instance: on the activation hook
     * the registry has not booted for the plugin that was just included, and
     * Hardening::onEnable() never runs for a default-on module that was never
     * toggled (pilot-fixes 1). Creates uploads/ first — on a fresh site it may
     * not exist yet and install() would write nothing. Stamps VERSION_OPTION
     * only once the files match the stored state.
     */
    public static function syncStored(Registry $registry, Store $store): void
    {
        $up = wp_upload_dir(); // creates the basedir as a side effect
        if (!empty($up['basedir'])) {
            wp_mkdir_p((string) $up['basedir']);
        }
        $on = $registry->isEnabled('hardening')
            && (bool) $store->get('hardening', 'block_php_uploads', true);
        self::sync($on);
        // Stamp only a sync that took: a failed write (read-only uploads/, no
        // basedir) leaves the stamp absent so the admin_init one-shot retries.
        if (!$on || self::isInstalled()) {
            update_option(self::VERSION_OPTION, \Zpdock\Security\VERSION, false);
        }
    }

    /**
     * admin_init one-shot: a file-copy upgrade (`wp plugin install --force`)
     * fires no activation hook, so sync once per plugin VERSION.
     */
    public static function syncOncePerVersion(Registry $registry, Store $store): void
    {
        if (get_option(self::VERSION_OPTION) === \Zpdock\Security\VERSION) {
            return;
        }
        self::syncStored($registry, $store);
    }

    public static function install(): void
    {
        $dir = self::uploadsDir();
        if ($dir === null) {
            return;
        }

        // .htaccess — our marker block through core's own writer, which replaces
        // the block in place and keeps everything else in the file (zp-image
        // Delivery\Rules::install(), same shape; `security-wporg`). The marker name
        // is unchanged, so a block an older build wrote is the one replaced.
        require_once ABSPATH . 'wp-admin/includes/misc.php';
        insert_with_markers($dir . '/.htaccess', self::MARKER, self::lines());

        // web.config — only if the site doesn't already have one (never clobber).
        $iis = $dir . '/web.config';
        if (!file_exists($iis)) {
            @file_put_contents($iis, self::iisConfig());
        }
    }

    public static function remove(): void
    {
        $dir = self::uploadsDir();
        if ($dir === null) {
            return;
        }

        $file = $dir . '/.htaccess';
        if (is_file($file)) {
            $clean = self::withoutBlock((string) file_get_contents($file));
            if (trim($clean) === '') {
                wp_delete_file($file);
            } else {
                @file_put_contents($file, $clean);
            }
        }

        $iis = $dir . '/web.config';
        if (is_file($iis) && strpos((string) file_get_contents($iis), self::IIS_MARK) !== false) {
            wp_delete_file($iis);
        }
    }

    /** Whether our .htaccess block is currently in place (UI status / tests). */
    public static function isInstalled(): bool
    {
        $dir = self::uploadsDir();
        if ($dir === null) {
            return false;
        }
        $file = $dir . '/.htaccess';

        return is_file($file)
            && strpos((string) file_get_contents($file), self::BEGIN) !== false;
    }

    /**
     * The nginx location rule the UI offers for copy-paste (can't be automated).
     * The location matches the request path, so it is taken from the uploads
     * URL — a subdirectory install gives `/blog/wp-content/uploads` — never from
     * a filesystem path (`security-review-round1`). An empty path falls back to
     * the default `/wp-content/uploads`.
     *
     * @param string|null $baseurl the uploads base URL (tests inject); default wp_get_upload_dir()
     */
    public static function nginxRule(?string $baseurl = null): string
    {
        if ($baseurl === null) {
            $up      = wp_get_upload_dir();
            $baseurl = isset($up['baseurl']) ? (string) $up['baseurl'] : '';
        }
        $path = trim((string) wp_parse_url($baseurl, PHP_URL_PATH), '/');
        if ($path === '') {
            $path = 'wp-content/uploads';
        }

        return "location ~* ^/{$path}/.*\.php$ { deny all; }";
    }

    private static function uploadsDir(): ?string
    {
        $up = wp_get_upload_dir();
        $dir = isset($up['basedir']) ? (string) $up['basedir'] : '';

        return ($dir !== '' && is_dir($dir)) ? $dir : null;
    }

    /** Strip our BEGIN..END block (and its trailing newline) from file content. */
    private static function withoutBlock(string $content): string
    {
        $pattern = '/' . preg_quote(self::BEGIN, '/') . '.*?' . preg_quote(self::END, '/') . '\R?/s';

        return (string) preg_replace($pattern, '', $content);
    }

    /** @return list<string> the block's body, between the markers */
    private static function lines(): array
    {
        return [
            '# Block PHP execution in uploads. Managed by the ZP Security plugin —',
            '# this block is removed when the tweak is turned off.',
            '<IfModule mod_authz_core.c>',
            "\t" . '<FilesMatch "\.(?:php|phar|phtml)$">',
            "\t\t" . 'Require all denied',
            "\t" . '</FilesMatch>',
            '</IfModule>',
            '<IfModule !mod_authz_core.c>',
            "\t" . '<FilesMatch "\.(?:php|phar|phtml)$">',
            "\t\t" . 'Order allow,deny',
            "\t\t" . 'Deny from all',
            "\t" . '</FilesMatch>',
            '</IfModule>',
        ];
    }

    private static function iisConfig(): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<!-- ' . self::IIS_MARK . ': block PHP execution in uploads. Removed when the tweak is turned off. -->' . "\n"
            . "<configuration>\n"
            . "\t<system.webServer>\n"
            . "\t\t" . '<handlers accessPolicy="Read" />' . "\n"
            . "\t</system.webServer>\n"
            . "</configuration>\n";
    }
}
