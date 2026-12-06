<?php

namespace Zpdock\Framework\Rest;

use Zpdock\Framework\Modules\Registry;
use Zpdock\Framework\Settings\Schema;
use Zpdock\Framework\Settings\Store;

/**
 * Auto-generated REST for a plugin's settings/modules — the seam between the
 * PHP framework and the plugin's own UI (spec §2.2/§2.3). Namespace
 * `<slug>/v1` (slugs already carry the `zp-` prefix, e.g. `zp-speed/v1`),
 * permission manage_options + the standard wp_rest nonce.
 */
final class SettingsController
{
    private string $slug;
    private string $ns;
    private Registry $registry;
    private Schema $schema;
    private Store $store;

    public function __construct(string $slug, Registry $registry, Schema $schema, Store $store)
    {
        $this->slug     = $slug;
        $this->ns       = "{$slug}/v1";
        $this->registry = $registry;
        $this->schema   = $schema;
        $this->store    = $store;
    }

    public function register(): void
    {
        $auth = [$this, 'can'];

        register_rest_route($this->ns, '/state', [
            'methods'             => 'GET',
            'callback'            => [$this, 'getState'],
            'permission_callback' => $auth,
        ]);

        register_rest_route($this->ns, '/settings', [
            [
                'methods'             => 'GET',
                'callback'            => [$this, 'getSettings'],
                'permission_callback' => $auth,
            ],
            [
                'methods'             => 'POST',
                'callback'            => [$this, 'saveSettings'],
                'permission_callback' => $auth,
            ],
        ]);

        register_rest_route($this->ns, '/modules', [
            'methods'             => 'POST',
            'callback'            => [$this, 'toggleModule'],
            'permission_callback' => $auth,
        ]);
    }

    public function can(): bool
    {
        return current_user_can('manage_options');
    }

    public function getState()
    {
        $payload = [
            'modules'  => $this->registry->describe(),
            'settings' => $this->settingsPayload(),
        ];

        /**
         * Let the plugin add extra top-level blocks to /state without owning
         * the route (e.g. zp-speed's `auto` block). Hook name is the slug +
         * `_state`, e.g. `zp-speed_state`.
         *
         * @param array<string,mixed> $payload
         */
        $payload = apply_filters("{$this->slug}_state", $payload);

        // Live refresh: mint a fresh nonce on every read so an admin page that
        // keeps fetching never falls out of authentication. Set *after* the
        // filter — `nonce` is a reserved top-level key a plugin's state block
        // can neither clobber nor spoof. The permission callback has already
        // established the caller, so this only re-issues what the page's
        // wp_localize_script() bridge handed out at load.
        $payload['nonce'] = wp_create_nonce('wp_rest');

        return rest_ensure_response($payload);
    }

    public function getSettings()
    {
        return rest_ensure_response($this->settingsPayload());
    }

    public function saveSettings(\WP_REST_Request $req)
    {
        $body = $req->get_json_params();
        if (!is_array($body) || !isset($body['module'])) {
            return new \WP_Error('zpdock_bad_request', 'Expected { module, values }.', ['status' => 400]);
        }

        $moduleId = (string) $body['module'];
        if (!$this->schema->has($moduleId)) {
            return new \WP_Error('zpdock_unknown_module', 'Unknown module.', ['status' => 404]);
        }

        $values = isset($body['values']) && is_array($body['values']) ? $body['values'] : [];
        $clean  = $this->schema->sanitize($moduleId, $values);
        $this->store->setModule($moduleId, $clean);

        return rest_ensure_response($this->settingsPayload());
    }

    public function toggleModule(\WP_REST_Request $req)
    {
        $body = $req->get_json_params();
        $id   = isset($body['id']) ? (string) $body['id'] : '';
        if (!$this->registry->has($id)) {
            return new \WP_Error('zpdock_unknown_module', 'Unknown module.', ['status' => 404]);
        }

        // A held module (features/settings-rest.md "The /modules toggle and blockers"):
        // the message is the first reason verbatim — every admin-ui toasts it as is —
        // or a generic line when that reason is empty, so the toast is never blank.
        $blocked = $this->registry->setEnabled($id, !empty($body['enabled']));
        if ($blocked) {
            $message = $blocked[0]['reason'] !== ''
                ? $blocked[0]['reason']
                : sprintf('Module "%s" cannot be enabled right now.', $id);

            return new \WP_Error('zpdock_module_blocked', $message, ['status' => 409, 'blocked' => $blocked]);
        }

        return rest_ensure_response(['modules' => $this->registry->describe()]);
    }

    /**
     * @return array<string,array<string,mixed>> module id => (defaults merged with saved)
     */
    private function settingsPayload(): array
    {
        $out = [];
        foreach ($this->registry->describe() as $meta) {
            $id       = $meta['id'];
            $out[$id] = array_merge($this->schema->defaults($id), $this->store->forModule($id));
        }

        return $out;
    }
}
