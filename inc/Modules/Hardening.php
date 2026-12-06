<?php

namespace Zpdock\Security\Modules;

use Zpdock\Framework\Modules\AbstractModule;
use Zpdock\Security\Support\UploadsGuard;

/**
 * Hardening pack — a bundle of independent, reversible tweaks. Each tweak is
 * its own checkbox (implementation plan §3.1).
 *
 * All hooks are wired once in register(); every callback re-reads its tweak
 * setting at call time. That makes a settings save effective immediately (same
 * request) and keeps on/off testable in one process — WP hooks cannot be
 * un-registered, but a callback that checks its switch can.
 *
 * The one filesystem side-effect (the uploads guard) is synced on
 * enable/disable and after every settings save. There is no readme.html tweak:
 * a plugin must not delete core files, even opted in (wordpress.org review,
 * `security-review-round1`); a `delete_readme` value stored by an older version
 * is ignored.
 */
final class Hardening extends AbstractModule
{
    public static function id(): string
    {
        return 'hardening';
    }

    public static function defaultEnabled(): bool
    {
        return true;
    }

    public function settingsSchema(): array
    {
        return [
            'disable_file_editor'   => ['type' => 'bool', 'default' => true],
            'disable_xmlrpc'        => ['type' => 'bool', 'default' => true],
            'hide_wp_version'       => ['type' => 'bool', 'default' => true],
            'stop_user_enumeration' => ['type' => 'bool', 'default' => true],
            'block_php_uploads'     => ['type' => 'bool', 'default' => true],
            'disable_app_passwords' => ['type' => 'bool', 'default' => false],
        ];
    }

    public function register(): void
    {
        // --- disable_file_editor: same mechanism core uses for the
        // DISALLOW_FILE_EDIT constant, but reversible at runtime.
        add_filter('map_meta_cap', [$this, 'blockFileEditCaps'], 10, 2);

        // --- disable_xmlrpc: authenticated methods off, method table emptied,
        // pingback advertisement removed, and a hard 403 for xmlrpc.php itself.
        add_filter('xmlrpc_enabled', [$this, 'filterXmlrpcEnabled']);
        add_filter('xmlrpc_methods', [$this, 'filterXmlrpcMethods']);
        add_filter('wp_headers', [$this, 'stripPingbackHeader']);
        // No init hook here: the registry boots modules ON init, and WP_Hook
        // never runs a callback appended to the priority bucket it is already
        // iterating — so that hook silently misses every real request. The
        // request is identifiable (XMLRPC_REQUEST) by boot time; check now.
        $this->hardBlockXmlrpc();

        // --- hide_wp_version: generator tag (head + feeds) and core-version
        // ?ver= cache-busters on enqueued assets.
        add_filter('the_generator', [$this, 'filterGenerator']);
        add_filter('style_loader_src', [$this, 'stripCoreVersionArg']);
        add_filter('script_loader_src', [$this, 'stripCoreVersionArg']);

        // --- stop_user_enumeration: ?author=N probes 404 for guests (and the
        // canonical redirect that would leak the slug is cancelled), the REST
        // users collection needs auth, and oEmbed stops naming the author.
        add_filter('redirect_canonical', [$this, 'cancelAuthorCanonical'], 10, 2);
        add_action('template_redirect', [$this, 'blockAuthorProbe'], 1);
        add_filter('rest_endpoints', [$this, 'filterRestEndpoints']);
        add_filter('oembed_response_data', [$this, 'scrubOembedAuthor']);

        // --- disable_app_passwords
        add_filter('wp_is_application_passwords_available', [$this, 'filterAppPasswords']);

        // Artifact sync when settings are saved (the framework Store writes one
        // option per plugin; the option name is zpdock_<slug>_settings).
        add_action('update_option_zpdock_' . \Zpdock\Security\SLUG . '_settings', [$this, 'onSettingsSaved'], 10, 2);
    }

    /** Turning the module on applies the uploads guard when its tweak is checked. */
    public function onEnable(): void
    {
        UploadsGuard::sync($this->tweak('block_php_uploads'));
    }

    /** Full cleanup of our artifacts. */
    public function onDisable(): void
    {
        UploadsGuard::remove();
    }

    /** @return bool the tweak's current value (schema default when unsaved). */
    private function tweak(string $key): bool
    {
        $defaults = $this->settingsSchema();

        return (bool) $this->setting($key, $defaults[$key]['default'] ?? false);
    }

