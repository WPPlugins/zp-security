import type { ThemeConfig } from 'antd';

// Brand tokens shared across the ZP suite admin so everything matches the Zero
// Plugin Portal. Mirrors zp-speed/admin-ui/src/theme.ts.
export const BRAND_PRIMARY = '#0A65F7';

export const theme: ThemeConfig = {
  token: {
    colorPrimary: BRAND_PRIMARY,
    colorInfo: BRAND_PRIMARY,
    colorLink: BRAND_PRIMARY,
    colorBorder: '#e7e8ec',
    colorText: '#1f2329',
    colorTextSecondary: '#646970',
    colorTextTertiary: '#8c8f94',
    borderRadius: 8,
    borderRadiusLG: 12,
    controlHeight: 38,
    fontSize: 14,
    // WP admin chrome sits high: #adminmenuwrap is z-index 9990 and #wpadminbar
    // is 99999. antd's default popup base (1000) renders Modal/Select/Popconfirm
    // BEHIND the admin menu — the modal gets clipped by the sidebar. Lift every
    // antd popup above WP's chrome so overlays cover the whole screen.
    zIndexPopupBase: 100000,
  },
};

export const APP_TITLE = 'ZP Security';

// Standalone-dev fallback; in WP the real version rides in on window.zpdockSecurity.
export const APP_VERSION = '0.1.0';
