import { useState } from 'react';
import {
  Alert,
  Button,
  DatePicker,
  Empty,
  Input,
  InputNumber,
  Select,
  Space,
  Table,
  Tag,
  Typography,
} from 'antd';
import type { ColumnsType } from 'antd/es/table';
import { AuditOutlined, DownloadOutlined, LockOutlined, SaveOutlined } from '@ant-design/icons';
import type { EventsQuery, SecurityEvent, SecurityState, Severity } from '../api/types';
import { useEvents, useSaveModule } from '../api/queries';
import { eventsExportUrl } from '../api/securityApi';
import { SectionTitle } from '../components/SectionTitle';
import { eventLabel, SEVERITY_OPTIONS, SeverityTag, TYPE_OPTIONS } from '../catalog/events';
import { timeAgo } from '../components/format';

const PER_PAGE = 20;

/** Rows the machine wrote (cron, WP-CLI, a REST client with no WP user) read "system" — display only. */
const SYSTEM_ORIGINS = ['cron', 'cli', 'rest'];

function actor(e: SecurityEvent) {
  if (e.username) return e.username;
  if (e.user_id === null && SYSTEM_ORIGINS.includes(String(e.meta?.origin ?? ''))) {
    return <span className="zp-muted">system</span>;
  }
  return <span className="zp-muted">—</span>;
}

function RetentionField({ state }: { state: SecurityState }) {
  const save = useSaveModule();
  const a = state.activity;
  const [days, setDays] = useState<number>(a.retention_days);

  // The same field in both builds: 14–90 days, the site's choice, no tier
  // (`security-review-round1`, owner 2026-12-04).
  return (
    <div className="zp-card" style={{ padding: '12px 16px', marginBottom: 12 }} data-testid="activity-retention">
      <Space wrap align="center">
        <span className="zp-card-title" style={{ margin: 0 }}>Retention</span>
        <InputNumber
          min={14}
          max={90}
          value={days}
          onChange={(v) => setDays(typeof v === 'number' ? v : 14)}
          addonAfter="days"
          style={{ width: 150 }}
          aria-label="Retention in days"
        />
        <Button
          icon={<SaveOutlined />}
          loading={save.isPending}
          disabled={days === a.retention_days}
          onClick={() => save.save('activity-log', { retention_days: days })}
        >
          Save
        </Button>
        <Typography.Text type="secondary">
          {`Showing and keeping the last ${a.window_days} days (14 to 90).`}
        </Typography.Text>
      </Space>
    </div>
  );
}

