import { useState } from 'react';
import {
  Alert,
  App as AntApp,
  Button,
  Empty,
  Input,
  Popconfirm,
  Radio,
  Select,
  Spin,
  Table,
  Tag,
  Tooltip,
} from 'antd';
import type { ColumnsType } from 'antd/es/table';
import { DeleteOutlined, PlusOutlined, SearchOutlined, StopOutlined } from '@ant-design/icons';
import type { IpRule, IpRuleAction, IpRuleCheck, IpRuleInput, SecurityState } from '../api/types';
import { ApiError } from '../api/http';
import { securityApi } from '../api/securityApi';
import { useAddIpRule, useDeleteIpRule, useIpRules } from '../api/queries';
import { SectionTitle } from '../components/SectionTitle';
import { ProLockCard } from '../components/ProLockCard';
import { formatDateTime, timeAgo } from '../components/format';
import type { NavKey } from '../App';

// The Access tab (features/ip-rules.md "Admin UI"): the manual allow/deny list.
// The page owns its headings so firewall-lite's card can land below it later
// without a collision (the db-health tab lesson). Locked → the lock card with
// the kept count from /state and NO fetch: a dormant module has no routes.

/** The UI warns from this many entries on (the server caps at `cap`, 500). */
const WARN_AT = 200;

const EXPIRY_OPTIONS = [
  { value: 0, label: 'Permanent' },
  { value: 3600, label: '1 hour' },
  { value: 86400, label: '24 hours' },
  { value: 7 * 86400, label: '7 days' },
  { value: 30 * 86400, label: '30 days' },
];

function rulesWord(n: number): string {
  return `${n} ${n === 1 ? 'rule' : 'rules'}`;
}

export function Access({
  state,
  onNavigate,
}: {
  state: SecurityState;
  onNavigate: (tab: NavKey) => void;
}) {
  const meta = state.modules.find((m) => m.id === 'ip-rules');
  const locked = !!meta?.locked;
  const live = !!meta && meta.enabled && !locked && (meta.blocked?.length ?? 0) === 0;
  const kept = state.ip_rules?.count ?? 0;

  return (
    <>
      <SectionTitle help="Addresses and ranges this site always lets in (allow) or always turns away (deny), checked on every request before WordPress handles it.">
        IP allow / deny list
      </SectionTitle>

      {locked ? (
        <ProLockCard
          title="IP allow / deny list"
          description={
            kept > 0
              ? `${rulesWord(kept)} kept, not enforced — activate a license to apply them again.`
              : 'Always let in or always turn away an address or a range, with optional expiry. Part of ZP Security Pro.'
          }
          onActivate={() => onNavigate('pro')}
        />
      ) : !live ? (
        <Alert
          type="info"
          showIcon
          style={{ borderRadius: 12 }}
          title="The IP list is off"
          description={`Turn on "IP allow / deny list" on the Overview tab to enforce it.${
            kept > 0 ? ` ${rulesWord(kept)} kept.` : ''
          }`}
        />
      ) : (
        <LiveAccess state={state} />
      )}
    </>
  );
}

