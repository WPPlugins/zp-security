import type { ReactNode } from 'react';
import { HelpTip } from './HelpTip';

// A section heading with an optional contextual "?" help tooltip.
export function SectionTitle({
  children,
  help,
}: {
  children: ReactNode;
  help?: ReactNode;
}) {
  return (
    <div className="zp-section-title">
      {children}
      {help && <HelpTip content={help} />}
    </div>
  );
}
