import { Button, Tag } from 'antd';
import { CrownOutlined, LockOutlined } from '@ant-design/icons';

// Shown in place of a Pro feature's controls when the site is not entitled.
// Explains what unlocks it and (optionally) jumps to the Pro tab. Copied from
// zp-speed's admin-ui/src/components/ProLockCard.tsx (ip-rules `access-ui`)
// without its Lite branch: zp-security has no Lite build, so there is no
// `__ZP_LITE__` here and the button always opens the license card. The Pro
// badge is the same Tag ModuleRow uses (this plugin has no ProBadge component).
export function ProLockCard({
  title,
  description,
  onActivate,
}: {
  title: string;
  description: string;
  onActivate?: () => void;
}) {
  return (
    <div className="zp-card is-soon" data-pro-lock={title}>
      <div className="zp-card-head">
        <div className="zp-card-head-l">
          <span className="zp-icon">
            <LockOutlined />
          </span>
          <div>
            <div className="zp-card-title">
              {title}{' '}
              <Tag color="purple" icon={<CrownOutlined />} style={{ marginInlineStart: 4 }}>
                Pro
              </Tag>
            </div>
            <div className="zp-card-desc">{description}</div>
          </div>
        </div>
        {onActivate && (
          <div className="zp-card-head-r">
            <Button type="primary" icon={<CrownOutlined />} onClick={onActivate}>
              Activate license
            </Button>
          </div>
        )}
      </div>
    </div>
  );
}
