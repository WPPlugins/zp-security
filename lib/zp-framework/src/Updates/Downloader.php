<?php

namespace Zpdock\Framework\Updates;

use Zpdock\Framework\License\DockClient;
use Zpdock\Framework\License\ServiceClient;

/**
 * Fetches this plugin's Pro zip when core's upgrader asks for our `package`, and hands
 * core the file only if its SHA-256 is the one the feed named for that version
 * (`upgrader_pre_download`; contract §4, §8).
 *
 * The request is made here, once, through `ServiceClient::download()` — bearer on this
 * request only, `redirection => 0`, no `download_url()` (spec, locked decision
 * 2026-10-22). Every failure is a `WP_Error`: core's upgrader shows it as the install
 * failing and the site stays on the version it had. That is the one place in the update
 * path where an error is meant to be seen — the admin asked for an install.
 */
final class Downloader
{
    private string $slug;
    private Cache $cache;
    private ?ServiceClient $client;

    public function __construct(string $slug, ?Cache $cache = null, ?ServiceClient $client = null)
    {
        $this->slug   = $slug;
        $this->cache  = $cache ?? new Cache($slug);
        $this->client = $client;
    }

    public function register(): void
    {
        add_filter('upgrader_pre_download', [$this, 'download'], 10, 2);
    }

    /**
     * @param false|string|\WP_Error $reply
     * @param string                 $package
     * @return false|string|\WP_Error
     */
    public function download($reply, $package)
    {
        if ($reply !== false || !is_string($package)) {
            return $reply;
        }

        $version = $this->versionOf($package);
        if ($version === null) {
            return $reply; // not ours: another plugin's, or wordpress.org's
        }

        // Fail closed: no digest for the version core is installing means nothing to
        // verify against, and an unverified zip is not installed. No request leaves.
        $record  = $this->cache->get();
        $offered = $record['offered'] ?? null;
        if (!is_array($offered) || $offered['version'] !== $version) {
            return new \WP_Error(
                'zpdock_updates_no_digest',
                'This update could not be verified. Check for updates again, then retry.'
            );
        }

        if (!function_exists('wp_tempnam')) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }
        $tmp = wp_tempnam($package);
        if (!$tmp) {
            return new \WP_Error('zpdock_updates_download', 'Could not create a temporary file for the update.');
        }

        $res = $this->client()->download($package, $tmp);
        if (!$res['ok']) {
            wp_delete_file($tmp);
            if ($res['status'] === 404) {
                // The version is gone from the manifest: the cached check is stale.
                $this->cache->drop();
            }

            return new \WP_Error(
                'zpdock_updates_download',
                sprintf('The update could not be downloaded from ZP Dock (%s).', $res['status'] > 0 ? 'HTTP ' . $res['status'] : $res['error'])
            );
        }

        $actual = (string) hash_file('sha256', $tmp);
        if (!hash_equals($offered['sha256'], $actual)) {
            wp_delete_file($tmp);

            return new \WP_Error(
                'zpdock_updates_checksum',
                'The downloaded update did not match its published checksum and was not installed.'
            );
        }

        return $tmp;
    }

    /**
     * `<dock base>/v1/updates/download/<this slug>/<x.y.z>` → `x.y.z`; anything else → null.
     * Host and path both have to match: the bearer goes to the dock and nowhere else.
     */
    private function versionOf(string $package): ?string
    {
        $prefix = DockClient::baseUrl() . Checker::DOWNLOAD_PREFIX . $this->slug . '/';
        if (strpos($package, $prefix) !== 0) {
            return null;
        }
        $version = substr($package, strlen($prefix));

        return preg_match('/^\d+\.\d+\.\d+$/', $version) ? $version : null;
    }

    private function client(): ServiceClient
    {
        return $this->client ??= new ServiceClient($this->slug);
    }
}
