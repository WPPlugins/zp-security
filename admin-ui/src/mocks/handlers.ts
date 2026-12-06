import { http, HttpResponse, delay } from 'msw';
import type { IpRule, IpRuleInput, SecurityEvent, SecurityState } from '../api/types';
import { makeEventLog, makeSeedState } from './seed';

const BASE = '/wp-json/zp-security/v1';

// Mutable in-memory state so POSTs actually change GET /state.
const state: SecurityState = makeSeedState();

// Mirrors the server (Log\Pruner): one window, the retention setting, in every build.
function syncActivity() {
  const retention = Math.max(14, Math.min(90, Number(state.settings['activity-log']?.retention_days ?? 90)));
  state.activity = {
    ...state.activity,
    retention_days: retention,
    window_days: retention,
    export: state.license.pro,
    module_on: state.modules.find((m) => m.id === 'activity-log')?.enabled ?? false,
  };
}
// The full activity log lives outside /state (only a recent slice is embedded);
// /events paginates + filters over this.
let eventLog: SecurityEvent[] = makeEventLog();

const STORE_KEY = 'zp-security-mock';
function persist() {
  try {
    localStorage.setItem(STORE_KEY, JSON.stringify(state));
  } catch {
    /* storage unavailable */
  }
}
try {
  const saved = localStorage.getItem(STORE_KEY);
  if (saved) Object.assign(state, JSON.parse(saved) as SecurityState);
} catch {
  /* ignore corrupt cache */
}

function prependEvent(e: Omit<SecurityEvent, 'id' | 'ts' | 'user_id'>) {
  const ev: SecurityEvent = {
    id: (eventLog[0]?.id ?? 0) + 1,
    ts: Math.floor(Date.now() / 1000),
    user_id: e.username ? 2 : null,
    meta: { origin: e.username ? 'web' : 'cron' },
    ...e,
  };
  eventLog = [ev, ...eventLog];
  state.events = eventLog.slice(0, 20);
  state.summary.events_today += 1;
}

// Mirror the server: the hardening stat counts checked tweaks, 0 when the
// module itself is off.
function syncSummary() {
  const tweaks = (state.settings.hardening ?? {}) as Record<string, unknown>;
  const moduleOn = state.modules.find((m) => m.id === 'hardening')?.enabled ?? false;
  state.summary.hardening_total = Object.keys(tweaks).length;
  state.summary.hardening_active = moduleOn
    ? Object.values(tweaks).filter(Boolean).length
    : 0;
}

// ---- ip-rules (mirrors Rules\Store / Rules\Routes closely enough for the UI) ----

const MOCK_CLIENT_IP = '203.0.113.9';
const NOW = Math.floor(Date.now() / 1000);
let ipRules: IpRule[] = [
  { id: 'a1b2c3d4', cidr: '185.220.101.0/24', action: 'deny', note: 'tor exit range', expires_at: null, added_by: 1, added_at: NOW - 3 * 86400, source: 'manual', last_hit_at: NOW - 1800 },
  { id: 'e5f6a7b8', cidr: '198.51.100.0/24', action: 'allow', note: 'office', expires_at: null, added_by: 1, added_at: NOW - 9 * 86400, source: 'manual', last_hit_at: null },
];

/** Locked = Pro module on an unlicensed site — what Registry::isLocked() answers. */
function syncIpRules() {
  const m = state.modules.find((x) => x.id === 'ip-rules');
  if (m) m.locked = !!m.pro && !state.license.pro;
  const deny = ipRules.filter((r) => r.action === 'deny').length;
  state.ip_rules = {
    count: ipRules.length,
    deny_count: deny,
    allow_count: ipRules.length - deny,
    blocked_24h: state.ip_rules?.blocked_24h ?? 0,
  };
}

/** A dormant module has no routes: 404 rest_no_route, as on the server. */
function ipRulesLive(): boolean {
  const m = state.modules.find((x) => x.id === 'ip-rules');
  return !!m && m.enabled && !m.locked;
}

function noRoute() {
  return HttpResponse.json(
    { code: 'rest_no_route', message: 'No route was found matching the URL and request method.', data: { status: 404 } },
    { status: 404 },
  );
}

function wpError(status: number, code: string, message: string, data: Record<string, unknown> = {}) {
  return HttpResponse.json({ code, message, data: { status, ...data } }, { status });
}

function v4(ip: string): number[] | null {
  const p = ip.trim().split('.');
  if (p.length !== 4 || p.some((x) => !/^[0-9]{1,3}$/.test(x) || Number(x) > 255)) return null;
  return p.map(Number);
}

