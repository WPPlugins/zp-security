<?php

namespace Zpdock\Framework\Modules;

use Zpdock\Framework\Admin\Notices;
use Zpdock\Framework\Settings\Schema;
use Zpdock\Framework\Settings\Store;

/**
 * Instantiates modules, collects their schema, and registers the enabled ones.
 * Enabled state persists in `zpdock_<slug>_modules` = [ id => bool ]. A module that
 * throws during register() is auto-disabled with an admin notice (spec §2.1).
 *
 * Two reasons keep an enabled module from running, neither touching its stored
 * flag: *locked* (Pro, unentitled) and *held* (its blockers() is non-empty —
 * features/plugin-modules.md "Enable blockers").
 */
final class Registry
{
    private string $slug;
    private string $option;
    /** @var array<class-string<Module>> */
    private array $classes;
    private Schema $schema;
    private Store $store;
    /** @var callable():bool resolves whether this install is Pro-entitled. */
    private $entitled;
    /** @var array<string,Module> id => instance (all declared modules) */
    private array $modules = [];
    /** @var array<string,bool> id => true once register() has run this request. */
    private array $registered = [];
    /** @var array<string,bool>|null */
    private ?array $state = null;

    /**
     * @param array<class-string<Module>> $classes
     * @param (callable():bool)|null $entitled Pro-entitlement resolver; defaults
     *        to always-true so plugins without licensing are unaffected.
     */
    public function __construct(string $slug, array $classes, Schema $schema, Store $store, ?callable $entitled = null)
    {
        $this->slug     = $slug;
        $this->option   = "zpdock_{$slug}_modules";
        $this->classes  = $classes;
        $this->schema   = $schema;
        $this->store    = $store;
        $this->entitled = $entitled ?? static fn(): bool => true;
    }

    /** Hooked on `init`: instantiate all, collect schema, register the enabled. */
    public function boot(): void
    {
        foreach ($this->classes as $class) {
            $id     = $class::id();
            $module = new $class();
            if ($module instanceof AbstractModule) {
                $module->bind($this->store);
            }
            $this->modules[$id] = $module;
            $this->schema->merge($id, $module->settingsSchema());

            // A Pro module on an unentitled install stays dormant (no hooks),
            // even if it was enabled while previously licensed — degrade-to-free.
            // A held module (blockers) likewise; its flag stays what the user asked.
            if ($this->isEnabled($id) && !$this->isLocked($id) && !$this->blockers($id)) {
                $this->activate($id);
            }
        }
    }

    /** True when the module is Pro and this install is not entitled. */
    public function isLocked(string $id): bool
    {
        $class = $this->classFor($id);
        if (!$class || !method_exists($class, 'isPro') || !$class::isPro()) {
            return false;
        }

        return !($this->entitled)();
    }

    /**
     * What keeps this module from running right now — asked of the module every
     * call, never memoised (a consumer's probe may change within one request).
     * Rows are normalised to `{id, label, reason}` strings (a non-scalar value
     * reads as ''); a non-array row is dropped, a reason-less one still holds.
     * Before boot() there is no instance to ask, so nothing is held.
     *
     * @return array<int,array{id:string,label:string,reason:string}>
     */
    public function blockers(string $id): array
    {
        $module = $this->modules[$id] ?? null;
        if (!$module || !method_exists($module, 'blockers')) {
            return [];
        }

        $out = [];
        foreach ((array) $module->blockers() as $row) {
            if (!is_array($row)) {
                continue;
            }
            // Only scalars become strings: a (string) cast of an array warns (and the
            // warning lands in the REST JSON), of a plain object it throws — at boot().
            $out[] = [
                'id'     => is_scalar($row['id'] ?? null) ? (string) $row['id'] : '',
                'label'  => is_scalar($row['label'] ?? null) ? (string) $row['label'] : '',
                'reason' => is_scalar($row['reason'] ?? null) ? (string) $row['reason'] : '',
            ];
        }

        return $out;
    }

    /**
     * Run a module's register() at most once per request, auto-disabling it with
     * a notice if it throws. Called from boot() for boot-time-enabled modules and
     * from setEnabled() so a module toggled on at runtime wires its hooks in the
     * same request (WP hooks can't be un-registered, so a later disable simply
     * takes effect on the next load).
     */
    private function activate(string $id): void
    {
        if (isset($this->registered[$id])) {
            return;
        }
        if ($this->isLocked($id)) {
            return; // Pro feature, unentitled — do not wire its hooks.
        }
        if ($this->blockers($id)) {
            return; // Held — something in the environment forbids it right now.
        }
        $module = $this->modules[$id] ?? null;
        if (!$module) {
            return;
        }
        try {
            $module->register();
            $this->registered[$id] = true;
        } catch (\Throwable $e) {
            $this->setEnabled($id, false);
            Notices::instance($this->slug)->error(
                sprintf('Module "%s" was disabled after an error: %s', $id, $e->getMessage())
            );
        }
    }

    public function isEnabled(string $id): bool
    {
        $state = $this->state();
        if (array_key_exists($id, $state)) {
            return (bool) $state[$id];
        }
        $class = $this->classFor($id);

        return $class ? $class::defaultEnabled() : false;
    }

    /**
     * Toggle a module and run its onEnable/onDisable side-effects on transitions.
     *
     * Enabling a held module is refused: nothing is written, onEnable() does not
     * run, and the blockers come back. The check precedes the read-modify-write of
     * the option, so a refusal never races another toggle. Disabling is always
     * allowed.
     *
     * @return array<int,array{id:string,label:string,reason:string}> `[]` = done
     */
    public function setEnabled(string $id, bool $enabled): array
    {
        if ($enabled) {
            $blocked = $this->blockers($id);
            if ($blocked) {
                return $blocked;
            }
        }

        $was    = $this->isEnabled($id);
        $module = $this->modules[$id] ?? null;

        $state      = $this->state();
        $state[$id] = $enabled;
        $this->state = $state;
        update_option($this->option, $state, false);

        if ($module && $enabled && !$was) {
            $module->onEnable();
            $this->activate($id); // wire its hooks in THIS request, not just next
        } elseif ($module && !$enabled && $was) {
            $module->onDisable();
        }

        return [];
    }

    /** @return array<int,array{id:string,enabled:bool,default:bool,pro:bool,locked:bool,blocked:array<int,array{id:string,label:string,reason:string}>}> */
    public function describe(): array
    {
        $out = [];
        foreach ($this->classes as $class) {
            $id    = $class::id();
            $pro   = method_exists($class, 'isPro') && $class::isPro();
            $out[] = [
                'id'      => $id,
                'enabled' => $this->isEnabled($id),
                'default' => $class::defaultEnabled(),
                'pro'     => $pro,
                'locked'  => $this->isLocked($id),
                'blocked' => $this->blockers($id),
            ];
        }

        return $out;
    }

    public function has(string $id): bool
    {
        return $this->classFor($id) !== null;
    }

    /** @return array<string,bool> */
    private function state(): array
    {
        if ($this->state === null) {
            $stored      = get_option($this->option, []);
            $this->state = is_array($stored) ? $stored : [];
        }

        return $this->state;
    }

    /** @return class-string<Module>|null */
    private function classFor(string $id): ?string
    {
        foreach ($this->classes as $class) {
            if ($class::id() === $id) {
                return $class;
            }
        }

        return null;
    }
}
