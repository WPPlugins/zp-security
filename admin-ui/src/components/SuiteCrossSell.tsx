import { RightOutlined } from '@ant-design/icons';
import { SectionTitle } from './SectionTitle';
import speedLogo from '../assets/suite/zp-speed.svg';
import securityLogo from '../assets/suite/zp-security.svg';
import backupLogo from '../assets/suite/zp-backup.svg';
import imageLogo from '../assets/suite/zp-image.svg';
import commerceLogo from '../assets/suite/zp-commerce.svg';
import inboxLogo from '../assets/suite/zp-inbox.svg';
import storefrontLogo from '../assets/suite/zp-storefront.svg';

// Cross-sell for the rest of the ZP Dock suite. The list rides in on the
// plugin's own bootstrap global (window.zpdockXxx.suite), injected by
// ZpFramework\Suite\Catalog::forBridge(<self>) — so it already excludes this
// app and never drifts from the ZP Dock storefront.
export interface SuiteApp {
  slug: string;
  name: string;
  tagline: string;
  accent: string;
  status: 'active' | 'available' | 'soon';
  url: string;
}

const LOGOS: Record<string, string> = {
  'zp-speed': speedLogo,
  'zp-security': securityLogo,
  'zp-backup': backupLogo,
  'zp-image': imageLogo,
  'zp-commerce': commerceLogo,
  'zp-inbox': inboxLogo,
  'zp-storefront': storefrontLogo,
};

const STATUS_PILL: Record<SuiteApp['status'], string | null> = {
  active: null,
  available: 'Available',
  soon: 'Coming soon',
};

// Standalone-dev seed so the block is visible without WP; in the WP build the
// real list comes from the `apps` prop (window.zpdockXxx.suite).
const DEV_SEED: SuiteApp[] = [
  {
    slug: 'zp-security',
    name: 'ZP Security',
    tagline: 'Hardening, brute-force login protection and an activity log.',
    accent: '#6741d9',
    status: 'active',
    url: '#',
  },
  {
    slug: 'zp-backup',
    name: 'ZP Backup',
    tagline: 'Automatic backups with one-click restore and off-site copies.',
    accent: '#1a7f37',
    status: 'available',
    url: 'https://zpdock.com/backup',
  },
  {
    slug: 'zp-commerce',
    name: 'ZP Commerce',
    tagline:
      'Catalog sync and lean variation serving for large WooCommerce catalogs, with designs and templates for print-on-demand.',
    accent: '#0e7490',
    status: 'available',
    url: 'https://zpdock.com/commerce',
  },
  {
    slug: 'zp-image',
    name: 'ZP Image',
    tagline: 'Compress and convert images to WebP/AVIF automatically.',
    accent: '#c2410c',
    status: 'soon',
    url: 'https://zpdock.com/',
  },
  {
    slug: 'zp-inbox',
    name: 'ZP Inbox',
    tagline: 'One inbox for chat channels, on-site messaging and helpdesk tickets.',
    accent: '#be185d',
    status: 'soon',
    url: 'https://zpdock.com/',
  },
  {
    slug: 'zp-storefront',
    name: 'ZP Storefront',
    tagline: 'Host a React storefront inside WordPress, with versioned releases and one-click rollback.',
    accent: '#a16207',
    status: 'soon',
    url: 'https://zpdock.com/',
  },
];

export function SuiteCrossSell({ apps }: { apps?: SuiteApp[] }) {
  const list = apps ?? (import.meta.env.DEV ? DEV_SEED : []);
  if (list.length === 0) return null;

  return (
    <div style={{ marginTop: 28 }}>
      <SectionTitle help="Other ZP Dock apps that pair well with this one. A ZP Dock Pro membership covers every app.">
        More from ZP Dock
      </SectionTitle>
      <div className="zp-suite-grid">
        {list.map((app) => {
          const pill = STATUS_PILL[app.status];
          const external = app.status !== 'active';
          return (
            <a
              key={app.slug}
              className="zp-suite-card"
              href={app.url}
              style={{ ['--zp-accent' as string]: app.accent }}
              {...(external ? { target: '_blank', rel: 'noreferrer' } : {})}
            >
              <span className="zp-suite-tile">
                {LOGOS[app.slug] && <img src={LOGOS[app.slug]} alt="" aria-hidden="true" />}
              </span>
              <div className="zp-suite-main">
                <div className="zp-suite-name">
                  {app.name}
                  {pill && <span className="zp-suite-pill">{pill}</span>}
                </div>
                <div className="zp-suite-tag">{app.tagline}</div>
              </div>
              <RightOutlined className="zp-suite-arrow" />
            </a>
          );
        })}
      </div>
    </div>
  );
}
