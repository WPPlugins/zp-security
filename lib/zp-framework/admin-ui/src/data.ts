import type { DockBoot, DockLicenseRow, SuiteApp } from './types';
import speedLogo from './assets/zp-speed.svg';
import securityLogo from './assets/zp-security.svg';
import backupLogo from './assets/zp-backup.svg';
import commerceLogo from './assets/zp-commerce.svg';
import imageLogo from './assets/zp-image.svg';
import inboxLogo from './assets/zp-inbox.svg';
import storefrontLogo from './assets/zp-storefront.svg';

/** Logo for each app, keyed by slug. */
export const APP_LOGOS: Record<string, string> = {
  'zp-speed': speedLogo,
  'zp-security': securityLogo,
  'zp-backup': backupLogo,
  'zp-commerce': commerceLogo,
  'zp-image': imageLogo,
  'zp-inbox': inboxLogo,
  'zp-storefront': storefrontLogo,
};

// Standalone-dev seed. In WP the real catalog rides in on window.zpdockDock, injected
// by Zpdock\Framework\Admin\Dock::bootAssets from Zpdock\Framework\Suite\Catalog.
const DEV_APPS: SuiteApp[] = [
  {
    slug: 'zp-speed',
    name: 'ZP Speed',
    tagline: 'Page caching, lazy-load and script delay so every page loads faster.',
    accent: '#0a65f7',
    status: 'active',
    url: '#zp-speed',
  },
  {
    slug: 'zp-security',
    name: 'ZP Security',
    tagline: 'Hardening, brute-force login protection and an activity log.',
    accent: '#6741d9',
    status: 'active',
    url: '#zp-security',
  },
  {
    slug: 'zp-backup',
    name: 'ZP Backup',
    tagline:
      'Automatic backups with one-click restore and off-site copies.',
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

// Standalone-dev seed for the Licences section: one row of each kind so
// `npm run dev` renders them all. Compiled into the committed bundle, so every
// string here must be true of the shipped builds (suite-catalog tagline rule).
const DEV_LICENSES: DockLicenseRow[] = [
  {
    slug: 'zp-speed',
    name: 'ZP Speed',
    page: true,
    licensed: true,
    edition: 'pro',
    license: {
      pro: false,
      status: 'free',
      reason: null,
      expiresAt: null,
      inGrace: false,
      nextCheckAt: null,
      licensed: false,
      keyMasked: '',
      domain: 'localhost',
      renewUrl: '',
      lastError: '',
    },
  },
  {
    slug: 'zp-security',
    name: 'ZP Security',
    page: true,
    licensed: true,
    edition: 'pro',
    license: {
      pro: true,
      status: 'active',
      reason: null,
      expiresAt: null,
      inGrace: false,
      nextCheckAt: null,
      licensed: true,
      keyMasked: 'LIC1-DEVSEED00000-••••',
      domain: 'localhost',
      renewUrl: '',
      lastError: '',
    },
  },
  {
    slug: 'zp-storefront',
    name: 'ZP Storefront',
    page: true,
    licensed: false,
    edition: 'pro',
    license: null,
  },
];

export function getBoot(): DockBoot {
  return (
    window.zpdockDock ?? {
      apps: DEV_APPS,
      proUrl: 'https://zpdock.com/',
      rest: { root: '/wp-json/', nonce: 'dev' },
      licenses: DEV_LICENSES,
    }
  );
}
