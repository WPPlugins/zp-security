<?php

namespace Zpdock\Framework\Updates;

use Zpdock\Framework\License\DockClient;
use Zpdock\Framework\License\Entitlement;
use Zpdock\Framework\License\ServiceClient;

/**
 * Answers core's `update_plugins_api.zpdock.com` for one plugin from
 * `GET /v1/updates/check` (updates contract §3; spec "Hooks it registers").
 *
 * Core fires the filter for every installed plugin whose `Update URI` names this host,
 * and every licensed plugin's `Checker` is on it — so each one passes through anything
 * that is not its own basename and answers only for itself. Its own answer is the newer
 * release when the plugin is entitled (`Entitlement::pro()`) and the feed named one, a
 * `no_update` row (installed version, empty package) when the feed said 204, and `false`
 * (nothing offered) otherwise. Nothing in here is ever an admin-visible error: every failure
 * row is a cached "nothing offered" with `lastError` for diagnostics.
 */
final class Checker
{
    /**
     * The host core derives the filter name from. Must equal `PRO_UPDATE_URI`'s host in
     * `tools/build-plugin.mjs` — stamped into every Pro zip, so it cannot change in one
     * release (contract §9). The *request* goes to `DockClient::baseUrl()`, which is not
     * this host in the devenv.
     */
    public const HOST = 'api.zpdock.com';

    public const DOWNLOAD_PREFIX = '/v1/updates/download/';

    private string $slug;
    private string $basename;
    private Cache $cache;
    private ?ServiceClient $client;

    public function __construct(string $slug, string $basename, ?Cache $cache = null, ?ServiceClient $client = null)
    {
        $this->slug     = $slug;
        $this->basename = $basename;
        $this->cache    = $cache ?? new Cache($slug);
        $this->client   = $client;
    }

    public function register(): void
    {
        add_filter('update_plugins_' . self::HOST, [$this, 'check'], 10, 3);
    }

    public function slug(): string
    {
        return $this->slug;
    }

    /**
     * @param array<string,mixed>|false $update      what an earlier callback answered
     * @param array<string,string>      $plugin_data the installed main file's headers
     * @param string                    $plugin_file the plugin's basename
     * @return array<string,mixed>|false
     */
    public function check($update, $plugin_data, $plugin_file)
    {
        if ($plugin_file !== $this->basename) {
            return $update;
        }

        // The gate (spec "The gate"): not entitled → no request leaves, nothing offered.
        if (!Entitlement::for($this->slug)->pro()) {
            return false;
        }

        // `version` is the header core read, never `$config['license']['version']`
        // (zp-backup boots `'license' => true` with no version at all).
        $installed = is_array($plugin_data) ? (string) ($plugin_data['Version'] ?? '') : '';
        if ($installed === '') {
            return false;
        }

        $record = $this->cache->get();
        if ($record !== null && $record['installed'] !== $installed) {
            // Core installed something since: the old offer and its digest are history.
            $this->cache->drop();
            $record = null;
        }

        if (!$this->cache->fresh($record, $installed) && self::mayCall()) {
            $this->ask($installed);
            $record = $this->cache->get();
        }

        $result = $record['result'] ?? null;
        if (is_array($result)) {
            return $this->toCore($result, (array) $plugin_data);
        }

        // A 204 (installed is current) is an answer, not a failure: core files the row
        // under `no_update`, which is what makes it `update-supported` — the auto-update
        // toggle and "View details" stay on the row. Failure rows (holds, 400/401/403)
        // have `lastError` set and keep answering `false`.
        if ($record !== null && $record['lastError'] === null && $record['installed'] === $installed) {
            return $this->current($installed, (array) $plugin_data);
        }

        return false;
    }

