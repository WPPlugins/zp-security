<?php

namespace Zpdock\Framework\Suite;

use Zpdock\Framework\Admin\Dock;

/**
 * The suite "app catalog" — the single source of truth for which first-party
 * ZP Suite apps exist, what they do, and how to reach them. Both the ZP Dock
 * landing (the suite storefront) and the per-plugin "More from ZP Dock"
 * cross-sell read from here, so the two never drift.
 *
 * The static list is presentation-only (slug/name/tagline/accent). Runtime
 * status is derived per request: an app is "active" when its plugin has
 * registered a submenu under ZP Dock ({@see Dock::registered()}), whatever its
 * `soon` flag; otherwise it is "soon" (flagged, not shipped yet) or "available"
 * (link out to the marketing site).
 */
final class Catalog
{
    /**
     * Where a not-yet-installed app sends the visitor to learn more / buy —
     * also the Pro/bundle CTA target the ZP Dock landing boots with.
     */
    public const SITE = 'https://zpdock.com/';

    /**
     * First-party apps, in the order they should appear in the storefront.
     * `accent` is a brand hue used for the app's CTA + keyline; `soon` marks an
     * app that has a brand + a plan but no shippable plugin yet (it only shows
     * when the plugin is not registered here). `page` is the
     * app's product path under {@see self::SITE} — omitted for apps the landing
     * has no route for yet, which then link to the site root.
     *
     * @return list<array{slug:string,name:string,tagline:string,accent:string,soon?:bool,page?:string}>
     */
    private static function apps(): array
    {
        return [
            [
                'slug'    => 'zp-speed',
                'name'    => 'ZP Speed',
                'tagline' => 'Page caching, lazy-load and script delay so every page loads faster.',
                'accent'  => '#0a65f7',
                'page'    => 'speed',
            ],
            [
                'slug'    => 'zp-security',
                'name'    => 'ZP Security',
                'tagline' => 'Hardening, brute-force login protection and an activity log.',
                'accent'  => '#6741d9',
                'page'    => 'security',
            ],
            [
                'slug'    => 'zp-backup',
                'name'    => 'ZP Backup',
                'tagline' => 'Automatic backups with one-click restore and off-site copies.',
                'accent'  => '#1a7f37',
                'page'    => 'backup',
            ],
            [
                'slug'    => 'zp-commerce',
                'name'    => 'ZP Commerce',
                'tagline' => 'Catalog sync and lean variation serving for large WooCommerce catalogs, with designs and templates for print-on-demand.',
                'accent'  => '#0e7490',
                'page'    => 'commerce',
            ],
            [
                'slug'    => 'zp-image',
                'name'    => 'ZP Image',
                'tagline' => 'Compress and convert images to WebP/AVIF automatically.',
                'accent'  => '#c2410c',
                'soon'    => true,
            ],
            [
                'slug'    => 'zp-inbox',
                'name'    => 'ZP Inbox',
                'tagline' => 'One inbox for chat channels, on-site messaging and helpdesk tickets.',
                'accent'  => '#be185d',
                'soon'    => true,
            ],
            [
                'slug'    => 'zp-storefront',
                'name'    => 'ZP Storefront',
                'tagline' => 'Host a React storefront inside WordPress, with versioned releases and one-click rollback.',
                'accent'  => '#a16207',
                'soon'    => true,
            ],
        ];
    }

    /**
     * The catalog enriched with per-request status, ready to hand to the UI.
     * Pass `$exclude` (an app slug) to drop the app doing the asking — used by
     * the per-plugin cross-sell so an app never advertises itself.
     *
     * @return list<array{
     *   slug:string, name:string, tagline:string, accent:string,
     *   status:'active'|'available'|'soon', url:string
     * }>
     */
    public static function forBridge(string $exclude = ''): array
    {
        $active = Dock::registered();
        $out    = [];

        foreach (self::apps() as $app) {
            if ($app['slug'] === $exclude) {
                continue;
            }

            // Registered wins: `soon` describes an app that is not on this site, so an
            // installed one reads "active" whatever its flag (suite-catalog, "Status order").
            if (isset($active[$app['slug']])) {
                $status = 'active';
                $url    = admin_url('admin.php?page=' . $app['slug']);
            } elseif (!empty($app['soon'])) {
                $status = 'soon';
                $url    = self::SITE . ($app['page'] ?? '');
            } else {
                $status = 'available';
                $url    = self::SITE . ($app['page'] ?? '');
            }

            $out[] = [
                'slug'    => $app['slug'],
                'name'    => $app['name'],
                'tagline' => $app['tagline'],
                'accent'  => $app['accent'],
                'status'  => $status,
                'url'     => $url,
            ];
        }

        return $out;
    }
}
