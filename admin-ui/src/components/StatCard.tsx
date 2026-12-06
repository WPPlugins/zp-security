import type { ReactNode } from 'react';

interface Props {
  icon: ReactNode;
  tint?: 'blue' | 'purple' | 'green';
  label: string;
  value: ReactNode;
  sub?: string;
}

const TINTS: Record<string, { fg: string }> = {
  blue: { fg: 'var(--zp-brand)' },
  purple: { fg: 'var(--zp-purple)' },
  green: { fg: 'var(--zp-green)' },
};

export function StatCard({ icon, tint = 'blue', label, value, sub }: Props) {
  const c = TINTS[tint];
  return (
    <div className="zp-stat">
      <div className="zp-stat-body">
        <div className="zp-stat-label">{label}</div>
        <div className="zp-stat-value" style={{ color: c.fg }}>
          {value}
        </div>
        {sub && <div className="zp-stat-sub">{sub}</div>}
      </div>
      <span className="zp-stat-bg" style={{ color: c.fg }} aria-hidden="true">
        {icon}
      </span>
    </div>
  );
}
