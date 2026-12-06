import { Tag } from 'antd';
import type { ReactNode } from 'react';

// Shown in place of a feature that has not shipped (`honest-shells`,
// 2026-10-29): what it will do and that it is not in this release — no
// controls, no counts, no dates. ProLockCard's card shape (same `zp-card
// is-soon` head, title + tag + description) without its Pro badge and its
// button: there is nothing to unlock and nothing to press.
export function NotInReleaseCard({
  icon,
  title,
  description,
  note,
}: {
  icon: ReactNode;
  title: string;
  /** What the feature will do, in one or two sentences. */
  description: string;
  /** The not-yet sentence — the server's reason where it sends one. */
  note: string;
}) {
  return (
    <div className="zp-card is-soon" data-not-in-release={title}>
      <div className="zp-card-head">
        <div className="zp-card-head-l">
          <span className="zp-icon">{icon}</span>
          <div>
            <div className="zp-card-title">
              {title}{' '}
              <Tag style={{ marginInlineStart: 4 }}>Not in this release</Tag>
            </div>
            <div className="zp-card-desc">{description}</div>
            <div className="zp-card-desc" style={{ marginTop: 6 }}>
              {note}
            </div>
          </div>
        </div>
      </div>
    </div>
  );
}
