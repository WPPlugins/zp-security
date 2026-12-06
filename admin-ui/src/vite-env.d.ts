/// <reference types="vite/client" />

/**
 * Which build this bundle is: `true` in the wordpress.org (Lite) zip, `false`
 * in the Pro zip and in dev. A literal from vite.config.ts's `define`, so
 * `if (!__ZP_LITE__)` is a constant-false branch Rollup removes in Lite.
 */
declare const __ZP_LITE__: boolean;
