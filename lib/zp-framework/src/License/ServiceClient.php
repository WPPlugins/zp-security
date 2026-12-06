<?php

namespace Zpdock\Framework\License;

/**
 * The supported way for a plugin to call an **entitled service** on zpdock with its
 * stored activation token — updates, feeds, the Google Drive OAuth relay, whatever comes
 * next. The license endpoints themselves stay with `DockClient`; this is everything past
 * them.
 *
 * It exists so no plugin has to reach into `LicenseStore` for the plaintext token. The
 * token is read here, sent as a bearer, and never returned, logged, or exposed to the
 * caller — a plugin sees `ok`, a status and a body, never the credential.
 *
 * Failure shape is deliberately uniform, because every entitled service degrades the same
 * way: `transport` separates "zpdock could not be reached / answered nonsense" from
 * "zpdock answered, and the answer is a rejection". A plugin parks work on the first and
 * acts on the second — it must never treat an unreachable service as a verdict.
 *
 * @phpstan-type ServiceResult array{ok:bool,status:int,data:array<string,mixed>,error:string,message:string,transport:bool}
 */
final class ServiceClient
{
    private LicenseStore $store;
    private int $timeout;

    public function __construct(string $slug, ?LicenseStore $store = null, int $timeoutSeconds = 15)
    {
        $this->store   = $store ?? new LicenseStore($slug);
        $this->timeout = $timeoutSeconds;
    }

    /** Same base as the license surface — zpdock is one origin (`ZPDOCK_DOCK_URL` in dev). */
    public static function baseUrl(): string
    {
        return DockClient::baseUrl();
    }

    /**
     * Whether an authenticated call can even be attempted. False means the site is not
     * licensed (or the token is unreadable after a salt change): callers should surface
     * "connect your license first", not a failed request.
     */
    public function isEntitled(): bool
    {
        return $this->store->token() !== '';
    }

    /**
     * POST JSON to an entitled endpoint.
     *
     * @param string               $path relative, e.g. `/v1/oauth/google/start`
     * @param array<string,mixed>  $body
     * @param bool                 $authenticated false for endpoints that carry their own
     *                                            credential in the body (the relay's
     *                                            refresh/revoke use a per-install secret)
     * @return ServiceResult
     */
    public function post(string $path, array $body = [], bool $authenticated = true): array
    {
        $headers = ['Content-Type' => 'application/json', 'Accept' => 'application/json'];

        if ($authenticated) {
            $token = $this->store->token();
            if ($token === '') {
                return $this->failure(0, 'not_entitled', 'This site is not licensed.', false);
            }
            $headers['Authorization'] = 'Bearer ' . $token;
        }

        $res = wp_remote_post(self::baseUrl() . $path, [
            'timeout' => $this->timeout,
            'headers' => $headers,
            'body'    => wp_json_encode($body),
        ]);

        if (is_wp_error($res)) {
            return $this->failure(0, 'unreachable', $res->get_error_message(), true);
        }

        $status = (int) wp_remote_retrieve_response_code($res);
        $data   = json_decode((string) wp_remote_retrieve_body($res), true);

        // A 2xx that is not JSON is a proxy or a WAF talking, not the service — treat it
        // as transport noise so the caller retries instead of acting on a made-up verdict.
        if (!is_array($data)) {
            return $this->failure($status, 'unreadable', 'Unexpected response from the service.', true);
        }

        if ($status >= 200 && $status < 300) {
            return ['ok' => true, 'status' => $status, 'data' => $data, 'error' => '', 'message' => '', 'transport' => false];
        }

        return [
            'ok'      => false,
            'status'  => $status,
            'data'    => $data,
            'error'   => (string) ($data['error'] ?? 'server_error'),
            'message' => (string) ($data['message'] ?? ''),
            // 5xx and 429 are "come back later"; a 4xx below that is an answer.
            'transport' => $status >= 500 || $status === 429,
        ];
    }

