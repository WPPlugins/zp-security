import { ScanOutlined } from '@ant-design/icons';
import type { SecurityState } from '../api/types';
import { SectionTitle } from '../components/SectionTitle';
import { NotInReleaseCard } from '../components/NotInReleaseCard';

// The Scanner tab while `integrity-scan` is not in this release (`honest-shells`,
// 2026-10-29): /state.scan says `available: false` and nothing else, so the tab
// says what the scanner will do and that it is not here — no findings, no counts,
// no last-run time, no Scan button. The report view returns with the feature
// (docs/features/integrity-scan.md "Admin UI").
export function Scanner({ state }: { state: SecurityState }) {
  return (
    <>
      <SectionTitle>File integrity scanner</SectionTitle>
      <NotInReleaseCard
        icon={<ScanOutlined />}
        title="File integrity scanner"
        description="Will compare your WordPress core files against the official checksums from wordpress.org and list anything that was changed, removed or added. It will never modify files."
        note={state.scan.reason || 'The file integrity scanner is not in this release of ZP Security.'}
      />
    </>
  );
}
