<?php

namespace Zpdock\Framework\Settings;

/**
 * Merged settings schema across modules. Each field spec:
 *   [ 'type' => 'bool|int|string|string[]', 'default' => mixed,
 *     'sanitize' => callable|string|null, 'cap' => 'manage_options' ]
 *
 * The framework validates/sanitizes REST writes from this — no per-field
 * register_setting. This is the seam between the PHP core and the plugin UI
 * (spec §2.2/§2.3).
 */
final class Schema
{
    /** @var array<string,array<string,array<string,mixed>>> moduleId => field => spec */
    private array $modules = [];

    /** @param array<string,array<string,mixed>> $fields */
    public function merge(string $moduleId, array $fields): void
    {
        foreach ($fields as $key => $spec) {
            $this->modules[$moduleId][$key] = $spec + [
                'type'     => 'string',
                'default'  => null,
                'sanitize' => null,
                'cap'      => 'manage_options',
            ];
        }
    }

    /** @return array<string,array<string,mixed>> */
    public function forModule(string $moduleId): array
    {
        return $this->modules[$moduleId] ?? [];
    }

    /** @return array<string,mixed> */
    public function defaults(string $moduleId): array
    {
        $out = [];
        foreach ($this->forModule($moduleId) as $key => $spec) {
            $out[$key] = $spec['default'];
        }

        return $out;
    }

    public function has(string $moduleId): bool
    {
        return isset($this->modules[$moduleId]);
    }

    /**
     * Coerce + sanitize an incoming value set against a module's schema.
     * Unknown keys are dropped; missing keys are left untouched (partial update).
     *
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function sanitize(string $moduleId, array $input): array
    {
        $out = [];
        foreach ($this->forModule($moduleId) as $key => $spec) {
            if (!array_key_exists($key, $input)) {
                continue;
            }
            $out[$key] = $this->coerce($spec, $input[$key]);
        }

        return $out;
    }

    /**
     * @param array<string,mixed> $spec
     * @param mixed $value
     * @return mixed
     */
    private function coerce(array $spec, $value)
    {
        switch ($spec['type']) {
            case 'bool':
                $value = (bool) $value;
                break;
            case 'int':
                $value = (int) $value;
                break;
            case 'string[]':
                $value = is_array($value) ? array_values(array_map('strval', $value)) : [];
                break;
            case 'enum':
                // Constrain to the allowed set; fall back to the default otherwise.
                $allowed = isset($spec['options']) && is_array($spec['options'])
                    ? $spec['options']
                    : [];
                $value = in_array($value, $allowed, true) ? $value : $spec['default'];
                break;
            case 'string':
            default:
                $value = is_scalar($value) ? (string) $value : '';
                break;
        }

        // A named WP sanitizer ('sanitize_text_field') or any callable is applied
        // per-scalar (and per-element for arrays).
        $sanitize = $spec['sanitize'];
        if (is_callable($sanitize)) {
            $value = is_array($value) ? array_map($sanitize, $value) : $sanitize($value);
        }

        return $value;
    }
}
