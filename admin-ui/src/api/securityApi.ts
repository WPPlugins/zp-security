import { API_BASE, request } from './http';
import type {
  EventsPage,
  EventsQuery,
  IpRule,
  IpRuleCheck,
  IpRuleInput,
  IpRulesList,
  LicenseState,
  SecurityState,
} from './types';

// Thin wrappers over the plugin REST (implementation plan §7). The framework
// auto-generates /state, /settings, /modules, /license; the rest are plugin-level.

function toQuery(q: EventsQuery): string {
  const p = new URLSearchParams();
  if (q.type) p.set('type', q.type);
  if (q.user) p.set('user', q.user);
  if (q.ip) p.set('ip', q.ip);
  if (q.severity !== undefined) p.set('severity', String(q.severity));
  if (q.from) p.set('from', String(q.from));
  if (q.to) p.set('to', String(q.to));
  if (q.page) p.set('page', String(q.page));
  if (q.per_page) p.set('per_page', String(q.per_page));
  const s = p.toString();
  return s ? `?${s}` : '';
}

/**
 * The CSV export is a navigation, not a fetch, so it authenticates with a
 * `_wpnonce` query param. Built at click time from the nonce held *now* —
 * live refresh rotates it. Works with `?rest_route=` roots too.
 */
export function eventsExportUrl(q: EventsQuery): string {
  const url = new URL(`${API_BASE}/events/export`, window.location.origin);
  const filters = new URLSearchParams(toQuery({ ...q, page: undefined, per_page: undefined }).slice(1));
  filters.forEach((v, k) => url.searchParams.set(k, v));
  if (window.zpdockSecurity?.nonce) url.searchParams.set('_wpnonce', window.zpdockSecurity.nonce);
  return url.toString();
}

export const securityApi = {
  getState: () => request<SecurityState>('/state'),

  /** Turn a module on/off. The framework's /modules route keys on `id`. */
  setModule: (module: string, enabled: boolean) =>
    request<SecurityState>('/modules', {
      method: 'POST',
      body: JSON.stringify({ id: module, enabled }),
    }),

  saveModule: (module: string, values: Record<string, unknown>) =>
    request<SecurityState>('/settings', {
      method: 'POST',
      body: JSON.stringify({ module, values }),
    }),

  // --- login guard ---

  releaseLockout: (id: number) =>
    request<{ ok: boolean }>(`/lockouts/${id}`, { method: 'DELETE' }),

  /** Promote an IP-dimension lockout to a permanent deny and release it (ip-rules). */
  banLockout: (id: number, body: { note?: string; expires_in?: number } = {}) =>
    request<IpRule>(`/lockouts/${id}/ban`, { method: 'POST', body: JSON.stringify(body) }),

  // --- ip-rules (Pro: these routes exist only while the module is live) ---

  ipRules: () => request<IpRulesList>('/ip-rules'),

  addIpRule: (body: IpRuleInput) =>
    request<IpRule>('/ip-rules', { method: 'POST', body: JSON.stringify(body) }),

  deleteIpRule: (id: string) =>
    request<{ ok: boolean }>(`/ip-rules/${id}`, { method: 'DELETE' }),

  checkIp: (ip: string) =>
    request<IpRuleCheck>(`/ip-rules/check?ip=${encodeURIComponent(ip)}`),

  // --- activity log ---

  events: (q: EventsQuery) => request<EventsPage>(`/events${toQuery(q)}`),


  // --- license ---

  activateLicense: (licenseKey: string) =>
    request<LicenseState>('/license', {
      method: 'POST',
      body: JSON.stringify({ licenseKey }),
    }),

  deactivateLicense: (force = false) =>
    request<LicenseState>(`/license${force ? '?force=1' : ''}`, { method: 'DELETE' }),

  /** Re-verify now. The recovery path when cron is broken or a check was held. */
  recheckLicense: () => request<LicenseState>('/license/verify', { method: 'POST' }),
};
