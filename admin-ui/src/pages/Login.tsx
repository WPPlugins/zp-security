import { useState } from 'react';
import {
  Alert,
  Button,
  Checkbox,
  Empty,
  Input,
  InputNumber,
  Popconfirm,
  Select,
  Switch,
  Table,
  Tag,
} from 'antd';
import type { ColumnsType } from 'antd/es/table';
import { LockOutlined, SafetyCertificateOutlined, SaveOutlined, StopOutlined, UserSwitchOutlined } from '@ant-design/icons';
import type { Lockout, SecurityState } from '../api/types';
import { useBanLockout, useReleaseLockout, useSaveModule } from '../api/queries';
import { SectionTitle } from '../components/SectionTitle';
import { NotInReleaseCard } from '../components/NotInReleaseCard';

function moduleEnabled(state: SecurityState, id: string): boolean {
  return state.modules.find((m) => m.id === id)?.enabled ?? false;
}

// ---- login-guard ----

/** The keyword the server expands to Cloudflare's bundled ranges (Guard\\Proxies). */
const CLOUDFLARE_KEYWORD = 'cloudflare';

function LoginGuardCard({ state }: { state: SecurityState }) {
  const save = useSaveModule();
  const release = useReleaseLockout();
  const ban = useBanLockout();
  // ip-rules' ban route exists only while that module is live (Pro, on, unheld).
  const ipRules = state.modules.find((m) => m.id === 'ip-rules');
  // Lite has no ip-rules: the constant folds the Ban action out of the bundle.
  const canBan = !__ZP_LITE__ && !!ipRules && ipRules.enabled && !ipRules.locked && (ipRules.blocked?.length ?? 0) === 0;
  const cfg = (state.settings['login-guard'] ?? {}) as {
    max_attempts?: number;
    window_minutes?: number;
    lockout_minutes?: number;
    trust_proxy?: boolean;
    whitelist?: string[];
    trusted_proxies?: string[];
  };

  const storedProxies = cfg.trusted_proxies ?? [];
  const isPreset = (s: string) => s.trim().toLowerCase() === CLOUDFLARE_KEYWORD;

  const [maxAttempts, setMaxAttempts] = useState(cfg.max_attempts ?? 5);
  const [windowMin, setWindowMin] = useState(cfg.window_minutes ?? 15);
  const [lockoutMin, setLockoutMin] = useState(cfg.lockout_minutes ?? 20);
  const [trustProxy, setTrustProxy] = useState(cfg.trust_proxy ?? false);
  const [whitelist, setWhitelist] = useState((cfg.whitelist ?? []).join('\n'));
  const [cloudflare, setCloudflare] = useState(storedProxies.some(isPreset));
  const [proxies, setProxies] = useState<string[]>(storedProxies.filter((s) => !isPreset(s)));

  const submit = () =>
    save.save('login-guard', {
      max_attempts: maxAttempts,
      window_minutes: windowMin,
      lockout_minutes: lockoutMin,
      trust_proxy: trustProxy,
      whitelist: whitelist.split('\n').map((s) => s.trim()).filter(Boolean),
      trusted_proxies: [
        ...(cloudflare ? [CLOUDFLARE_KEYWORD] : []),
        ...proxies.map((s) => s.trim()).filter((s) => s && !isPreset(s)),
      ],
    });

  const columns: ColumnsType<Lockout> = [
    { title: 'IP', dataIndex: 'ip', key: 'ip', render: (v: string) => <code>{v}</code> },
    {
      title: 'Username',
      dataIndex: 'username',
      key: 'username',
      render: (u: string) => u || <span className="zp-muted">—</span>,
    },
    { title: 'Fails', dataIndex: 'fail_count', key: 'fail_count', width: 70 },
    {
      title: 'Locked until',
      dataIndex: 'lockout_until',
      key: 'lockout_until',
      render: (t: number | null) =>
        t ? new Date(t * 1000).toLocaleTimeString() : <Tag>counting</Tag>,
    },
    {
      title: '',
      key: 'action',
      width: canBan ? 230 : 90,
      render: (_, row) => (
        <span style={{ display: 'inline-flex', gap: 6 }}>
          <Button size="small" loading={release.isPending} onClick={() => release.release(row.id)}>
            Release
          </Button>
          {canBan && row.ip !== '' && row.username === '' && (
            <Popconfirm
              title={`Deny ${row.ip} permanently?`}
              description="Adds it to the IP deny list (Access tab) and releases this lockout."
              okText="Ban"
              okButtonProps={{ danger: true }}
              onConfirm={() => ban.mutate(row.id)}
            >
              <Button size="small" danger icon={<StopOutlined />} loading={ban.isPending && ban.variables === row.id}>
                Ban permanently
              </Button>
            </Popconfirm>
          )}
        </span>
      ),
    },
  ];

  return (
    <>
      <div className="zp-card">
        <div className="zp-field">
          <div className="zp-field-main">
            <div className="zp-field-label">Failed attempts before lockout</div>
            <div className="zp-field-help">Counted per IP and per username.</div>
          </div>
          <div className="zp-field-control">
            <InputNumber min={2} max={50} value={maxAttempts} onChange={(v) => setMaxAttempts(v ?? 5)} />
          </div>
        </div>
        <div className="zp-field">
          <div className="zp-field-main">
            <div className="zp-field-label">Counting window (minutes)</div>
            <div className="zp-field-help">Failures older than this are forgotten.</div>
          </div>
          <div className="zp-field-control">
            <InputNumber min={1} max={1440} value={windowMin} onChange={(v) => setWindowMin(v ?? 15)} />
          </div>
        </div>
        <div className="zp-field">
          <div className="zp-field-main">
            <div className="zp-field-label">Lockout length (minutes)</div>
            <div className="zp-field-help">Doubles on each repeat lockout, capped at 24h.</div>
          </div>
          <div className="zp-field-control">
            <InputNumber min={1} max={1440} value={lockoutMin} onChange={(v) => setLockoutMin(v ?? 20)} />
          </div>
        </div>
        <div className="zp-field">
          <div className="zp-field-main">
            <div className="zp-field-label">Site is behind a proxy / CDN</div>
            <div className="zp-field-help">
              Read the client IP from X-Forwarded-For. Only enable behind Cloudflare or a
              load balancer — otherwise attackers can spoof their IP.
            </div>
          </div>
          <div className="zp-field-control">
            <Switch checked={trustProxy} onChange={setTrustProxy} />
          </div>
        </div>
        {trustProxy && (
          <div className="zp-field" style={{ alignItems: 'flex-start' }}>
            <div className="zp-field-main">
              <div className="zp-field-label">Trusted proxies</div>
              <div className="zp-field-help">
                The client IP is read from the right of X-Forwarded-For, skipping these hops.
                Leave empty behind a single proxy; list every other proxy (IP or CIDR) in the chain.
              </div>
              <div className="zp-field-help" style={{ color: '#d97706' }}>
                Keep "behind a proxy" off unless every request reaches this site through the
                proxies listed here.
              </div>
            </div>
            <div className="zp-field-control" style={{ width: 280, display: 'grid', gap: 8 }}>
              <Checkbox checked={cloudflare} onChange={(e) => setCloudflare(e.target.checked)}>
                Cloudflare (bundled IP ranges)
              </Checkbox>
              <Select
                mode="tags"
                value={proxies}
                onChange={(v: string[]) => setProxies(v.filter((s) => !isPreset(s)))}
                tokenSeparators={[',', ' ']}
                placeholder="10.0.0.0/8"
                open={false}
                suffixIcon={null}
              />
            </div>
          </div>
        )}
        <div className="zp-field" style={{ alignItems: 'flex-start' }}>
          <div className="zp-field-main">
            <div className="zp-field-label">Never lock these IPs</div>
            <div className="zp-field-help">One IP or CIDR per line (e.g. 203.0.113.4 or 10.0.0.0/8).</div>
          </div>
          <div className="zp-field-control" style={{ width: 280 }}>
            <Input.TextArea
              rows={3}
              value={whitelist}
              onChange={(e) => setWhitelist(e.target.value)}
              placeholder="203.0.113.4"
            />
          </div>
        </div>
        <div className="zp-card-foot">
          <Button type="primary" icon={<SaveOutlined />} loading={save.isPending} onClick={submit}>
            Save
          </Button>
        </div>
      </div>

      <SectionTitle help="IPs currently blocked from logging in. Release one to let that visitor try again immediately.">
        Active lockouts
      </SectionTitle>
      <Table
        className="zp-table"
        rowKey="id"
        size="small"
        pagination={false}
        columns={columns}
        dataSource={state.lockouts}
        locale={{
          emptyText: (
            <Empty
              image={<LockOutlined style={{ fontSize: 40, color: 'var(--zp-text-3)' }} />}
              description="No active lockouts — nobody is blocked right now."
            />
          ),
        }}
      />
    </>
  );
}