    /**
     * GET an endpoint, optionally conditionally.
     *
     * Two things it does that `post()` does not, both because the endpoints shaped like
     * this are **documents** rather than actions:
     *
     * - `authenticated: false` is a first-class case. Some zpdock surfaces are anonymous
     *   public feeds on purpose (the CDN bypass policy; the vuln feed next) — withholding
     *   a safety baseline from an unlicensed site would only produce an incident that is
     *   still ours. An anonymous call sends no bearer at all, so the server cannot learn
     *   who asked.
     * - The **ETag travels both ways**. `etag` in the result is what the server sent;
     *   passing it back as `If-None-Match` earns a `304`, which is reported as `ok` with
     *   status 304 and an empty `data`. A caller that ignores the distinction still
     *   behaves correctly — it just re-stores what it already had.
     *
     * @param string              $path    relative, e.g. `/v1/cdn/policy`
     * @param array<string,mixed> $options {authenticated?: bool, etag?: string, headers?: array<string,string>}
     *
     * @return ServiceResult&array{etag:string}
     */
    public function get(string $path, array $options = []): array
    {
        $authenticated = (bool) ($options['authenticated'] ?? true);
        $headers       = ['Accept' => 'application/json'] + (array) ($options['headers'] ?? []);

        if ($authenticated) {
            $token = $this->store->token();
            if ($token === '') {
                return $this->failure(0, 'not_entitled', 'This site is not licensed.', false) + ['etag' => ''];
            }
            $headers['Authorization'] = 'Bearer ' . $token;
        }

        if (($options['etag'] ?? '') !== '') {
            $headers['If-None-Match'] = (string) $options['etag'];
        }

        $res = wp_remote_get(self::baseUrl() . $path, [
            'timeout' => $this->timeout,
            'headers' => $headers,
        ]);

        if (is_wp_error($res)) {
            return $this->failure(0, 'unreachable', $res->get_error_message(), true) + ['etag' => ''];
        }

        $status = (int) wp_remote_retrieve_response_code($res);
        $etag   = trim((string) wp_remote_retrieve_header($res, 'etag'));

        // Not modified: there is no body by definition, so an empty `data` is the answer
        // rather than a parse failure.
        if ($status === 304) {
            return ['ok' => true, 'status' => 304, 'data' => [], 'error' => '', 'message' => '', 'transport' => false, 'etag' => $etag];
        }

        // No content: an answer with no body by definition — the updates feed's "nothing
        // newer" (updates contract §3). Without this an empty body fell through to
        // `unreadable`/`transport`, turning every "nothing newer" into a retry-later.
        if ($status === 204) {
            return ['ok' => true, 'status' => 204, 'data' => [], 'error' => '', 'message' => '', 'transport' => false, 'etag' => $etag];
        }

        $data = json_decode((string) wp_remote_retrieve_body($res), true);

        // Same reasoning as `post()`: a 2xx that is not JSON is a proxy or a WAF talking.
        if (!is_array($data)) {
            return $this->failure($status, 'unreadable', 'Unexpected response from the service.', true) + ['etag' => ''];
        }

        if ($status >= 200 && $status < 300) {
            return ['ok' => true, 'status' => $status, 'data' => $data, 'error' => '', 'message' => '', 'transport' => false, 'etag' => $etag];
        }

        return [
            'ok'        => false,
            'status'    => $status,
            'data'      => $data,
            'error'     => (string) ($data['error'] ?? 'server_error'),
            'message'   => (string) ($data['message'] ?? ''),
            'transport' => $status >= 500 || $status === 429,
            'etag'      => '',
        ];
    }

    /**
     * Stream an entitled file to disk — the Pro update zip (updates contract §4).
     *
     * One request, made the way the contract fixes it and nothing else: the bearer set on
     * this request only (no global `http_request_args` filter), `redirection => 0` because
     * `WP_Http` re-sends every header — the bearer included — to whatever `Location` names,
     * and plain `wp_remote_get` rather than `download_url()`, whose safe-URL check refuses
     * the devenv's `10.0.2.2:3001`. A `3xx` therefore comes back as a non-200 status, which
     * the caller treats as a failed download. The token, as everywhere here, never leaves
     * this class.
     *
     * @param string $url      absolute; the caller has already checked it is the dock's
     * @param string $filename where the body is streamed to; the caller owns the file
     * @return array{ok:bool,status:int,error:string,message:string}
     */
    public function download(string $url, string $filename, int $timeoutSeconds = 300): array
    {
        $token = $this->store->token();
        if ($token === '') {
            return ['ok' => false, 'status' => 0, 'error' => 'not_entitled', 'message' => 'This site is not licensed.'];
        }

        $res = wp_remote_get($url, [
            'timeout'     => $timeoutSeconds,
            'redirection' => 0,
            'stream'      => true,
            'filename'    => $filename,
            'headers'     => ['Accept' => 'application/zip', 'Authorization' => 'Bearer ' . $token],
        ]);

        if (is_wp_error($res)) {
            return ['ok' => false, 'status' => 0, 'error' => 'unreachable', 'message' => $res->get_error_message()];
        }

        $status = (int) wp_remote_retrieve_response_code($res);
        if ($status !== 200) {
            return ['ok' => false, 'status' => $status, 'error' => 'http_' . $status, 'message' => 'The download was refused.'];
        }

        return ['ok' => true, 'status' => 200, 'error' => '', 'message' => ''];
    }

    /**
     * @return ServiceResult
     */
    private function failure(int $status, string $error, string $message, bool $transport): array
    {
        return ['ok' => false, 'status' => $status, 'data' => [], 'error' => $error, 'message' => $message, 'transport' => $transport];
    }
}