export function Activity({
  state,
  onNavigate,
}: {
  state: SecurityState;
  onNavigate: (tab: 'pro') => void;
}) {
  const [type, setType] = useState<string | undefined>();
  const [user, setUser] = useState('');
  const [ip, setIp] = useState('');
  const [severity, setSeverity] = useState<Severity>(0);
  const [range, setRange] = useState<[number, number] | null>(null);
  const [page, setPage] = useState(1);

  const reset = () => setPage(1);
  const filters: EventsQuery = {
    type,
    user: user.trim() || undefined,
    ip: ip.trim() || undefined,
    severity: severity > 0 ? severity : undefined,
    from: range?.[0],
    to: range?.[1],
  };
  const { data, isLoading, isFetching, error } = useEvents({ ...filters, page, per_page: PER_PAGE });

  const a = state.activity;
  const canExport = !__ZP_LITE__ && !!state.license?.pro;

  const columns: ColumnsType<SecurityEvent> = [
    {
      title: 'When',
      dataIndex: 'ts',
      key: 'ts',
      width: 96,
      render: (t: number) => (
        <span style={{ whiteSpace: 'nowrap' }} title={new Date(t * 1000).toLocaleString()}>
          {timeAgo(t)}
        </span>
      ),
    },
    {
      title: 'Event',
      dataIndex: 'type',
      key: 'type',
      width: 170,
      ellipsis: true,
      render: (t: string) => <span style={{ whiteSpace: 'nowrap' }}>{eventLabel(t)}</span>,
    },
    {
      title: 'Severity',
      dataIndex: 'severity',
      key: 'severity',
      width: 100,
      render: (sev) => <SeverityTag severity={sev} />,
    },
    {
      title: 'User',
      key: 'username',
      width: 120,
      ellipsis: true,
      render: (_: unknown, e: SecurityEvent) => actor(e),
    },
    {
      title: 'IP',
      dataIndex: 'ip',
      key: 'ip',
      width: 128,
      render: (v: string) => <code style={{ fontSize: 12, whiteSpace: 'nowrap' }}>{v || '—'}</code>,
    },
    {
      title: 'Object',
      dataIndex: 'object',
      key: 'object',
      width: 220,
      ellipsis: true,
      render: (v: string) => v || <span className="zp-muted">—</span>,
    },
  ];

  return (
    <>
      <SectionTitle help="Every security-relevant event on your site: logins, lockouts, user changes, plugin/theme changes, machine writes over REST and settings edits.">
        Activity log
      </SectionTitle>

      {!a.table_ok && (
        <Alert
          type="error"
          showIcon
          style={{ marginBottom: 12 }}
          data-testid="activity-table-missing"
          title="Logging paused — the activity table was missing"
          description="It has been re-created; reload wp-admin once. Events in between were not recorded."
        />
      )}
      {a.table_ok && !a.module_on && (
        <Alert
          type="warning"
          showIcon
          style={{ marginBottom: 12 }}
          data-testid="activity-module-off"
          title="The activity log module is off"
          description="Nothing new is recorded. Past events are still listed below."
        />
      )}
      <RetentionField key={a.retention_days} state={state} />

      <Space wrap style={{ marginBottom: 12 }}>
        <Select
          allowClear
          placeholder="All event types"
          style={{ width: 210 }}
          value={type}
          onChange={(v) => {
            setType(v);
            reset();
          }}
          options={TYPE_OPTIONS}
          showSearch
          optionFilterProp="label"
        />
        <Input
          allowClear
          placeholder="Username (exact)"
          style={{ width: 160 }}
          value={user}
          onChange={(e) => {
            setUser(e.target.value);
            reset();
          }}
        />
        <Input
          allowClear
          placeholder="IP or its start, e.g. 203.0.113."
          style={{ width: 210 }}
          value={ip}
          onChange={(e) => {
            setIp(e.target.value);
            reset();
          }}
        />
        <Select
          style={{ width: 180 }}
          value={severity}
          onChange={(v) => {
            setSeverity(v);
            reset();
          }}
          options={SEVERITY_OPTIONS}
          aria-label="Minimum severity"
        />
        <DatePicker.RangePicker
          allowClear
          onChange={(v) => {
            setRange(
              v && v[0] && v[1] ? [v[0].startOf('day').unix(), v[1].endOf('day').unix()] : null,
            );
            reset();
          }}
        />
        {__ZP_LITE__ ? null : canExport ? (
          <Button
            icon={<DownloadOutlined />}
            data-testid="activity-export"
            onClick={() => {
              window.location.href = eventsExportUrl(filters);
            }}
          >
            Export CSV
          </Button>
        ) : (
          <Button icon={<LockOutlined />} data-testid="activity-export-locked" onClick={() => onNavigate('pro')}>
            Export CSV <Tag color="purple" style={{ marginInlineStart: 6 }}>Pro</Tag>
          </Button>
        )}
        {data && (
          <Typography.Text type="secondary">
            {data.total.toLocaleString()} event{data.total === 1 ? '' : 's'} · last {a.window_days} days
          </Typography.Text>
        )}
      </Space>

      {error && (
        <Alert type="error" showIcon style={{ marginBottom: 12 }} title={(error as Error).message} />
      )}

      <Table
        className="zp-table"
        rowKey="id"
        size="small"
        loading={isLoading || isFetching}
        columns={columns}
        scroll={{ x: 'max-content' }}
        dataSource={data?.events ?? []}
        expandable={{
          rowExpandable: (e) => !!e.meta && Object.keys(e.meta).length > 0,
          expandedRowRender: (e) => (
            <pre style={{ margin: 0, fontSize: 12, whiteSpace: 'pre-wrap' }}>
              {JSON.stringify(e.meta, null, 2)}
            </pre>
          ),
        }}
        locale={{
          emptyText: (
            <Empty
              image={<AuditOutlined style={{ fontSize: 40, color: 'var(--zp-text-3)' }} />}
              description="No events match these filters yet."
            />
          ),
        }}
        pagination={{
          current: page,
          pageSize: PER_PAGE,
          total: data?.total ?? 0,
          showSizeChanger: false,
          onChange: setPage,
        }}
      />
    </>
  );
}
