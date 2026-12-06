export type AppStatus = 'active' | 'available' | 'soon';

export interface SuiteApp {
  slug: string;
  name: string;
  tagline: string;
  /** Brand hue for the CTA + keyline, e.g. '#0a65f7'. */
  accent: string;
  status: AppStatus;
  /** Admin URL when active, marketing URL otherwise. */
  url: string;
}

/**
 * The non-secret licence state — exactly the `GET <slug>/v1/license` body
 * (`LicenseController::snapshot()`). Field list copied from zp-speed's
 * `admin-ui/src/api/types.ts`. Never carries the key or the token.
 */
export interface LicenseState {
  /** Whether Pro features are unlocked right now. */
  pro: boolean;
  /** 'active' | 'expired' | 'suspended' | 'revoked' | 'invalid' | 'free' | 'unknown'. */
  status: string;
  /** Machine reason on a failure (e.g. 'license_expired'), else null. */
  reason: string | null;
  /** Expiry as unix seconds, or null for lifetime / none. */
  expiresAt: number | null;
  /** Serving Pro from the offline grace window (verify overdue but forgiven). */
  inGrace: boolean;
  /** Next scheduled verify, unix seconds, or null. */
  nextCheckAt: number | null;
  /** A licence key is stored (an activation token exists). */
  licensed: boolean;
  /** Masked key for display, e.g. `LIC1-K7PD4M9Q2XWA-••••`. */
  keyMasked: string;
  /** The activated site domain. */
  domain: string;
  /** Where to renew, when the server sent one. */
  renewUrl?: string;
  /** The last non-verdict failure ('rate_limited', 'unreachable', …), or ''. */
  lastError?: string;
  /**
   * The current user passes the `zpdock_framework/license_capability` capability, so
   * Activate / Check now / Deactivate would not 403. Absent from an older
   * framework copy's responses — read as true there (the old behaviour).
   */
  canManage?: boolean;
}

/**
 * One Licences row: a suite plugin that registered under ZP Dock this request, or
 * one that booted the licence stack without a Dock submenu (`page: false`).
 */
export interface DockLicenseRow {
  slug: string;
  /** The `menu_title` it registered with; for a page-less plugin, its `Plugin Name` header. */
  name: string;
  /** The plugin registered a ZP Dock submenu (slice `licensed-without-page`). */
  page: boolean;
  /** The plugin booted the framework's `License/` stack this request. */
  licensed: boolean;
  edition: 'pro' | 'lite';
  /** The snapshot above; null when `licensed` is false. */
  license: LicenseState | null;
  /**
   * The plugin booted inert this request while the prefix migrator moved its data to
   * the new names (features/prefix-migrator.md). Absent from an older framework.
   */
  updating?: boolean;
}

export interface DockBoot {
  apps: SuiteApp[];
  /** Where the Pro/bundle CTA points (the marketing site). */
  proUrl: string;
  /** Where each row's calls go: `rest_url()` and a `wp_rest` nonce. */
  rest: { root: string; nonce: string };
  licenses: DockLicenseRow[];
}

declare global {
  interface Window {
    zpdockDock?: DockBoot;
  }
}
