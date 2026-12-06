<?php

namespace Zpdock\Security\Modules;

use Zpdock\Framework\Modules\AbstractModule;

/**
 * Security headers — a safe-by-default static set on the front-end + login
 * screen. No CSP in v1 (implementation plan §3.2). HSTS is a separate opt-in
 * and is only ever sent over HTTPS — sending it correctly is harmless on HTTP,
 * but gating on is_ssl() avoids advertising a policy the site can't honour.
 */
final class Headers extends AbstractModule
{
    public static function id(): string
    {
        return 'headers';
    }

    public static function defaultEnabled(): bool
    {
        return true;
    }

    public function settingsSchema(): array
    {
        return [
            // Off by default — enabling HSTS on a site that later drops HTTPS
            // locks browsers out for the max-age window.
            'hsts' => ['type' => 'bool', 'default' => false],
        ];
    }

    public function register(): void
    {
        // send_headers fires for front-end requests; login_init covers wp-login.php
        // (which never reaches send_headers).
        add_action('send_headers', [$this, 'emit']);
        add_action('login_init', [$this, 'emit']);
    }

    /**
     * The header set as a map — pure, so tests assert on it directly.
     *
     * @return array<string,string>
     */
    public function headerMap(): array
    {
        $headers = [
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options'        => 'SAMEORIGIN',
            'Referrer-Policy'        => 'strict-origin-when-cross-origin',
            'Permissions-Policy'     => 'camera=(), microphone=(), geolocation=()',
        ];

        if ((bool) $this->setting('hsts', false) && is_ssl()) {
            // 180 days; no includeSubDomains/preload — those are one-way doors
            // that belong to a deliberate server-level decision, not a plugin.
            $headers['Strict-Transport-Security'] = 'max-age=15552000';
        }

        return $headers;
    }

    public function emit(): void
    {
        if (headers_sent()) {
            return;
        }
        foreach ($this->headerMap() as $name => $value) {
            header($name . ': ' . $value);
        }
    }
}
