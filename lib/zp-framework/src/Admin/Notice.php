<?php

namespace Zpdock\Framework\Admin;

/**
 * The suite's admin notice: one look, wherever it is printed from.
 *
 * WordPress's own `.notice` boxes are grey slabs that every plugin on the site
 * also prints, so a ZP message was indistinguishable from anyone else's. This
 * renders the card ZP Companion introduced -- rounded, white, a coloured left
 * edge for tone, the suite mark, and an optional call to action on the right --
 * from a single place, so the six plugins cannot drift apart.
 *
 * Usage:
 *
 *     Notice::render('ZP Image is optimizing your library.', [
 *         'tone'      => Notice::INFO,
 *         'cta'       => admin_url('admin.php?page=zp-image'),
 *         'ctaLabel'  => 'View progress',
 *     ]);
 *
 * Anything global has to register idempotently with several suite plugins
 * active (CLAUDE.md), which for a shared stylesheet means: one style handle,
 * registered at most once per request by whichever plugin renders first, and
 * printed by core's style queue (never a hand-written style tag).
 */
final class Notice
{
    public const INFO    = 'info';
    public const SUCCESS = 'success';
    public const WARNING = 'warning';
    public const ERROR   = 'error';

    /** The left edge, and the mark, take their colour from the tone. */
    private const TONES = [
        self::INFO    => '#0A65F7',
        self::SUCCESS => '#16a34a',
        self::WARNING => '#d97706',
        self::ERROR   => '#dc2626',
    ];

    /** The src-less style handle the card's CSS rides on (directory-review D3). */
    public const STYLE_HANDLE = 'zpdock-admin-notice';

    /** Set the first time a notice renders in a request: sprite out, CSS queued. */
    private static bool $styled = false;

    /**
     * @param array{
     *     tone?:string,
     *     cta?:string,
     *     ctaLabel?:string,
     *     external?:bool,
     *     icon?:string,
     *     dismissible?:bool,
     *     class?:string
     * } $options
     */
    public static function render(string $message, array $options = []): void
    {
        echo self::html($message, $options); // phpcs:ignore -- escaped in html()
    }

    /**
     * The markup, for callers that need to place it themselves.
     *
     * `$message` may carry inline markup (a `<strong>`, a link), so it is the
     * caller's job to escape what it interpolates -- exactly as with core's
     * `printf('<div class="notice">%s</div>', …)`. Everything this method adds
     * around it is escaped here.
     *
     * @param array<string,mixed> $options
     */
    public static function html(string $message, array $options = []): string
    {
        $tone = (string) ($options['tone'] ?? self::INFO);
        if (!isset(self::TONES[$tone])) {
            $tone = self::INFO;
        }

        $classes = ['zp-admin-notice', 'zp-admin-notice--' . $tone];
        if (!empty($options['dismissible'])) {
            // Core's common.js injects the ✕ and handles the click for anything
            // carrying these two classes; our own styles win on the rest.
            $classes[] = 'notice';
            $classes[] = 'is-dismissible';
        }
        if (!empty($options['class'])) {
            $classes[] = (string) $options['class'];
        }

        $html = self::styles()
            . '<div class="' . esc_attr(implode(' ', $classes)) . '">'
            . '<span class="zp-notice-icon">' . self::icon($options['icon'] ?? null) . '</span>'
            . '<div class="zp-notice-content">'
            . '<p class="zp-notice-message">' . $message . '</p>';

        $cta = (string) ($options['cta'] ?? '');
        if ($cta !== '') {
            $target = !empty($options['external'])
                ? ' target="_blank" rel="noopener noreferrer"'
                : '';
            $html .= '<a href="' . esc_url($cta) . '" class="zp-notice-button"' . $target . '>'
                . esc_html((string) ($options['ctaLabel'] ?? 'Open')) . '</a>';
        }

        return $html . '</div></div>';
    }

    /**
     * The icon: an inline SVG (the suite mark by default, taking the tone's
     * colour through `currentColor`) or an `<img>` when a URL is given -- which
     * is what ZP Companion's white-label logo needs.
     */
    private static function icon(?string $icon): string
    {
        if (is_string($icon) && $icon !== '') {
            if (stripos(ltrim($icon), '<svg') === 0) {
                return $icon;
            }

            return '<img class="zp-notice-logo" src="' . esc_url($icon) . '" alt="" />';
        }

        // A reference to the sprite printed once per request, not another copy:
        // the mark is a 5 KB path, and a page with three notices should not
        // carry 15 KB of identical geometry.
        return '<svg class="zp-notice-mark" aria-hidden="true" focusable="false">'
            . '<use href="#zp-notice-mark"></use></svg>';
    }

    /**
     * The ZP Dock mark as a hidden `<symbol>`, ready to be referenced.
     *
     * Read from the same file the menu icon uses rather than duplicated here, so
     * the mark has one home. That file ships mono-white for the dark admin menu
     * and would be invisible on this white card, so its fill becomes
     * `currentColor` and the tone's CSS decides the colour.
     */
    private static function sprite(): string
    {
        $file = __DIR__ . '/../../assets/dock-icon.svg';
        $svg  = is_readable($file) ? (string) file_get_contents($file) : '';
        if ($svg === '') {
            return '';
        }

        if (!preg_match('/<svg\b([^>]*)>(.*)<\/svg>/is', $svg, $m)) {
            return '';
        }

        $viewBox = preg_match('/viewBox="([^"]*)"/i', $m[1], $vb) ? $vb[1] : '0 0 24 24';
        $inner   = str_replace('#ffffff', 'currentColor', $m[2]);

        return '<svg xmlns="http://www.w3.org/2000/svg" width="0" height="0"'
            . ' style="position:absolute" aria-hidden="true">'
            . '<symbol id="zp-notice-mark" viewBox="' . esc_attr($viewBox) . '">'
            . $inner
            . '</symbol></svg>';
    }

