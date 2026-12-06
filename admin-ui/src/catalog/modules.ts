import type { ReactNode } from 'react';
import {
  AuditOutlined,
  BugOutlined,
  LockOutlined,
  SafetyCertificateOutlined,
  SafetyOutlined,
  ScanOutlined,
  StopOutlined,
  UserSwitchOutlined,
} from '@ant-design/icons';
import { createElement } from 'react';

// Presentation metadata for each framework module. The runtime enabled/default
// flags come from GET /state.modules; this is only labels/help/grouping so the
// Overview can render toggles generically (implementation plan §2, §8).

export type ModuleGroup = 'hardening' | 'login' | 'access' | 'monitoring';

export interface ModuleInfo {
  id: string;
  title: string;
  desc: string;
  group: ModuleGroup;
  icon: ReactNode;
  /** Deep-link to the tab that configures this module, when it has settings. */
  configTab?: 'login' | 'access' | 'scanner' | 'activity';
  /**
   * In-place Pro features of this (Free) module that are BUILT — one line each,
   * listed on the Pro tab while the module is in the build. Add a line in the
   * slice that ships the gated branch, never before (licensing-gates: a buyer
   * must not read a promise the zip cannot keep). Whole-module Pro features
   * need no entry here: `/state.modules[].pro` lists them.
   */
  proFeatures?: string[];
}

export const GROUP_LABELS: Record<ModuleGroup, string> = {
  hardening: 'Hardening',
  login: 'Login protection',
  access: 'Access',
  monitoring: 'Monitoring',
};

export const MODULES: ModuleInfo[] = [
  {
    id: 'hardening',
    title: 'Hardening pack',
    desc: 'Disable the file editor & XML-RPC, hide the WP version, block PHP in uploads, stop user enumeration.',
    group: 'hardening',
    icon: createElement(SafetyOutlined),
  },
  {
    id: 'headers',
    title: 'Security headers',
    desc: 'Send safe response headers (nosniff, frame options, referrer policy) on the front-end and login.',
    group: 'hardening',
    icon: createElement(SafetyCertificateOutlined),
  },
  {
    id: 'login-guard',
    title: 'Limit login attempts',
    desc: 'Rate-limit failed logins by IP and username, with escalating lockouts and unlock-by-email.',
    group: 'login',
    icon: createElement(LockOutlined),
    configTab: 'login',
  },
  {
    id: 'login-url',
    title: 'Custom login URL',
    desc: 'Move wp-login.php to a private path. Confirmed by email before it arms so you can never lock yourself out.',
    group: 'login',
    icon: createElement(UserSwitchOutlined),
    configTab: 'login',
  },
  {
    id: '2fa',
    title: 'Two-factor authentication',
    // Held by the server until `two-factor` ships (`honest-shells`): the row
    // shows the blocker's reason and a disabled switch.
    desc: 'Will add a second step at login.',
    group: 'login',
    icon: createElement(SafetyCertificateOutlined),
    configTab: 'login',
  },
  {
    // Whole-module Pro: /state.modules[].pro lists it, so no proFeatures line.
    id: 'ip-rules',
    title: 'IP allow / deny list',
    desc: 'Always let in or always turn away an address or a range, with optional expiry. Checked on every request.',
    group: 'access',
    icon: createElement(StopOutlined),
    configTab: 'access',
  },
  {
    id: 'activity-log',
    title: 'Activity log',
    desc: 'Record logins, user and plugin/theme changes, and settings edits to a searchable log.',
    group: 'monitoring',
    icon: createElement(AuditOutlined),
    configTab: 'activity',
    proFeatures: ['CSV export'],
  },
  {
    id: 'integrity-scan',
    title: 'File integrity scanner',
    // Held by the server until `integrity-scan` ships (`honest-shells`).
    desc: 'Will compare WordPress core files against the official checksums and report anything altered.',
    group: 'monitoring',
    icon: createElement(ScanOutlined),
    configTab: 'scanner',
  },
];

export const MODULE_ICONS: Record<string, ReactNode> = Object.fromEntries(
  MODULES.map((m) => [m.id, m.icon]),
);

/** Fallback icon for any module id not in the catalog. */
export const DEFAULT_MODULE_ICON = createElement(BugOutlined);

// ---- per-module sub-toggles (boolean settings rendered inline on Overview) --

export interface TweakInfo {
  /** Settings key inside the module (must be a bool in settingsSchema). */
  key: string;
  label: string;
  help: string;
}

/** Keys must match the PHP module settingsSchema (Modules/Hardening.php §3.1). */
export const MODULE_TWEAKS: Record<string, TweakInfo[]> = {
  hardening: [
    {
      key: 'disable_file_editor',
      label: 'Disable the plugin & theme file editor',
      help: 'Attackers with admin access lose the easiest way to run code.',
    },
    {
      key: 'disable_xmlrpc',
      label: 'Disable XML-RPC',
      help: 'Requests to xmlrpc.php get a 403. Turn off only if an app still needs it.',
    },
    {
      key: 'hide_wp_version',
      label: 'Hide the WordPress version',
      help: 'Removed from the generator tag, feeds and core asset URLs.',
    },
    {
      key: 'stop_user_enumeration',
      label: 'Stop user enumeration',
      help: '?author= probes 404 and the REST users list requires login.',
    },
    {
      key: 'block_php_uploads',
      label: 'Block PHP files in uploads',
      help: 'Writes a deny rule to uploads/.htaccess (Apache/LiteSpeed) + web.config (IIS). On nginx, add the rule from the docs manually.',
    },
    {
      key: 'disable_app_passwords',
      label: 'Disable application passwords',
      help: 'Blocks REST authentication via application passwords.',
    },
  ],
  headers: [
    {
      key: 'hsts',
      label: 'HSTS (Strict-Transport-Security)',
      help: 'Only enable when the whole site is permanently HTTPS — browsers remember it for 180 days.',
    },
  ],
};