function LiveAccess({ state }: { state: SecurityState }) {
  const list = useIpRules(true);
  const del = useDeleteIpRule();
  const blocked = state.ip_rules?.blocked_24h ?? 0;

  if (list.isLoading) return <Spin />;
  if (list.isError || !list.data) {
    return (
      <Alert
        type="error"
        showIcon
        title={(list.error as Error)?.message ?? 'Could not load the list'}
        action={
          <Button size="small" onClick={() => list.refetch()}>
            Try again
          </Button>
        }
      />
    );
  }
  const data = list.data;

  const columns: ColumnsType<IpRule> = [
    {
      title: 'Address / range',
      dataIndex: 'cidr',
      key: 'cidr',
      render: (v: string, row) => (
        <>
          <code>{v}</code>{' '}
          {row.invalid && (
            <Tooltip title="This entry could not be read and is not enforced. Delete it and add it again.">
              <Tag color="red">invalid</Tag>
            </Tooltip>
          )}
        </>
      ),
    },
    {
      title: 'Action',
      dataIndex: 'action',
      key: 'action',
      width: 90,
      render: (a: IpRuleAction) => <Tag color={a === 'deny' ? 'red' : 'green'}>{a}</Tag>,
    },
    {
      title: 'Note',
      dataIndex: 'note',
      key: 'note',
      render: (n: string) => n || <span className="zp-muted">—</span>,
    },
    {
      title: 'Expires',
      dataIndex: 'expires_at',
      key: 'expires_at',
      render: (t: number | null) => (t ? formatDateTime(t) : <span className="zp-muted">never</span>),
    },
    {
      title: 'Source',
      dataIndex: 'source',
      key: 'source',
      width: 90,
      render: (s: IpRule['source']) => (s === 'lockout' ? <Tag>lockout</Tag> : <span className="zp-muted">manual</span>),
    },
    {
      title: 'Last hit',
      dataIndex: 'last_hit_at',
      key: 'last_hit_at',
      render: (t: number | null) => <span className="zp-muted">{timeAgo(t)}</span>,
    },
    {
      title: '',
      key: 'delete',
      width: 60,
      render: (_, row) => (
        <Popconfirm title={`Remove ${row.action} ${row.cidr}?`} okText="Remove" onConfirm={() => del.mutate(row.id)}>
          <Button size="small" danger icon={<DeleteOutlined />} aria-label={`Remove ${row.cidr}`} />
        </Popconfirm>
      ),
    },
  ];

  return (
    <>
      {data.proxy_warning && (
        <Alert
          type="warning"
          showIcon
          style={{ borderRadius: 12, marginBottom: 16 }}
          title="This site looks like it sits behind a proxy"
          description={`A forwarding header (X-Forwarded-For or CF-Connecting-IP) arrived, but "Site is behind a proxy / CDN" is off on the Login tab — so every visitor looks like the proxy (${data.client_ip || 'unknown'}) and one deny could block the whole site. Turn it on and list the proxies first.`}
        />
      )}
      {data.count >= WARN_AT && (
        <Alert
          type="warning"
          showIcon
          style={{ borderRadius: 12, marginBottom: 16 }}
          title={`${data.count} of ${data.cap} entries`}
          description="A list this long belongs in your host's firewall or your CDN, where it costs nothing per request."
        />
      )}

      <AddRuleCard clientIp={data.client_ip} disabled={data.count >= data.cap} />

      <div style={{ marginTop: 20 }}>
        <SectionTitle help="Allow always wins over deny. Logged-in administrators are never denied.">
          Rules ({data.count})
        </SectionTitle>
        <Table
          className="zp-table"
          rowKey="id"
          size="small"
          pagination={data.count > 50 ? { pageSize: 50 } : false}
          columns={columns}
          dataSource={data.rules}
          locale={{
            emptyText: (
              <Empty
                image={<StopOutlined style={{ fontSize: 40, color: 'var(--zp-text-3)' }} />}
                description="No rules yet — everyone the rest of the plugin lets in gets in."
              />
            ),
          }}
        />
        <div className="zp-field-help" style={{ marginTop: 8 }} data-ip-rules-blocked>
          {blocked} {blocked === 1 ? 'request' : 'requests'} turned away in the last 24 hours
          {!state.activity.module_on && ' — the activity log is off, so blocks are not counted'}.
        </div>
      </div>

      <div style={{ marginTop: 20 }}>
        <SectionTitle>Check an address</SectionTitle>
        <CheckCard />
      </div>

      <div className="zp-field-help" style={{ marginTop: 16 }}>
        A full-page cache (ZP Speed's, a CDN's) still serves cached copies of public pages to a denied
        address — the list stops everything that reaches WordPress: logins, forms, the REST API and any
        uncached page.
      </div>
    </>
  );
}

