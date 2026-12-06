import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';

// The ZP Dock landing (suite storefront). No REST, no antd — it renders from the
// `window.zpDock` bootstrap the framework inlines. The framework serves this
// bundle by inlining it straight from disk (it has no public URL), so:
//   - emit predictable file names (admin-ui.js / admin-ui.css), and
//   - inline every imported asset (the app logos) into the bundle so there are
//     no loose files with URLs that would never resolve.
//
// React is WordPress's, not ours (react-externals, D2 — docs/build/react-externals.md):
// every `react` / `react-dom` specifier stays external and resolves to a core global;
// the bundle is a classic IIFE that Dock::bootAssets() enqueues behind the core
// `react`, `react-dom`, `react-jsx-runtime` and `wp-element` handles. `createRoot`
// comes from `wp.element` (WordPress's public API since 6.2). Any other react-dom
// subpath has no global and fails the build. `npm run dev` is unaffected.
const REACT_GLOBALS: Record<string, string> = {
  react: 'React',
  'react-dom': 'ReactDOM',
  'react/jsx-runtime': 'ReactJSXRuntime',
  'react-dom/client': 'wp.element',
};

export default defineConfig({
  plugins: [react()],
  server: {
    port: Number(process.env.PORT) || 5180,
  },
  build: {
    outDir: '../assets/admin-ui',
    emptyOutDir: true,
    assetsInlineLimit: 100 * 1024,
    modulePreload: false,
    // An IIFE chunk would otherwise carry its CSS as a runtime <style> injector;
    // one extracted admin-ui.css keeps the file Dock::bootAssets() enqueues.
    cssCodeSplit: false,
    rollupOptions: {
      external: (id) => /^react(-dom)?(\/|$)/.test(id),
      output: {
        format: 'iife',
        globals: REACT_GLOBALS,
        inlineDynamicImports: true,
        entryFileNames: 'admin-ui.js',
        assetFileNames: 'admin-ui.[ext]',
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
