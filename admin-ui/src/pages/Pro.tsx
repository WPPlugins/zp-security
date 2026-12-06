import { CheckCircleOutlined, CrownOutlined, LockOutlined } from '@ant-design/icons';
import type { SecurityState } from '../api/types';
import { MODULES } from '../catalog/modules';
import { SectionTitle } from '../components/SectionTitle';
import { LicenseCard } from '../components/LicenseCard';

interface ProFeature {
  key: string;
  /** Short name — what the license card's one-line summary lists. */
  name: string;
  text: string;
  /** Usable right now on this site. */
  unlocked: boolean;
}

/**
 * The Pro features THIS build carries (licensing-gates: a buyer must not read a
 * promise the zip cannot keep). Two sources, both tied to what the server says
 * is installed:
 *  - a whole-module Pro feature is a `/state.modules[]` row with `pro: true`;
 *    unlocked unless the server reports it `locked`;
 *  - an in-place Pro feature is a `proFeatures` line on the catalog entry of a
 *    module present in `/state.modules`; unlocked while `license.pro`.
 */
export function proFeaturesInBuild(state: SecurityState): ProFeature[] {
  const out: ProFeature[] = [];
  for (const meta of state.modules) {
    const info = MODULES.find((m) => m.id === meta.id);
    if (meta.pro) {
      out.push({
        key: meta.id,
        name: info ? info.title : meta.id,
        text: info ? `${info.title} — ${info.desc}` : meta.id,
        unlocked: !meta.locked,
      });
    }
    for (const line of info?.proFeatures ?? []) {
      out.push({ key: `${meta.id}:${line}`, name: line, text: line, unlocked: state.license.pro });
    }
  }
  return out;
}

export function Pro({ state }: { state: SecurityState }) {
  const lic = state.license;
  const features = proFeaturesInBuild(state);

  return (
    <>
      <SectionTitle help="Manage your ZP Security Pro license. What Pro adds in this version is listed below.">
        Pro <CrownOutlined style={{ color: 'var(--zp-purple)' }} />
      </SectionTitle>

      <div className="zp-card" style={{ padding: '16px 20px' }} data-testid="pro-features">
        <div className="zp-card-title" style={{ marginBottom: 8 }}>
          {lic.pro ? 'Pro features on this site' : 'What Pro adds'}
        </div>
        {features.length === 0 ? (
          <div style={{ color: 'var(--zp-text-2)' }}>
            No Pro features ship in this version yet — each one appears here, with its lock
            state, in the release that adds it.
          </div>
        ) : (
          <ul style={{ margin: 0, paddingInlineStart: 0, listStyle: 'none', color: 'var(--zp-text-2)' }}>
            {features.map((f) => (
              <li key={f.key} style={{ marginBottom: 4 }} data-unlocked={f.unlocked ? '1' : '0'}>
                {f.unlocked ? (
                  <CheckCircleOutlined style={{ color: 'var(--zp-green)', marginInlineEnd: 8 }} />
                ) : (
                  <LockOutlined style={{ marginInlineEnd: 8 }} />
                )}
                {f.text}
              </li>
            ))}
          </ul>
        )}
      </div>

      {/* The card's summary is read from the same list, so the two cannot drift (honest-shells fix-up). */}
      <LicenseCard lic={lic} proNames={features.map((f) => f.name)} />
    </>
  );
}
