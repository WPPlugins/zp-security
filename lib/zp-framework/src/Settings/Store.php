<?php

namespace Zpdock\Framework\Settings;

/**
 * Read/write the single per-plugin settings option `zpdock_<slug>_settings`,
 * namespaced by module id: [ moduleId => [ field => value ] ]. autoload = no.
 */
final class Store
{
    private string $option;

    public function __construct(string $slug)
    {
        $this->option = "zpdock_{$slug}_settings";
    }

    /** @return array<string,array<string,mixed>> */
    public function all(): array
    {
        $data = get_option($this->option, []);

        return is_array($data) ? $data : [];
    }

    /** @return mixed */
    public function get(string $moduleId, string $key, $default = null)
    {
        $all = $this->all();

        return $all[$moduleId][$key] ?? $default;
    }

    /** @return array<string,mixed> */
    public function forModule(string $moduleId): array
    {
        $all = $this->all();

        return isset($all[$moduleId]) && is_array($all[$moduleId]) ? $all[$moduleId] : [];
    }

    /**
     * Persist an (already-sanitized) value set for one module, merged over
     * whatever is stored. Returns the module's new value map.
     *
     * @param array<string,mixed> $values
     * @return array<string,mixed>
     */
    public function setModule(string $moduleId, array $values): array
    {
        $all             = $this->all();
        $all[$moduleId]  = array_merge($all[$moduleId] ?? [], $values);
        update_option($this->option, $all, false);

        return $all[$moduleId];
    }

    public function resetModule(string $moduleId): void
    {
        $all = $this->all();
        unset($all[$moduleId]);
        update_option($this->option, $all, false);
    }

    /**
     * Replace the entire settings blob (used to restore a snapshot). The caller
     * owns the shape: an already-sanitized module => values map.
     *
     * @param array<string,array<string,mixed>> $all
     */
    public function replaceAll(array $all): void
    {
        update_option($this->option, $all, false);
    }
}
