import { Tooltip } from 'antd';
import { QuestionCircleOutlined } from '@ant-design/icons';
import type { ReactNode } from 'react';

// A small "?" that reveals a quick guide on hover/focus. Keyboard-focusable.
export function HelpTip({ content }: { content: ReactNode }) {
  return (
    <Tooltip title={content} mouseEnterDelay={0.15}>
      <QuestionCircleOutlined
        className="zp-help"
        role="button"
        aria-label="Help"
        tabIndex={0}
      />
    </Tooltip>
  );
}
