<?php

namespace Zpdock\Framework\Updates;

use Zpdock\Framework\License\Entitlement;

/**
 * The "View details" document (`plugins_api`, `plugin_information`) for one plugin's
 * slug — always answered, never a second request (spec "Hooks it registers").
 *
 * With a newer release in the cache and the plugin still entitled: that release's
 * document. Otherwise (nothing newer, or no longer entitled): the
 * plugin's own headers, no `download_link`. Never left to core's wordpress.org fallback,
 * because once Lite is listed there under the same slug it would show a Pro site the Lite
 * listing — Lite's version, Lite's download link (locked decision, 2026-10-22).
 */
final class Info
{
    private string $slug;
    private string $file;
    private Cache $cache;

    public function __construct(string $slug, string $file, ?Cache $cache = null)
    {
        $this->slug  = $slug;
        $this->file  = $file;
        $this->cache = $cache ?? new Cache($slug);
    }

    public function register(): void
    {
        add_filter('plugins_api', [$this, 'answer'], 20, 3);
    }

    /**
     * @param false|object|array $result
     * @param string             $action
     * @param object|array       $args
     * @return false|object|array
     */
    public function answer($result, $action, $args)
    {
        $slug = is_object($args) ? ($args->slug ?? '') : (is_array($args) ? ($args['slug'] ?? '') : '');
        if ($action !== 'plugin_information' || $slug !== $this->slug) {
            return $result;
        }

        $headers = $this->headers();
        $doc     = $this->fromHeaders($headers);

        $record = $this->cache->get();
        $newer  = $record['result'] ?? null;
        // `download_link` only while entitled: a cached offer outlives the license that
        // fetched it (grace exhausted, token unreadable) and must not keep advertising it.
        if (is_array($newer)
            && Entitlement::for($this->slug)->pro()
            && $record['installed'] === $headers['Version']
            && version_compare((string) $newer['version'], $headers['Version'], '>')
        ) {
            $doc['version']       = (string) $newer['version'];
            $doc['requires']      = (string) ($newer['requires'] ?? '');
            $doc['tested']        = (string) ($newer['tested'] ?? '');
            $doc['requires_php']  = (string) ($newer['requires_php'] ?? '');
            $doc['download_link'] = Checker::packageUrl($newer);
            if (!empty($newer['published_at'])) {
                $doc['last_updated'] = (string) $newer['published_at'];
            }
            if (!empty($newer['name'])) {
                $doc['name'] = (string) $newer['name'];
            }
            if (!empty($newer['changelog_url'])) {
                $doc['sections']['changelog'] = sprintf(
                    '<p><a href="%s" target="_blank" rel="noopener noreferrer">%s</a></p>',
                    esc_url((string) $newer['changelog_url']),
                    esc_html(sprintf('What changed in %s', (string) $newer['version']))
                );
            }
        }

        return (object) $doc;
    }

    /**
     * @param array<string,string> $h
     * @return array<string,mixed>
     */
    private function fromHeaders(array $h): array
    {
        return [
            'name'         => $h['Name'] !== '' ? $h['Name'] : $this->slug,
            'slug'         => $this->slug,
            'version'      => $h['Version'],
            'author'       => $h['Author'],
            'homepage'     => $h['PluginURI'],
            'requires'     => $h['RequiresWP'],
            'tested'       => '',
            'requires_php' => $h['RequiresPHP'],
            'sections'     => ['description' => $h['Description'] !== '' ? wpautop(esc_html($h['Description'])) : ''],
        ];
    }

    /** @return array<string,string> */
    private function headers(): array
    {
        if (!function_exists('get_plugin_data')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $data = get_plugin_data($this->file, false, false);

        $out = [];
        foreach (['Name', 'Version', 'Author', 'PluginURI', 'Description', 'RequiresWP', 'RequiresPHP'] as $k) {
            $out[$k] = (string) ($data[$k] ?? '');
        }

        return $out;
    }
}
