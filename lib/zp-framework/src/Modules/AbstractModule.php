<?php

namespace Zpdock\Framework\Modules;

use Zpdock\Framework\Settings\Store;

/** Convenience base: sensible defaults + typed settings access. */
abstract class AbstractModule implements Module
{
    protected ?Store $store = null;

    /** Injected by the Registry before register(). */
    public function bind(Store $store): void
    {
        $this->store = $store;
    }

    public static function defaultEnabled(): bool
    {
        return true;
    }

    /**
     * Whether this module is a Pro (licensed) feature. Pro modules only wire
     * their hooks when the install is entitled (see Registry); otherwise they
     * stay dormant and the UI renders them locked. Free by default.
     */
    public static function isPro(): bool
    {
        return false;
    }

    /**
     * Why this module cannot run right now (features/plugin-modules.md "Enable
     * blockers"). Non-empty = the module is *held*: the Registry neither wires its
     * hooks nor lets it be enabled, and leaves its stored flag alone; it runs again
     * on the first request after the list goes empty. Asked on every call — keep it
     * to cheap probes (`defined()`, `function_exists()`, `class_exists()`).
     *
     * `reason` is plain text, no markup: one full sentence a user can act on — it
     * is the 409 message the admin-ui toasts verbatim.
     *
     * @return array<int,array{id:string,label:string,reason:string}>
     */
    public function blockers(): array
    {
        return [];
    }

    public function settingsSchema(): array
    {
        return [];
    }

    public function onEnable(): void
    {
    }

    public function onDisable(): void
    {
    }

    /**
     * Read one of this module's own settings (falls back to $default before boot).
     * @return mixed
     */
    protected function setting(string $key, $default = null)
    {
        return $this->store ? $this->store->get(static::id(), $key, $default) : $default;
    }
}
