import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';

// ZP Security talks ONLY to its own plugin REST (`zp-security/v1`, same origin).
// Built assets are enqueued by WP, so emit predictable file names.
//
// React is WordPress's, not ours (react-externals, D2 — docs/build/react-externals.md
// in the superproject): every `react` / `react-dom` specifier stays external and
// resolves to a core global; the bundle is a classic IIFE that Admin\Page enqueues
// behind the core `react`, `react-dom`, `react-jsx-runtime` and `wp-element`
// handles. `createRoot` comes from `wp.element` (WordPress's public API since
// 6.2). Any other react-dom subpath has no global and fails the build.
// `npm run dev` is unaffected.
const REACT_GLOBALS: Record<string, string> = {
  react: 'React',
  'react-dom': 'ReactDOM',
  'react/jsx-runtime': 'ReactJSXRuntime',
  'react-dom/client': 'wp.element',
};

export default defineConfig({
  plugins: [react()],
  // Which of the two builds this bundle is. The release builder sets ZP_LITE=1
  // for the wordpress.org zip (lite.json `uiDefine`); a plain `npm run build`
  // stays Pro. Defined as a literal so Rollup can fold the constant and DROP the
  // Pro pages' dynamic import rather than merely hide them — absent, not locked
  // (security-wporg; zp-speed's vite.config.ts is the reference).
  define: {
    __ZP_LITE__: JSON.stringify(process.env.ZP_LITE === '1'),
  },
  server: {
    port: Number(process.env.PORT) || 5177,
  },
  build: {
    outDir: '../assets/admin-ui',
    emptyOutDir: true,
    // WP enqueues only admin-ui.js + admin-ui.css, so keep imported assets (the
    // brand logo SVG) inlined into the bundle rather than emitted as loose files
    // with root-absolute URLs that wouldn't resolve from the plugin subdir.
    assetsInlineLimit: 100 * 1024,
    modulePreload: false,
    // An IIFE chunk would otherwise carry its CSS as a runtime <style> injector;
    // one extracted admin-ui.css keeps the file Admin\Page enqueues.
    cssCodeSplit: false,
    rollupOptions: {
      external: (id) => /^react(-dom)?(\/|$)/.test(id),
      output: {
        format: 'iife',
        globals: REACT_GLOBALS,
        entryFileNames: 'admin-ui.js',
        assetFileNames: 'admin-ui.[ext]',
        // An IIFE cannot split: the dev-only mocks import in main.tsx and the Pro
        // pages' import in App.tsx are folded back into the entry. Each exists for
        // Rollup's benefit: behind a constant-false branch (DEV, __ZP_LITE__) it
        // DROPS that whole graph.
        inlineDynamicImports: true,
      },
      onwarn(warning, warn) {
        if (warning.code === 'MISSING_GLOBAL_NAME') {
          throw new Error(`react-externals: no WordPress global for "${warning.id ?? warning.message}"`);
        }
        warn(warning);
      },
    },
  },
});