// ---- login-url ----

function LoginUrlCard({ state }: { state: SecurityState }) {
  const save = useSaveModule();
  const cfg = (state.settings['login-url'] ?? {}) as {
    slug?: string;
    armed?: boolean;
    pending?: boolean;
  };
  const [slug, setSlug] = useState(cfg.slug ?? '');

  const submit = () => save.save('login-url', { slug: slug.trim() });

  return (
    <div className="zp-card">
      <div className="zp-card-head">
        <div className="zp-card-head-l">
          <span className="zp-icon">
            <UserSwitchOutlined />
          </span>
          <div>
            <div className="zp-card-title">Custom login URL</div>
            <div className="zp-card-desc">Move the login form off the well-known /wp-login.php path.</div>
          </div>
        </div>
      </div>

      {cfg.pending && (
        <div style={{ padding: '0 20px' }}>
          <Alert
            type="warning"
            showIcon
            style={{ borderRadius: 10, marginBottom: 4 }}
            title="Confirmation pending"
            description="We emailed the site admin a link to confirm the new URL. It activates only after that link is clicked — so a typo can never lock you out."
          />
        </div>
      )}
      {cfg.armed && !cfg.pending && (
        <div style={{ padding: '0 20px' }}>
          <Alert
            type="success"
            showIcon
            style={{ borderRadius: 10, marginBottom: 4 }}
            title={`Active — log in at /${cfg.slug}`}
          />
        </div>
      )}

      <div className="zp-field">
        <div className="zp-field-main">
          <div className="zp-field-label">Login path</div>
          <div className="zp-field-help">
            Letters, numbers and dashes. Requests to wp-login.php will return 404 once armed.
          </div>
        </div>
        <div className="zp-field-control">
          <Input
            addonBefore="/"
            style={{ width: 260 }}
            value={slug}
            onChange={(e) => setSlug(e.target.value.replace(/[^a-z0-9-]/gi, ''))}
            placeholder="secret-login"
          />
        </div>
      </div>
      <div className="zp-card-foot">
        <Button
          type="primary"
          icon={<SaveOutlined />}
          loading={save.isPending}
          disabled={slug.trim().length < 3}
          onClick={submit}
        >
          Save & send confirmation
        </Button>
      </div>
    </div>
  );
}

