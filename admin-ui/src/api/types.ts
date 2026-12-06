// Shapes mirror the plugin REST `zp-security/v1` (implementation plan §7): the
// framework auto-generates /state's modules+settings+license; the plugin injects
// lockouts / events / scan / summary via the `zp-security_state` filter.
// Presentation metadata (labels, icons, help) lives in the catalog + components.

/** One module's runtime state, from Registry::describe(). */
export interface ModuleMeta {
  id: string;
  enabled: boolean;
  default: boolean;
  /** Module is a Pro (licensed) feature; hooks are not wired without entitlement. */
  pro?: boolean;
  /**
   * Pro module on an unentitled install (Registry::isLocked()): dormant, its
   * routes 404, its stored `enabled` untouched. Read from the server — never
   * recomputed from `pro && !license.pro` on the client.
   */
  locked?: boolean;
  /**
   * Why the module is *held* — something in the environment forbids it right
   * now. Non-empty = not wired, the toggle answers 409 `zpdock_module_blocked`;
   * `enabled` still says what the user asked. Absent reads as `[]`.
   */
  blocked?: ModuleBlocker[];
}

/** One row of `blocked` — `reason` is one plain-text sentence, label included. */
export interface ModuleBlocker {
  id: string;
  label: string;
  reason: string;
}

/** moduleId -> (fieldKey -> value). Already coerced by the schema. */
export type SettingsMap = Record<string, Record<string, unknown>>;

// ---- login guard: lockouts ----

export interface Lockout {
  id: number;
  /** Client IP, already normalised server-side. */
  ip: string;
  /** The username the attempts targeted, or '' for IP-only. */
  username: string;
  fail_count: number;
  /** Unix seconds until the lockout lifts, or null if the window is just counting. */
  lockout_until: number | null;
  last_fail_at: number;
}

// ---- activity log ----

/** 0 info · 1 notice · 2 warning · 3 critical — drives the badge colour. */
export type Severity = 0 | 1 | 2 | 3;

export interface SecurityEvent {
  id: number;
  /** Unix seconds. */
  ts: number;
  /** Stable event type, e.g. 'login.failed', 'plugin.activated'. */
  type: string;
  severity: Severity;
  user_id: number | null;
  username: string;
  ip: string;
  /** The thing acted on (plugin slug, setting key, target user), or ''. */
  object: string;
  /** Extra detail; always carries `origin` (web | rest | cron | cli | xmlrpc). Never secrets. */
  meta?: (Record<string, unknown> & { origin?: string }) | null;
}

/** GET /events — paginated + filtered slice of the activity log. */
export interface EventsPage {
  events: SecurityEvent[];
  total: number;
  page: number;
  per_page: number;
}

export interface EventsQuery {
  type?: string;
  /** Exact username. */
  user?: string;
  /** An address (exact) or the start of one (prefix) — never a wildcard. */
  ip?: string;
  /** Minimum severity, 0–3. */
  severity?: Severity;
  /** Unix seconds; the server clamps `from` to the tier's window. */
  from?: number;
  to?: number;
  page?: number;
  per_page?: number;
}

/**
 * /state.activity — the Activity screen's banners, the Retention field and the
 * export button read this (features/activity-log.md "REST").
 */
export interface ActivityState {
  /** Rows at the last prune (the pruner's status), or null before the first one. */
  rows: number | null;
  last_prune_at: number | null;
  /** The stored setting (14–90) — what the Retention field shows. */
  retention_days: number;
  /** What /events, the export and the pruner use: retention_days, in every build. */
  window_days: number;
  cap: number;
  /** false = the events table was missing on this read (re-created for the next one). */
  table_ok: boolean;
  module_on: boolean;
  /** CSV export available (Pro). */
  export: boolean;
}

// ---- integrity scan ----

/**
 * The scanner is not in this release (`honest-shells`, 2026-10-29): GET /scan
 * and /state.scan answer exactly this — no findings, no last run, no job — and
 * POST /scan refuses with 501. The richer shape arrives with `integrity-scan`
 * (docs/features/integrity-scan.md "REST").
 */
