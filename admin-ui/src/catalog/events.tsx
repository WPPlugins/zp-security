import { Tag } from 'antd';
import type { Severity } from '../api/types';

// Presentation for activity-log event types + severities. The server emits
// stable machine `type` strings; this maps them to human labels for the table
// and the type filter (implementation plan §5).

export const SEVERITY_META: Record<Severity, { label: string; color: string }> = {
  0: { label: 'Info', color: 'default' },
  1: { label: 'Notice', color: 'blue' },
  2: { label: 'Warning', color: 'orange' },
  3: { label: 'Critical', color: 'red' },
};

export function SeverityTag({ severity }: { severity: Severity }) {
  const m = SEVERITY_META[severity] ?? SEVERITY_META[0];
  return <Tag color={m.color}>{m.label}</Tag>;
}

/** Human label for a machine event type; falls back to the raw string. */
const TYPE_LABELS: Record<string, string> = {
  'login.success': 'Login',
  'login.failed': 'Failed login',
  'login.logout': 'Logout',
  'login.lockout': 'Login lockout',
  'login.release': 'Lockout cleared',
  'user.created': 'User created',
  'user.deleted': 'User deleted',
  'user.role_changed': 'Role changed',
  'user.password_reset': 'Password reset',
  'user.password_changed': 'Password changed',
  'plugin.activated': 'Plugin activated',
  'plugin.deactivated': 'Plugin deactivated',
  'plugin.installed': 'Plugin installed',
  'plugin.updated': 'Plugin updated',
  'plugin.deleted': 'Plugin deleted',
  'theme.switched': 'Theme switched',
  'theme.installed': 'Theme installed',
  'theme.updated': 'Theme updated',
  'theme.deleted': 'Theme deleted',
  'core.updated': 'Core updated',
  'rest.write': 'REST write (credentials)',
  'settings.changed': 'Settings changed',
  'post.published': 'Post published',
  'post.trashed': 'Post trashed',
  'ip.blocked': 'IP denied',
  'rules.changed': 'IP rules changed',
};

export function eventLabel(type: string): string {
  return TYPE_LABELS[type] ?? type;
}

/** Options for the minimum-severity Select. */
export const SEVERITY_OPTIONS = ([0, 1, 2, 3] as Severity[]).map((value) => ({
  value,
  label: value === 0 ? 'All severities' : `${SEVERITY_META[value].label} and above`,
}));

/** Options for the type filter Select. */
export const TYPE_OPTIONS = Object.entries(TYPE_LABELS).map(([value, label]) => ({
  value,
  label,
}));