function AddRuleCard({ clientIp, disabled }: { clientIp: string; disabled: boolean }) {
  const add = useAddIpRule();
  const { message, modal } = AntApp.useApp();
  const [cidr, setCidr] = useState('');
  const [action, setAction] = useState<IpRuleAction>('deny');
  const [note, setNote] = useState('');
  const [expiresIn, setExpiresIn] = useState(0);

  const submit = (body: IpRuleInput) =>
    add.mutate(body, {
      onSuccess: (rule) => {
        message.success(`${rule.action === 'deny' ? 'Denied' : 'Allowed'} ${rule.cidr}`);
        setCidr('');
        setNote('');
      },
      onError: (e: Error) => {
        const err = e instanceof ApiError ? e : null;
        const data = (err?.body as { data?: { confirmable?: boolean; client_ip?: string } } | undefined)?.data;
        if (err?.code === 'zpdock_ip_rules_self_deny' && data?.confirmable) {
          modal.confirm({
            title: 'This range includes your own address',
            content: `${body.cidr} covers ${data.client_ip ?? clientIp}, the address you are using now. You stay in while logged in as an administrator, but if you log out from it you will meet the block at the login form. Defining ZPDOCK_SECURITY_DISABLE in wp-config.php turns enforcement off if that happens.`,
            okText: 'Add it anyway',
            okButtonProps: { danger: true },
            onOk: () => submit({ ...body, confirm_self: true }),
          });
          return;
        }
        message.error(e.message);
      },
    });

  const build = (over: Partial<IpRuleInput> = {}): IpRuleInput => ({
    cidr: cidr.trim(),
    action,
    ...(note.trim() ? { note: note.trim() } : {}),
    ...(expiresIn > 0 ? { expires_in: expiresIn } : {}),
    ...over,
  });

  return (
    <div className="zp-card">
      <div className="zp-field">
        <div className="zp-field-main">
          <div className="zp-field-label">Your address</div>
          <div className="zp-field-help">
            As this plugin sees it — the address an entry must match to apply to you.
          </div>
        </div>
        <div className="zp-field-control" style={{ display: 'flex', gap: 8, alignItems: 'center' }}>
          <code data-ip-rules-client>{clientIp || 'unknown'}</code>
          <Button
            size="small"
            disabled={!clientIp || disabled}
            loading={add.isPending && add.variables?.action === 'allow' && add.variables?.cidr === clientIp}
            onClick={() => submit({ cidr: clientIp, action: 'allow', note: 'my address' })}
          >
            Add my current address to allow
          </Button>
        </div>
      </div>
      <div className="zp-field" style={{ alignItems: 'flex-start' }}>
        <div className="zp-field-main">
          <div className="zp-field-label">Add an entry</div>
          <div className="zp-field-help">An address (203.0.113.7, 2001:db8::7) or a CIDR range (203.0.113.0/24).</div>
        </div>
        <div className="zp-field-control" style={{ display: 'grid', gap: 8, width: 320 }}>
          <Input
            value={cidr}
            onChange={(e) => setCidr(e.target.value)}
            placeholder="203.0.113.0/24"
            aria-label="Address or range"
            onPressEnter={() => cidr.trim() && submit(build())}
          />
          <Radio.Group value={action} onChange={(e) => setAction(e.target.value)}>
            <Radio.Button value="deny">Deny</Radio.Button>
            <Radio.Button value="allow">Allow</Radio.Button>
          </Radio.Group>
          <Select value={expiresIn} onChange={setExpiresIn} options={EXPIRY_OPTIONS} aria-label="Expires" />
          <Input value={note} onChange={(e) => setNote(e.target.value)} maxLength={190} placeholder="Note (optional)" />
        </div>
      </div>
      <div className="zp-card-foot">
        <Button
          type="primary"
          icon={<PlusOutlined />}
          disabled={!cidr.trim() || disabled}
          loading={add.isPending}
          onClick={() => submit(build())}
        >
          Add rule
        </Button>
      </div>
    </div>
  );
}

function CheckCard() {
  const [ip, setIp] = useState('');
  const [busy, setBusy] = useState(false);
  const [result, setResult] = useState<IpRuleCheck | null>(null);
  const [error, setError] = useState('');

  const run = async () => {
    setBusy(true);
    setError('');
    try {
      setResult(await securityApi.checkIp(ip.trim()));
    } catch (e) {
      setResult(null);
      setError((e as Error).message);
    } finally {
      setBusy(false);
    }
  };

  return (
    <div className="zp-card">
      <div className="zp-field">
        <div className="zp-field-main">
          <div className="zp-field-label">What does the list do to one address?</div>
          <div className="zp-field-help">One address, not a range.</div>
        </div>
        <div className="zp-field-control" style={{ display: 'flex', gap: 8 }}>
          <Input
            style={{ width: 220 }}
            value={ip}
            onChange={(e) => setIp(e.target.value)}
            placeholder="203.0.113.7"
            aria-label="Address to check"
            onPressEnter={() => ip.trim() && run()}
          />
          <Button icon={<SearchOutlined />} loading={busy} disabled={!ip.trim()} onClick={run}>
            Check
          </Button>
        </div>
      </div>
      {(result || error) && (
        <div style={{ padding: '0 20px 16px' }} data-ip-rules-check>
          {error ? (
            <Alert type="error" showIcon title={error} />
          ) : result!.verdict === 'deny' ? (
            <Alert
              type="error"
              showIcon
              title={`${result!.ip} is denied by ${result!.matched?.cidr ?? 'a rule'}`}
              description={
                result!.admin_exempt
                  ? 'A logged-in administrator from that address still gets in.'
                  : undefined
              }
            />
          ) : result!.verdict === 'allow' ? (
            <Alert type="success" showIcon title={`${result!.ip} is always allowed by ${result!.matched?.cidr ?? 'a rule'}`} />
          ) : (
            <Alert type="info" showIcon title={`No rule matches ${result!.ip}`} />
          )}
        </div>
      )}
    </div>
  );
}