export interface ScanState {
  available: false;
  status: 'unavailable';
  /** One sentence, shown as is. */
  reason: string;
}

// ---- license / entitlement (framework License block, no secrets) ----

export interface LicenseState {
  pro: boolean;
  /** 'active' | 'expired' | 'revoked' | 'invalid' | 'free' | 'unknown'. */
  status: string;
  reason: string | null;
  expiresAt: number | null;
  inGrace: boolean;
  nextCheckAt: number | null;
  licensed: boolean;
  keyMasked: string;
  /** Where to renew, when the server sent one with an expiry/suspension verdict. */
  renewUrl?: string;
  /** Last non-verdict failure (rate limit, gateway down): the check could not be
   *  completed — it never means the license is bad. */
  lastError?: string;
  domain: string;
  /** Framework 0.5.0: may the current user change the licence (activate, check,
   *  deactivate)? The `zpdock_framework/license_capability` filter decides; absent
   *  from an older framework copy, which means yes. False → the card shows
   *  "Licence managed by the site owner" instead of its controls. */
  canManage?: boolean;
}

// ---- ip-rules (Pro, whole module — features/ip-rules.md "REST") ----

export type IpRuleAction = 'allow' | 'deny';

/** One list entry, as GET /ip-rules returns it. */
export interface IpRule {
  /** 8 hex chars — what DELETE /ip-rules/{id} names. */
  id: string;
  /** Canonical: plain addresses as /32 or /128, ranges with host bits zeroed. */
  cidr: string;
  action: IpRuleAction;
  note: string;
  /** Unix seconds, or null for a permanent entry. */
  expires_at: number | null;
  added_by: number;
  added_at: number;
  source: 'manual' | 'lockout';
  /** From the enforcer's hits option (15-minute resolution), or null. */
  last_hit_at: number | null;
  /** Present when the compiler skips the entry (a hand-edited option). */
  invalid?: boolean;
}

/** GET /ip-rules */
export interface IpRulesList {
  rules: IpRule[];
  count: number;
  cap: number;
  /** The caller's address as the plugin resolves it ('' when unparseable). */
  client_ip: string;
  trust_proxy: boolean;
  /** A forwarding header arrived while trust_proxy is off. */
  proxy_warning: boolean;
}

/** POST /ip-rules body. `expires_in` is seconds; omitted = permanent. */
export interface IpRuleInput {
  cidr: string;
  action: IpRuleAction;
  note?: string;
  expires_in?: number;
  confirm_self?: boolean;
}

/** GET /ip-rules/check?ip= */
export interface IpRuleCheck {
  ip: string;
  verdict: 'allow' | 'deny' | 'none';
  matched: IpRule | null;
  /** True exactly when verdict is deny: a logged-in administrator still gets in. */
  admin_exempt: boolean;
}

/**
 * /state.ip_rules — injected by Rest\Controller unconditionally, so the locked
 * tab can say how many rules are kept while the module is dormant.
 */
export interface IpRulesState {
  count: number;
  deny_count: number;
  allow_count: number;
  /** `ip.blocked` rows in the last 24 h — 0 while activity-log is off. */
  blocked_24h: number;
}

// ---- overview summary (cheap counters for the stat cards) ----

export interface SecuritySummary {
  /** Count of hardening tweaks currently enforced. */
  hardening_active: number;
  hardening_total: number;
  /** Active (unexpired) lockouts right now. */
  active_lockouts: number;
  /** Events recorded in the last 24h. */
  events_today: number;
  /** Highest severity seen in the last 24h (drives the tint). */
  events_peak_severity: Severity;
}

/** GET /state payload. */
export interface SecurityState {
  modules: ModuleMeta[];
  settings: SettingsMap;
  lockouts: Lockout[];
  /** Most-recent slice for the Overview + Activity default view. */
  events: SecurityEvent[];
  activity: ActivityState;
  scan: ScanState;
  ip_rules: IpRulesState;
  license: LicenseState;
  summary: SecuritySummary;
  /** Reserved: a fresh `wp_rest` nonce, consumed by http.ts (live refresh). */
  nonce?: string;
}