// ---- 2fa ----

// Not in this release (`honest-shells`, 2026-10-29): the module is held by the
// server (blockers → 409), declares no settings and enforces nothing, so the card
// has no method choice, no admin switch and no Save — only what 2FA will do and
// that it is not here. Free when it ships (pricing reset 2026-10-24).
function TwoFactorCard({ state }: { state: SecurityState }) {
  const reason =
    state.modules.find((m) => m.id === '2fa')?.blocked?.[0]?.reason ||
    'Two-factor authentication is not in this release of ZP Security. It will be free when it ships.';

  return (
    <NotInReleaseCard
      icon={<SafetyCertificateOutlined />}
      title="Two-factor authentication"
      description="Will ask for a second step after the password: a code sent by email or from an authenticator app."
      note={reason}
    />
  );
}

export function Login({ state }: { state: SecurityState }) {
  const guardOn = moduleEnabled(state, 'login-guard');
  const urlOn = moduleEnabled(state, 'login-url');
  // 2fa is not part of "on": it is held and enforces nothing (`honest-shells`).
  const anyOn = guardOn || urlOn;

  return (
    <>
      <SectionTitle help="Everything that protects the login form: rate-limiting and a private login URL. Two-factor authentication is not in this release.">
        Login protection
      </SectionTitle>

      {!anyOn && (
        <Alert
          type="info"
          showIcon
          style={{ borderRadius: 12, marginBottom: 16 }}
          title="No login protection is on yet"
          description="Enable the modules on the Overview tab to configure them here."
        />
      )}

      {guardOn && <LoginGuardCard state={state} />}

      {urlOn && (
        <div style={{ marginTop: 20 }}>
          <SectionTitle>Custom login URL</SectionTitle>
          <LoginUrlCard state={state} />
        </div>
      )}

      {/* Always shown: it is the only place the Login tab can say 2FA is not here yet. */}
      <div style={{ marginTop: 20 }}>
        <SectionTitle>Two-factor</SectionTitle>
        <TwoFactorCard state={state} />
      </div>
    </>
  );
}