    // --- callbacks ----------------------------------------------------------

    /**
     * @param array<int,string> $caps
     * @return array<int,string>
     */
    public function blockFileEditCaps(array $caps, string $cap): array
    {
        if (!in_array($cap, ['edit_files', 'edit_plugins', 'edit_themes'], true)) {
            return $caps;
        }

        return $this->tweak('disable_file_editor') ? ['do_not_allow'] : $caps;
    }

    public function filterXmlrpcEnabled(bool $enabled): bool
    {
        return $this->tweak('disable_xmlrpc') ? false : $enabled;
    }

    /**
     * @param array<string,mixed> $methods
     * @return array<string,mixed>
     */
    public function filterXmlrpcMethods(array $methods): array
    {
        return $this->tweak('disable_xmlrpc') ? [] : $methods;
    }

    /**
     * @param array<string,string> $headers
     * @return array<string,string>
     */
    public function stripPingbackHeader(array $headers): array
    {
        if ($this->tweak('disable_xmlrpc')) {
            unset($headers['X-Pingback']);
        }

        return $headers;
    }

    /** Requests to xmlrpc.php get a plain 403 before the XML-RPC server spins up. */
    public function hardBlockXmlrpc(): void
    {
        if (!defined('XMLRPC_REQUEST') || !XMLRPC_REQUEST || !$this->tweak('disable_xmlrpc')) {
            return;
        }
        status_header(403);
        nocache_headers();
        exit('XML-RPC services are disabled on this site.');
    }

    public function filterGenerator(string $generator): string
    {
        return $this->tweak('hide_wp_version') ? '' : $generator;
    }

    /**
     * Remove ?ver= from asset URLs only when it equals the core version — plugin
     * and theme versions stay (they are cache busters, not fingerprints).
     */
    public function stripCoreVersionArg(string $src): string
    {
        if (!$this->tweak('hide_wp_version') || strpos($src, 'ver=') === false) {
            return $src;
        }
        $query = (string) wp_parse_url($src, PHP_URL_QUERY);
        parse_str($query, $args);
        if (($args['ver'] ?? null) === get_bloginfo('version')) {
            $src = remove_query_arg('ver', $src);
        }

        return $src;
    }

    /** True when the current request is a guest ?author=N enumeration probe. */
    public function isAuthorProbe(): bool
    {
        return $this->tweak('stop_user_enumeration')
            && !is_admin()
            && !is_user_logged_in()
            && isset($_GET['author']);
    }

    /**
     * Stop redirect_canonical turning ?author=1 into /author/<slug>/ — the
     * redirect itself is the leak.
     *
     * @param string|false $redirect
     * @return string|false
     */
    public function cancelAuthorCanonical($redirect, string $requested = '')
    {
        return $this->isAuthorProbe() ? false : $redirect;
    }

    /** Priority 1 on template_redirect: beats redirect_canonical (priority 10). */
    public function blockAuthorProbe(): void
    {
        if (!$this->isAuthorProbe()) {
            return;
        }
        global $wp_query;
        $wp_query->set_404();
        status_header(404);
        nocache_headers();
    }

    /**
     * Hide the REST users collection from unauthenticated visitors.
     *
     * @param array<string,mixed> $endpoints
     * @return array<string,mixed>
     */
    public function filterRestEndpoints(array $endpoints): array
    {
        if (!$this->tweak('stop_user_enumeration') || is_user_logged_in()) {
            return $endpoints;
        }
        unset($endpoints['/wp/v2/users'], $endpoints['/wp/v2/users/(?P<id>[\d]+)']);

        return $endpoints;
    }

    /**
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public function scrubOembedAuthor($data)
    {
        if ($this->tweak('stop_user_enumeration') && is_array($data)) {
            unset($data['author_name'], $data['author_url']);
        }

        return $data;
    }

    public function filterAppPasswords(bool $available): bool
    {
        return $this->tweak('disable_app_passwords') ? false : $available;
    }

    /**
     * After any settings save for this plugin, re-sync the filesystem artifacts
     * to the new values (idempotent — cheap enough to run on every save).
     *
     * @param mixed $old
     * @param mixed $new
     */
    public function onSettingsSaved($old, $new): void
    {
        UploadsGuard::sync($this->tweak('block_php_uploads'));
    }
}