/** IPv4-only canonicaliser for the mock (the server does both families). */
function canonical(input: string): string {
  const [addr, bitsRaw] = input.trim().split('/');
  const a = v4(addr);
  if (!a) return '';
  const bits = bitsRaw === undefined ? 32 : /^[0-9]{1,2}$/.test(bitsRaw) ? Number(bitsRaw) : -1;
  if (bits < 0 || bits > 32) return '';
  const mask = bits === 0 ? 0 : (~0 << (32 - bits)) >>> 0;
  const n = ((((a[0] << 24) | (a[1] << 16) | (a[2] << 8) | a[3]) >>> 0) & mask) >>> 0;
  return `${n >>> 24}.${(n >>> 16) & 255}.${(n >>> 8) & 255}.${n & 255}/${bits}`;
}

/** Does the canonical $cidr cover the address $ip? */
function covers(cidr: string, ip: string): boolean {
  return canonical(`${ip}/${cidr.split('/')[1]}`) === cidr;
}

function newRuleId(): string {
  return Math.floor(Math.random() * 0xffffffff).toString(16).padStart(8, '0');
}

let nonceSeq = 0;

export const handlers = [
  http.get(`${BASE}/state`, async () => {
    await delay(120);
    syncSummary();
    syncActivity();
    syncIpRules();
    // The framework mints a fresh nonce on every GET /state; mirror that so
    // the client's rotation path actually runs in standalone dev.
    return HttpResponse.json({ ...state, nonce: `mock-nonce-${++nonceSeq}` });
  }),

  // ---- modules on/off ----
  http.post(`${BASE}/modules`, async ({ request }) => {
    const { id, enabled } = (await request.json()) as {
      id: string;
      enabled: boolean;
    };
    await delay(160);
    const m = state.modules.find((x) => x.id === id);
    // A held module refuses to turn on, as the framework's /modules does.
    if (m && enabled && (m.blocked?.length ?? 0) > 0) {
      return HttpResponse.json(
        { code: 'zpdock_module_blocked', message: m.blocked![0].reason, data: { status: 409, blocked: m.blocked } },
        { status: 409 },
      );
    }
    if (m) m.enabled = enabled;
    prependEvent({
      type: 'settings.changed',
      severity: 1,
      username: 'you',
      ip: '203.0.113.9',
      object: `${id} ${enabled ? 'enabled' : 'disabled'}`,
    });
    persist();
    return HttpResponse.json(state);
  }),

  // ---- module settings ----
  http.post(`${BASE}/settings`, async ({ request }) => {
    const { module, values } = (await request.json()) as {
      module: string;
      values: Record<string, unknown>;
    };
    await delay(180);
    // Modules that declare no settings are unknown to the settings REST.
    if (module === '2fa' || module === 'integrity-scan') {
      return HttpResponse.json(
        { code: 'zpdock_unknown_module', message: 'Unknown module.', data: { status: 404 } },
        { status: 404 },
      );
    }
    state.settings[module] = { ...state.settings[module], ...values };

    // Custom login URL: saving a slug starts the email-confirm arming flow.
    if (module === 'login-url') {
      const slug = String(values.slug ?? '').trim();
      state.settings['login-url'] = {
        slug,
        pending: slug.length >= 3,
        armed: false,
      };
    }
    prependEvent({
      type: 'settings.changed',
      severity: 1,
      username: 'you',
      ip: '203.0.113.9',
      object: module,
    });
    persist();
    return HttpResponse.json(state);
  }),

  // ---- lockouts ----
  http.delete(`${BASE}/lockouts/:id`, async ({ params }) => {
    await delay(140);
    const id = Number(params.id);
    state.lockouts = state.lockouts.filter((l) => l.id !== id);
    state.summary.active_lockouts = state.lockouts.length;
    prependEvent({
      type: 'login.release',
      severity: 1,
      username: 'you',
      ip: '203.0.113.9',
      object: `lockout #${id}`,
    });
    persist();
    return HttpResponse.json({ ok: true });
  }),

  // ip-rules owns this route: absent while that module is dormant.
  http.post(`${BASE}/lockouts/:id/ban`, async ({ params }) => {
    if (!ipRulesLive()) return noRoute();
    await delay(160);
    const id = Number(params.id);
    const row = state.lockouts.find((l) => l.id === id);
    if (!row) return wpError(404, 'zpdock_ip_rules_not_found', 'That lockout no longer exists.');
    const cidr = canonical(row.ip);
    if (!cidr || row.username !== '') {
      return wpError(400, 'zpdock_ip_rules_invalid', 'Only an IP lockout can be banned — this one is keyed on a username.');
    }
    if (covers(cidr, MOCK_CLIENT_IP)) {
      return wpError(409, 'zpdock_ip_rules_self_deny', `${MOCK_CLIENT_IP} is the address you are using right now — denying it would lock you out.`, { client_ip: MOCK_CLIENT_IP, confirmable: false });
    }
    if (ipRules.some((r) => r.cidr === cidr && r.action === 'deny')) {
      return wpError(409, 'zpdock_ip_rules_duplicate', `${cidr} is already on the list as "deny".`);
    }
    const rule: IpRule = {
      id: newRuleId(), cidr, action: 'deny', note: '', expires_at: null, added_by: 1,
      added_at: Math.floor(Date.now() / 1000), source: 'lockout', last_hit_at: null,
    };
    ipRules = [...ipRules, rule];
    state.lockouts = state.lockouts.filter((l) => l.id !== id);
    state.summary.active_lockouts = state.lockouts.length;
    prependEvent({ type: 'rules.changed', severity: 1, username: 'you', ip: MOCK_CLIENT_IP, object: `deny ${cidr} added` });
    persist();
    return HttpResponse.json(rule, { status: 201 });
  }),

  // ---- ip-rules (Pro) ----
  http.get(`${BASE}/ip-rules`, async () => {
    if (!ipRulesLive()) return noRoute();
    await delay(120);
    return HttpResponse.json({
      rules: ipRules,
      count: ipRules.length,
      cap: 500,
      client_ip: MOCK_CLIENT_IP,
      trust_proxy: Boolean(state.settings['login-guard']?.trust_proxy),
      proxy_warning: false,
    });
  }),

  http.get(`${BASE}/ip-rules/check`, async ({ request }) => {
    if (!ipRulesLive()) return noRoute();
    await delay(100);
    const ip = (new URL(request.url).searchParams.get('ip') ?? '').trim();
    if (!v4(ip)) return wpError(400, 'zpdock_ip_rules_invalid', 'Enter one IP address (not a range) to check.');
    const allow = ipRules.find((r) => r.action === 'allow' && covers(r.cidr, ip));
    const deny = ipRules.find((r) => r.action === 'deny' && covers(r.cidr, ip));
    const verdict = allow ? 'allow' : deny ? 'deny' : 'none';
    return HttpResponse.json({ ip, verdict, matched: allow ?? deny ?? null, admin_exempt: verdict === 'deny' });
  }),

  http.post(`${BASE}/ip-rules`, async ({ request }) => {
    if (!ipRulesLive()) return noRoute();
    await delay(160);
    const body = (await request.json()) as IpRuleInput;
    const cidr = canonical(String(body.cidr ?? ''));
    if (!cidr || (body.action !== 'allow' && body.action !== 'deny')) {
      return wpError(400, 'zpdock_ip_rules_invalid', 'Enter an IP address or a CIDR range (e.g. 203.0.113.7 or 203.0.113.0/24).');
    }
    if (body.action === 'deny' && covers(cidr, MOCK_CLIENT_IP)) {
      if (cidr.endsWith('/32')) {
        return wpError(409, 'zpdock_ip_rules_self_deny', `${MOCK_CLIENT_IP} is the address you are using right now — denying it would lock you out.`, { client_ip: MOCK_CLIENT_IP, confirmable: false });
      }
      if (!body.confirm_self) {
        return wpError(409, 'zpdock_ip_rules_self_deny', `${cidr} covers your current address ${MOCK_CLIENT_IP}.`, { client_ip: MOCK_CLIENT_IP, confirmable: true });
      }
    }
    if (ipRules.some((r) => r.cidr === cidr && r.action === body.action)) {
      return wpError(409, 'zpdock_ip_rules_duplicate', `${cidr} is already on the list as "${body.action}".`);
    }
    if (ipRules.length >= 500) return wpError(409, 'zpdock_ip_rules_cap', 'The list holds at most 500 entries.');
    const now = Math.floor(Date.now() / 1000);
    const rule: IpRule = {
      id: newRuleId(),
      cidr,
      action: body.action,
      note: (body.note ?? '').slice(0, 190),
      expires_at: body.expires_in ? now + body.expires_in : null,
      added_by: 1,
      added_at: now,
      source: 'manual',
      last_hit_at: null,
    };
    ipRules = [...ipRules, rule];
    prependEvent({ type: 'rules.changed', severity: 1, username: 'you', ip: MOCK_CLIENT_IP, object: `${rule.action} ${cidr} added` });
    persist();
    return HttpResponse.json(rule, { status: 201 });
  }),

  http.delete(`${BASE}/ip-rules/:id`, async ({ params }) => {
    if (!ipRulesLive()) return noRoute();
    await delay(120);
    const gone = ipRules.find((r) => r.id === params.id);
    if (!gone) return HttpResponse.json({ ok: false });
    ipRules = ipRules.filter((r) => r.id !== params.id);
    prependEvent({ type: 'rules.changed', severity: 1, username: 'you', ip: MOCK_CLIENT_IP, object: `${gone.action} ${gone.cidr} removed` });
    persist();
    return HttpResponse.json({ ok: true });
  }),

  // ---- activity log (paginated + filtered, windowed like the server) ----
  http.get(`${BASE}/events`, async ({ request }) => {
    await delay(150);
    const url = new URL(request.url);
    const type = url.searchParams.get('type');
    const user = url.searchParams.get('user');
    const ip = url.searchParams.get('ip');
    const severity = url.searchParams.get('severity');
    const from = Number(url.searchParams.get('from') ?? 0);
    const to = Number(url.searchParams.get('to') ?? 0);
    const page = Number(url.searchParams.get('page') ?? '1');
    const perPage = Number(url.searchParams.get('per_page') ?? '20');

    if (ip && /^[%*_]/.test(ip)) {
      return HttpResponse.json(
        { code: 'rest_invalid_param', message: 'The IP filter is an address or the start of one — no wildcards.' },
        { status: 400 },
      );
    }
    syncActivity();
    const windowFrom = Math.floor(Date.now() / 1000) - state.activity.window_days * 86400;
    let filtered = eventLog.filter((e) => e.ts >= Math.max(windowFrom, from));
    if (to) filtered = filtered.filter((e) => e.ts <= to);
    if (type) filtered = filtered.filter((e) => e.type === type);
    if (user) filtered = filtered.filter((e) => e.username === user);
    if (ip) filtered = filtered.filter((e) => e.ip.startsWith(ip)); // prefix, as the server
    if (severity) filtered = filtered.filter((e) => e.severity >= Number(severity));

    const total = filtered.length;
    const start = (page - 1) * perPage;
    return HttpResponse.json({
      events: filtered.slice(start, start + perPage),
      total,
      page,
      per_page: perPage,
    });
  }),

  // The export is a navigation; on Free the server answers the JSON 403.
  http.get(`${BASE}/events/export`, async () => {
    if (!state.license.pro) {
      return HttpResponse.json(
        { code: 'zpdock_pro_required', message: 'CSV export is a Pro feature.', data: { status: 403 } },
        { status: 403 },
      );
    }
    const header = 'id,time_utc,type,severity,user_id,username,ip,object,meta';
    const rows = eventLog.map((e) =>
      [e.id, new Date(e.ts * 1000).toISOString(), e.type, e.severity, e.user_id ?? '', e.username, e.ip, e.object, JSON.stringify(e.meta ?? {})]
        .map((c) => `"${String(c).replace(/"/g, '""')}"`)
        .join(','),
    );
    return new HttpResponse('\uFEFF' + [header, ...rows].join('\n'), {
      headers: { 'Content-Type': 'text/csv; charset=utf-8' },
    });
  }),

  // ---- integrity scan: not in this release — GET answers the shape, POST refuses ----
  http.post(`${BASE}/scan`, async () => {
    await delay(100);
    return HttpResponse.json(
      { code: 'zpdock_not_in_release', message: state.scan.reason, data: { status: 501 } },
      { status: 501 },
    );
  }),

  http.get(`${BASE}/scan`, async () => {
    await delay(100);
    return HttpResponse.json(state.scan);
  }),

  // ---- license (framework block) ----
  http.post(`${BASE}/license`, async ({ request }) => {
    const { licenseKey } = (await request.json()) as { licenseKey: string };
    await delay(400);
    const ok = /^LIC1-[0-9A-Z]{4,}-.+/i.test(licenseKey.trim());
    state.license = {
      ...state.license,
      pro: ok,
      status: ok ? 'active' : 'invalid',
      reason: ok ? null : 'invalid_key',
      licensed: ok,
      keyMasked: ok ? 'LIC1-K7PD4M9Q2XWA-••••' : '',
      domain: ok ? 'example.com' : '',
      expiresAt: ok ? Math.floor(Date.now() / 1000) + 365 * 86400 : null,
    };
    persist();
    return HttpResponse.json(state.license);
  }),

  http.post(`${BASE}/license/verify`, async () => {
    await delay(400);
    return HttpResponse.json(state.license);
  }),

  http.delete(`${BASE}/license`, async () => {
    await delay(300);
    state.license = {
      ...state.license,
      pro: false,
      status: 'free',
      reason: null,
      licensed: false,
      keyMasked: '',
      domain: '',
      expiresAt: null,
    };
    persist();
    return HttpResponse.json(state.license);
  }),
];
