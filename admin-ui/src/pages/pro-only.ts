// The Pro-only screens, behind one barrel (security-wporg; zp-speed's
// pages/pro-only.ts is the reference).
//
// Everything reachable from here leaves the Lite bundle: App.tsx imports this
// module dynamically inside a `__ZP_LITE__` branch, and Rollup removes a
// dynamic import that only appears in a constant-false branch. That is what
// makes the Pro UI *absent* from the wordpress.org zip rather than present and
// locked (wp.org guideline 5).
//
// Access is the ip-rules screen (a whole Pro module, with ProLockCard); Pro is
// the Pro tab (with LicenseCard). Both cards ride along with their page.
//
// Nothing else in the app may import these files statically — a single static
// import anywhere pulls the whole graph back into every build.
export { Access } from './Access';
export { Pro } from './Pro';
