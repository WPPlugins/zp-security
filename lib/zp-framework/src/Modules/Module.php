<?php

namespace Zpdock\Framework\Modules;

/**
 * A toggleable feature unit. See zp-framework-spec §2.1.
 * Prefer extending AbstractModule for the sensible defaults + settings access.
 */
interface Module
{
    /** Stable id, e.g. 'page-cache'. */
    public static function id(): string;

    public static function defaultEnabled(): bool;

    /** Add hooks. Called only when the module is enabled. */
    public function register(): void;

    /** @return array<string,array<string,mixed>> field => spec (see Settings\Schema). */
    public function settingsSchema(): array;

    /** Side-effects when turning on (e.g. write advanced-cache.php). */
    public function onEnable(): void;

    /** Full cleanup of this module's artifacts. */
    public function onDisable(): void;
}
