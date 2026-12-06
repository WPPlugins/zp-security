<?php

namespace Zpdock\Framework\Admin;

/** Adds a "Settings" (or custom) link to the plugin's row on the Plugins screen. */
final class ActionLinks
{
    public static function add(string $pluginFile, string $url, string $label = 'Settings'): void
    {
        add_filter(
            'plugin_action_links_' . plugin_basename($pluginFile),
            static function (array $links) use ($url, $label): array {
                array_unshift($links, sprintf('<a href="%s">%s</a>', esc_url($url), esc_html($label)));

                return $links;
            }
        );
    }
}