    /**
     * The sprite, plus the card's CSS on its way to the page -- once per request.
     *
     * The CSS rides a registered style handle with no file and goes out through
     * `wp_add_inline_style()`, so core prints the tag. Notices are mostly decided on
     * `admin_notices`, after the head has printed: then the handle is printed on the
     * spot with `wp_print_styles()`. A caller that renders before the head (or
     * during `admin_enqueue_scripts`) gets a plain enqueue and the CSS lands in
     * `<head>`. A screen that shows no notice never loads it. Only the sprite is
     * returned, so the markup of every card is what it always was.
     */
    private static function styles(): string
    {
        if (self::$styled) {
            return '';
        }
        self::$styled = true;

        if (function_exists('wp_register_style')) {
            self::registerStyle();
            if (self::headPrinted()) {
                wp_print_styles(self::STYLE_HANDLE);
            } else {
                wp_enqueue_style(self::STYLE_HANDLE);
            }
        }

        return self::sprite();
    }

    /**
     * Register the handle and attach the CSS, idempotently: with several suite
     * plugins active the first renderer registers, everyone after finds it.
     */
    private static function registerStyle(): void
    {
        if (wp_style_is(self::STYLE_HANDLE, 'registered')) {
            return;
        }

        wp_register_style(self::STYLE_HANDLE, false, [], null);
        wp_add_inline_style(self::STYLE_HANDLE, self::css());
    }

    /** Whether the document head has already printed its styles. */
    private static function headPrinted(): bool
    {
        return did_action('admin_print_styles') > 0 || did_action('wp_print_styles') > 0;
    }

    /** The card's stylesheet, scoped to `.zp-admin-notice` and `.zp-notice-*`. */
    private static function css(): string
    {
        $rules = '';
        foreach (self::TONES as $tone => $colour) {
            $rules .= ".zp-admin-notice--{$tone}{border-left-color:{$colour}}"
                . ".zp-admin-notice--{$tone} .zp-notice-icon{color:{$colour}}";
        }

        return '.zp-admin-notice{position:relative;background:#fff;border:none;'
            . 'box-shadow:0 1px 2px rgba(0,0,0,.08);margin:8px 12px 8px 2px;border-radius:6px;'
            . 'padding:7px 12px;border-left:3px solid #0A65F7;display:flex;align-items:center;gap:10px}'
            // `dismissible` borrows core's `.notice` class, which drags in core's
            // own rules -- and several of them outrank a bare `.zp-notice-*`
            // class: `div.notice a` (0,1,1) repainted the CTA in the admin theme
            // colour on our blue button, `.notice p` (0,1,1) re-spaced the
            // message, `.wp-core-ui .notice.is-dismissible` (0,3,0) re-padded the
            // card. Everything core can reach is scoped under `.zp-admin-notice`
            // to win on specificity rather than on source order.
            . '.wp-core-ui .zp-admin-notice.is-dismissible{padding-right:38px}'
            . '.zp-notice-icon{flex-shrink:0;width:24px;height:24px;display:flex;align-items:center;'
            . 'justify-content:center;color:#0A65F7}'
            . '.zp-notice-icon .zp-notice-mark,.zp-notice-logo{width:22px;height:22px;display:block;'
            . 'object-fit:contain}'
            . '.zp-notice-content{flex-grow:1;display:flex;align-items:center;'
            . 'justify-content:space-between;gap:16px;flex-wrap:wrap}'
            . '.zp-admin-notice .zp-notice-message{margin:0;padding:0;color:#393E46;font-size:13px;'
            . 'line-height:1.4}'
            . '.zp-admin-notice .zp-notice-button{display:inline-flex;align-items:center;gap:6px;'
            . 'flex-shrink:0;white-space:nowrap;background:#0A65F7;color:#fff;padding:4px 10px;'
            . 'border-radius:5px;text-decoration:none;font-size:12px;font-weight:500;line-height:1.6;'
            . 'border:none;cursor:pointer;transition:background .2s ease}'
            . '.zp-admin-notice .zp-notice-button:hover,.zp-admin-notice .zp-notice-button:focus'
            . '{color:#fff;text-decoration:none}'
            . '.zp-admin-notice .zp-notice-button:hover{background:#0850d2}'
            . '.zp-admin-notice .zp-notice-button:focus{outline:none;'
            . 'box-shadow:0 0 0 2px rgba(10,101,247,.25)}'
            . $rules;
    }

    /**
     * Test seam: let a fresh request queue the stylesheet again -- the flag, and
     * core's record of the handle (registered, queued, printed).
     */
    public static function resetStyles(): void
    {
        self::$styled = false;
        if (function_exists('wp_styles')) {
            $styles = wp_styles();
            $styles->remove(self::STYLE_HANDLE);
            $styles->done  = array_values(array_diff($styles->done, [self::STYLE_HANDLE]));
            $styles->queue = array_values(array_diff($styles->queue, [self::STYLE_HANDLE]));
        }
    }
}