    /** Make the call and record its outcome; every branch ends in the cache. */
    private function ask(string $installed): void
    {
        $query = http_build_query([
            'plugin'  => $this->slug,
            'version' => $installed,
            'wp'      => (string) get_bloginfo('version'),
            'php'     => PHP_VERSION,
        ], '', '&', PHP_QUERY_RFC3986);

        $res = $this->client()->get('/v1/updates/check?' . $query);

        if (!$res['ok']) {
            // Transport (unreachable, 429, 5xx, non-JSON) and answers (400/401/403) alike
            // are "nothing offered, ask again in an hour". License state is not touched:
            // that is `verify`'s decision (contract §5).
            $this->cache->putFailure($installed, $res['error'] !== '' ? $res['error'] : 'http_' . $res['status']);

            return;
        }

        if ($res['status'] === 204) {
            $this->cache->putNothing($installed);

            return;
        }

        $doc = self::validDocument($res['data'], $this->slug);
        if ($doc === null) {
            // A 200 that is not the contract's document is a proxy or a bug — not an offer.
            $this->cache->putFailure($installed, 'unreadable');

            return;
        }

        $this->cache->putOffer($installed, $doc);
    }

    /**
     * Accept a 200 body only if it is exactly what the contract (§3) promises, with the
     * one field that steers the bearer — `package` — pinned to this slug and version.
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>|null
     */
    public static function validDocument(array $data, string $slug): ?array
    {
        $version = $data['version'] ?? null;
        $sha     = $data['sha256'] ?? null;
        if (($data['slug'] ?? null) !== $slug
            || !is_string($version) || !preg_match('/^\d+\.\d+\.\d+$/', $version)
            || !is_string($sha) || !preg_match('/^[a-f0-9]{64}$/', $sha)
            || ($data['package'] ?? null) !== self::DOWNLOAD_PREFIX . $slug . '/' . $version
        ) {
            return null;
        }

        $str = static fn($v): ?string => is_string($v) && $v !== '' ? $v : null;

        return [
            'slug'          => $slug,
            'name'          => $str($data['name'] ?? null),
            'version'       => $version,
            'package'       => (string) $data['package'],
            'sha256'        => $sha,
            'size'          => isset($data['size']) ? (int) $data['size'] : null,
            'requires'      => $str($data['requires'] ?? null),
            'tested'        => $str($data['tested'] ?? null),
            'requires_php'  => $str($data['requires_php'] ?? null),
            'changelog_url' => $str($data['changelog_url'] ?? null),
            'published_at'  => $str($data['published_at'] ?? null),
        ];
    }

    /** `package` as core will request it: the path resolved against the dock we asked. */
    public static function packageUrl(array $result): string
    {
        return DockClient::baseUrl() . (string) $result['package'];
    }

    /**
     * The shape core's `wp_update_plugins()` reads. Core sets `id`, `plugin` and
     * `new_version` itself and decides "newer" with `version_compare`.
     *
     * @param array<string,mixed>  $result
     * @param array<string,string> $plugin_data
     * @return array<string,mixed>
     */
    private function toCore(array $result, array $plugin_data): array
    {
        return [
            'slug'         => $this->slug,
            'version'      => (string) $result['version'],
            'url'          => (string) ($plugin_data['PluginURI'] ?? ''),
            'package'      => self::packageUrl($result),
            'requires'     => (string) ($result['requires'] ?? ''),
            'tested'       => (string) ($result['tested'] ?? ''),
            'requires_php' => (string) ($result['requires_php'] ?? ''),
        ];
    }

    /**
     * The `no_update` row for a 204: the installed version itself, no package. Core
     * compares `version` with the header, finds nothing newer and keeps the row.
     *
     * @param array<string,string> $plugin_data
     * @return array<string,mixed>
     */
    private function current(string $installed, array $plugin_data): array
    {
        return [
            'slug'         => $this->slug,
            'version'      => $installed,
            'url'          => (string) ($plugin_data['PluginURI'] ?? ''),
            'package'      => '',
            'requires'     => (string) ($plugin_data['RequiresWP'] ?? ''),
            'tested'       => '',
            'requires_php' => (string) ($plugin_data['RequiresPHP'] ?? ''),
        ];
    }

    /**
     * Never from a visitor's request: core runs its check from wp-admin, cron and WP-CLI.
     * Anywhere else the cached answer (or nothing) is what is returned.
     */
    private static function mayCall(): bool
    {
        return is_admin()
            || (function_exists('wp_doing_cron') && wp_doing_cron())
            || (defined('WP_CLI') && WP_CLI);
    }

    private function client(): ServiceClient
    {
        return $this->client ??= new ServiceClient($this->slug);
    }
}
