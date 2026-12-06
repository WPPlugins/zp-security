import { Alert, Button, Switch, Tag } from 'antd';
import { CrownOutlined, LockOutlined } from '@ant-design/icons';
import type { ReactNode } from 'react';
import type { ModuleBlocker } from '../api/types';

// One module as a card row: icon + title/desc on the left, a Pro badge when the
// module is Pro, and the on/off switch on the right. Used by the Overview groups.
//
// Two server states replace the switch (licensing-gates, zp-speed's ModuleCard
// pattern): *locked* — a Pro module on an unentitled install is dormant, so a
// switch would be a lie; the row shows the badge and a link to the Pro tab —
// and *held* — `blocked` is non-empty, nothing of ours runs, the switch is
// disabled and the first reason is shown.
export function ModuleRow({
  icon,
  title,
  desc,
  enabled,
  onToggle,
  loading,
  pro,
  locked,
  blocked,
  onUnlock,
  extra,
}: {
  icon: ReactNode;
  title: string;
  desc: string;
  enabled: boolean;
  onToggle: (next: boolean) => void;
  loading?: boolean;
  pro?: boolean;
  /** From `/state.modules[].locked` — never recomputed on the client. */
  locked?: boolean;
  /** From `/state.modules[].blocked`; absent reads as `[]`. */
  blocked?: ModuleBlocker[];
  /** Where a locked row's "Needs Pro" link goes (the Pro tab). */
  onUnlock?: () => void;
  /** Optional trailing content under the description (e.g. inline status). */
  extra?: ReactNode;
}) {
  const held = !locked && (blocked?.length ?? 0) > 0;

  return (
    <div className="zp-field" data-module-row={title} data-locked={locked ? '1' : undefined}>
      <div className="zp-card-head-l" style={{ minWidth: 0 }}>
        <span className="zp-icon">{locked ? <LockOutlined /> : icon}</span>
        <div className="zp-field-main">
          <div className="zp-field-label">
            {title}{' '}
            {pro && (
              <Tag color="purple" icon={<CrownOutlined />} style={{ marginInlineStart: 4 }}>
                Pro
              </Tag>
            )}
          </div>
          <div className="zp-field-help">{desc}</div>
          {held && (
            <Alert
              type="warning"
              showIcon
              style={{ marginTop: 8, borderRadius: 10 }}
              title={blocked![0].reason || `${blocked![0].label} keeps this module from running.`}
            />
          )}
          {!locked && !held && extra}
        </div>
      </div>
      <div className="zp-field-control">
        {locked ? (
          <Button type="link" size="small" icon={<LockOutlined />} onClick={onUnlock}>
            Needs Pro
          </Button>
        ) : (
          <Switch
            checked={enabled && !held}
            loading={loading}
            disabled={held}
            onChange={onToggle}
          />
        )}
      </div>
    </div>
  );
}
