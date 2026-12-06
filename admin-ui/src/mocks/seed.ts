import type { SecurityEvent, SecurityState, Severity } from '../api/types';

const now = Math.floor(Date.now() / 1000);

// A larger synthetic activity log the /events handler paginates + filters over.
// The most-recent slice is also embedded in /state.events for the Overview.
const EVENT_TEMPLATES: Array<{
  type: string;
  severity: Severity;
  username: string;
  ip: string;
  object: string;
}> = [
  { type: 'login.failed', severity: 1, username: 'admin', ip: '185.220.101.4', object: '' },
  { type: 'login.lockout', severity: 3, username: 'admin', ip: '185.220.101.4', object: '5 failed attempts' },
  { type: 'login.success', severity: 0, username: 'jane', ip: '203.0.113.9', object: '' },
  { type: 'plugin.activated', severity: 1, username: 'jane', ip: '203.0.113.9', object: 'woocommerce' },
  { type: 'plugin.updated', severity: 1, username: '', ip: '', object: 'akismet 5.3.1' },
  { type: 'rest.write', severity: 0, username: '', ip: '198.51.100.23', object: 'POST /zp-commerce/v1/sync/products' },
  { type: 'settings.changed', severity: 1, username: 'jane', ip: '203.0.113.9', object: 'login-guard' },
  { type: 'login.failed', severity: 1, username: 'administrator', ip: '45.155.205.20', object: '' },
  { type: 'user.role_changed', severity: 2, username: 'jane', ip: '203.0.113.9', object: 'bob → editor' },
  { type: 'theme.switched', severity: 1, username: 'jane', ip: '203.0.113.9', object: 'storefront' },
  { type: 'login.logout', severity: 0, username: 'jane', ip: '203.0.113.9', object: '' },
  { type: 'user.created', severity: 2, username: 'jane', ip: '203.0.113.9', object: 'newauthor' },
  { type: 'plugin.deactivated', severity: 1, username: 'jane', ip: '203.0.113.9', object: 'hello-dolly' },
  { type: 'login.failed', severity: 1, username: 'test', ip: '89.248.165.74', object: '' },
  { type: 'core.updated', severity: 1, username: '', ip: '', object: '6.5.2' },
  { type: 'login.release', severity: 1, username: 'jane', ip: '203.0.113.9', object: 'lockout #12' },
];

export function makeEventLog(count = 140): SecurityEvent[] {
  const events: SecurityEvent[] = [];
  for (let i = 0; i < count; i++) {
    const t = EVENT_TEMPLATES[i % EVENT_TEMPLATES.length];
    events.push({
      id: count - i,
      ts: now - i * 1800 - Math.floor(Math.random() * 900),
      type: t.type,
      severity: t.severity,
      user_id: t.username ? 2 : null,
      username: t.username,
      ip: t.ip,
      object: t.object,
      meta: {
        origin: t.type === 'rest.write' ? 'rest' : t.username ? 'web' : 'cron',
        ...(t.type === 'login.failed' ? { reason: 'incorrect_password' } : {}),
        ...(t.type === 'rest.write' ? { status: 200, auth: 'bearer' } : {}),
        ...(t.type === 'login.release' ? { via: 'admin' } : {}),
      },
    });
  }
  return events;
}

export function makeSeedState(): SecurityState {
  const events = makeEventLog();
  const eventsToday = events.filter((e) => e.ts > now - 86400).length;

  return {
    modules: [
      { id: 'hardening', enabled: true, default: true, pro: false, locked: false, blocked: [] },
      { id: 'headers', enabled: true, default: true, pro: false, locked: false, blocked: [] },
      { id: 'login-guard', enabled: true, default: true, pro: false, locked: false, blocked: [] },
      { id: 'login-url', enabled: false, default: false, pro: false, locked: false, blocked: [] },
      // Held by the server until each feature ships (`honest-shells`).
      { id: '2fa', enabled: false, default: false, pro: false, locked: false, blocked: [{ id: 'not-in-this-release', label: 'Not in this release', reason: 'Two-factor authentication is not in this release of ZP Security. It will be free when it ships.' }] },
      { id: 'activity-log', enabled: true, default: true, pro: false, locked: false, blocked: [] },
      { id: 'integrity-scan', enabled: false, default: false, pro: false, locked: false, blocked: [{ id: 'not-in-this-release', label: 'Not in this release', reason: 'The file integrity scanner is not in this release of ZP Security.' }] },
      // Whole-module Pro: locked on the Free seed, enabled by default (dormant until licensed).
      { id: 'ip-rules', enabled: true, default: true, pro: true, locked: true, blocked: [] },
    ],
    settings: {
      hardening: {
        disable_file_editor: true,
        disable_xmlrpc: true,
        hide_wp_version: true,
        stop_user_enumeration: true,
        block_php_uploads: true,
        disable_app_passwords: false,
      },
      headers: { hsts: false },
      'login-guard': {
        max_attempts: 5,
        window_minutes: 15,
        lockout_minutes: 20,
        trust_proxy: false,
        whitelist: [],
        trusted_proxies: [],
      },
      'login-url': { slug: '', armed: false, pending: false },
      // 2fa and integrity-scan declare no settings (`honest-shells`).
      '2fa': {},
      'integrity-scan': {},
      'activity-log': { retention_days: 90, log_posts: false, anonymize_ip: false },
      'ip-rules': { log_blocks: true },
    },
    lockouts: [
      {
        id: 1,
        ip: '185.220.101.4',
        username: 'admin',
        fail_count: 5,
        lockout_until: now + 900,
        last_fail_at: now - 300,
      },
      {
        id: 2,
        ip: '45.155.205.20',
        username: 'administrator',
        fail_count: 8,
        lockout_until: now + 3200,
        last_fail_at: now - 120,
      },
    ],
    events: events.slice(0, 20),
    activity: {
      rows: events.length,
      last_prune_at: now - 5 * 3600,
      retention_days: 90,
      window_days: 90,
      cap: 100000,
      table_ok: true,
      module_on: true,
      export: false,
    },
    // What GET /scan answers while the scanner is not in this release.
    scan: {
      available: false,
      status: 'unavailable',
      reason: 'The file integrity scanner is not in this release of ZP Security.',
    },
    // Two rules kept from an earlier license — what the locked Access tab counts.
    ip_rules: { count: 2, deny_count: 1, allow_count: 1, blocked_24h: 0 },
    license: {
      pro: false,
      status: 'free',
      reason: null,
      expiresAt: null,
      inGrace: false,
      nextCheckAt: null,
      licensed: false,
      keyMasked: '',
      domain: '',
      // Framework 0.5.0: may this user change the licence? Set false to see the
      // card's "Licence managed by the site owner" line (handlers keep it).
      canManage: true,
    },
    summary: {
      hardening_active: 6,
      hardening_total: 6,
      active_lockouts: 2,
      events_today: eventsToday,
      events_peak_severity: 3,
    },
  };
}
