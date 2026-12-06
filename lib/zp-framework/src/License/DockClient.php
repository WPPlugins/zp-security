<?php

namespace Zpdock\Framework\License;

/**
 * HTTP client for the zpdock gateway's plugin-facing license API
 * (`POST /v1/license/{activate,verify,deactivate}`). Plugins NEVER call zp-api
 * directly — zpdock is the single edge (zpdock-gateway-blueprint §1/§3).
 *
 * The contract shape is the license blueprint §8 (plugin can't tell it's a
 * proxy). activate takes the license key; verify/deactivate authenticate with
 * the stored ZPA activation token as a bearer.
 *
 * Never logs the license key or activation token (blueprint §15).
 */
final class DockClient
{
    /** Default public gateway; override per-env with the constant or filter. */
    private const DEFAULT_BASE_URL = 'https://api.zpdock.com';

    private int $timeout;

    public function __construct(int $timeoutSeconds = 10)
    {
        $this->timeout = $timeoutSeconds;
    }

    /**
     * Resolve the gateway base URL: `ZPDOCK_DOCK_URL` constant, or its old name (set in wp-config for
     * dev) → `zpdock_framework/dock_base_url` filter → production default.
     */
    public static function baseUrl(): string
    {
        // A pilot's wp-config may still carry the constant's old name: read both (§3.3).
        $dev  = \Zpdock\Framework\Migrate\Legacy::constant('ZPDOCK_DOCK_URL');
        $base = $dev ? (string) $dev : self::DEFAULT_BASE_URL;

        /** @var string $base */
        $base = (string) apply_filters('zpdock_framework/dock_base_url', $base);

        return untrailingslashit($base);
    }

    /**
     * @param array{pluginVersion?:string,wordpressVersion?:string} $versions
     * @return array<string,mixed>|\WP_Error decoded JSON body, or a transport error
     */
    public function activate(string $licenseKey, string $productSlug, string $domain, string $installationId, array $versions = [])
    {
        return $this->post('/v1/license/activate', array_merge([
            'licenseKey'     => $licenseKey,
            'productSlug'    => $productSlug,
            'domain'         => $domain,
            'installationId' => $installationId,
        ], $this->cleanVersions($versions)));
    }

    /**
     * @param array{pluginVersion?:string} $versions
     * @return array<string,mixed>|\WP_Error
     */
    public function verify(string $token, string $productSlug, string $domain, string $installationId, array $versions = [])
    {
        return $this->post('/v1/license/verify', array_merge([
            'productSlug'    => $productSlug,
            'domain'         => $domain,
            'installationId' => $installationId,
        ], $this->cleanVersions($versions)), $token);
    }

    /**
     * @return array<string,mixed>|\WP_Error
     */
    public function deactivate(string $token, string $productSlug, string $domain, string $installationId)
    {
        return $this->post('/v1/license/deactivate', [
            'productSlug'    => $productSlug,
            'domain'         => $domain,
            'installationId' => $installationId,
        ], $token);
    }

    /**
     * @param array<string,mixed> $body
     * @return array<string,mixed>|\WP_Error
     */
    private function post(string $path, array $body, ?string $bearer = null)
    {
        $headers = ['Content-Type' => 'application/json', 'Accept' => 'application/json'];
        if ($bearer !== null && $bearer !== '') {
            $headers['Authorization'] = 'Bearer ' . $bearer;
        }

        $res = wp_remote_post(self::baseUrl() . $path, [
            'timeout' => $this->timeout,
            'headers' => $headers,
            'body'    => wp_json_encode($body),
        ]);

        if (is_wp_error($res)) {
            return $res;
        }

        $code = (int) wp_remote_retrieve_response_code($res);
        $data = json_decode((string) wp_remote_retrieve_body($res), true);
        if (!is_array($data)) {
            $data = [];
        }
        // Carry the HTTP status so callers can distinguish transport (503) from
        // a business rejection (401/403 with a `reason`).
        $data['httpStatus'] = $code;

        return $data;
    }

    /** @param array<string,mixed> $versions @return array<string,string> */
    private function cleanVersions(array $versions): array
    {
        $out = [];
        foreach (['pluginVersion', 'wordpressVersion'] as $k) {
            if (!empty($versions[$k])) {
                $out[$k] = substr((string) $versions[$k], 0, 64);
            }
        }

        return $out;
    }
}
