// In WP, the admin page injects this via wp_localize_script():
//   window.zpdockSecurity = { root: rest_url('zp-security/v1'), nonce, version }
// In standalone dev it is undefined and MSW serves the same routes.
import type { SuiteApp } from '../components/SuiteCrossSell';

declare global {
  interface Window {
    zpdockSecurity?: {
      root: string;
      nonce: string;
      version?: string;
      suite?: SuiteApp[];
    };
  }
}

/** REST base. Trailing slash trimmed so callers use `${API_BASE}/state`. */
export const API_BASE = (
  window.zpdockSecurity?.root ?? '/wp-json/zp-security/v1'
).replace(/\/$/, '');

/**
 * A failed REST call, with the WP error body kept. The sentence alone is not
 * enough: `code` is what separates "your session expired" from "you lack the
 * capability", and plugin routes attach structured data a plain Error would
 * throw away.
 */
export class ApiError extends Error {
  readonly status: number;
  readonly code: string;
  readonly body?: unknown;

  constructor(status: number, message: string, body?: any) {
    super(message);
    this.name = 'ApiError';
    this.status = status;
    this.code = body?.code ?? '';
    this.body = body;
  }

  /**
   * The nonce no longer verifies, so the login session behind it is gone —
   * retrying cannot help. This is the one case that still needs a real page
   * reload, because window.zpdockSecurity is only injected at page load.
   */
  get sessionExpired(): boolean {
    return this.status === 403 && this.code === 'rest_cookie_invalid_nonce';
  }
}

export async function request<T>(path: string, init?: RequestInit): Promise<T> {
  const res = await fetch(`${API_BASE}${path}`, {
    ...init,
    headers: {
      'Content-Type': 'application/json',
      ...(window.zpdockSecurity?.nonce ? { 'X-WP-Nonce': window.zpdockSecurity.nonce } : {}),
      ...init?.headers,
    },
  });

  let body: any;
  try {
    body = await res.json();
  } catch {
    /* empty or non-JSON body */
  }

  if (!res.ok) {
    throw new ApiError(
      res.status,
      body?.message ?? `${res.status} ${res.statusText}`,
      body
    );
  }

  // Live refresh: any payload carrying a nonce re-arms the bridge, so a tab
  // that keeps fetching stays authenticated past the nonce lifetime. The
  // framework mints one on every GET /state; the check is deliberately generic
  // so other routes can join without a client change.
  if (typeof body?.nonce === 'string' && window.zpdockSecurity) {
    window.zpdockSecurity.nonce = body.nonce;
  }

  return body as T;
}
