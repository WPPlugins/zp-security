import { Alert, Button, Spin, Tag, Typography } from 'antd';
import {
  AuditOutlined,
  CrownOutlined,
  DashboardOutlined,
  LockOutlined,
  ReloadOutlined,
  ScanOutlined,
  StopOutlined,
} from '@ant-design/icons';
import { useIsFetching, useQueryClient } from '@tanstack/react-query';
import { lazy, Suspense, type ReactNode } from 'react';
import brandLogo from './assets/brand-logo.svg';
import { ApiError } from './api/http';
import { useSecurityState } from './api/queries';
import { Overview } from './pages/Overview';
import { Activity } from './pages/Activity';
import { Login } from './pages/Login';
import { Scanner } from './pages/Scanner';
import { useTabParam } from './useTabParam';
import { APP_TITLE, APP_VERSION } from './theme';

export type NavKey = 'overview' | 'activity' | 'login' | 'access' | 'scanner' | 'pro';

const NAV_ICONS: Record<NavKey, ReactNode> = {
  overview: <DashboardOutlined />,
  activity: <AuditOutlined />,
  login: <LockOutlined />,
  access: <StopOutlined />,
  scanner: <ScanOutlined />,
  pro: <CrownOutlined />,
};

const NAV_LABELS: Record<NavKey, string> = {
  overview: 'Overview',
  activity: 'Activity',
  login: 'Login',
  access: 'Access',
  scanner: 'Scanner',
  pro: 'Pro',
};

/**
 * The Pro screens, loaded through one dynamic import that only exists in the
 * Pro build. `__ZP_LITE__` is a build-time literal, so in Lite this whole
 * expression folds to `null` and Rollup drops `./pages/pro-only` — Access (the
 * ip-rules list and its lock card) and Pro (with the licence card) — out of the
 * bundle. Absent, not locked (security-wporg).
 */
const PRO_PAGES = __ZP_LITE__
  ? null
  : {
      Access: lazy(() => import('./pages/pro-only').then((m) => ({ default: m.Access }))),
      Pro: lazy(() => import('./pages/pro-only').then((m) => ({ default: m.Pro }))),
    };

// Overview · Activity · Login · Access · Scanner · Pro (ip-rules, decided 2026-10-23).
// Lite has no ip-rules and no licence, so neither the Access nor the Pro tab.
const NAV_ITEMS: NavKey[] = __ZP_LITE__
  ? ['overview', 'activity', 'login', 'scanner']
  : ['overview', 'activity', 'login', 'access', 'scanner', 'pro'];

export function App() {
  const { data: state, isLoading, isError, error, isFetching } = useSecurityState();
  const [nav, setNav] = useTabParam<NavKey>(NAV_ITEMS, 'overview');

  // Whole-app refresh: every screen reads from queries, so dropping them all is
  // the SPA equivalent of reloading the page — and it is the recovery action on
  // the error screen too, since queries do not retry on their own.
  const qc = useQueryClient();
  const busy = useIsFetching() > 0;
  const refresh = () => qc.invalidateQueries();
  const expired = error instanceof ApiError && error.sessionExpired;

  return (
    <div className="zp-app">
      <div className="zp-app-header">
        <span className="zp-app-logo">
          <img src={brandLogo} alt="" aria-hidden="true" />
        </span>
        <div className="zp-app-titlewrap">
          <Typography.Title level={4} className="zp-app-title">
            {APP_TITLE}
          </Typography.Title>
          <span className="zp-app-version">
            v{window.zpdockSecurity?.version ?? APP_VERSION}
          </span>
        </div>
        {import.meta.env.DEV && <Tag color="processing">mock</Tag>}
        <Button
          size="small"
          // antd swallows clicks on a `loading` button, and with focus-refetch
          // on there is often a fetch in flight — spin the icon instead so the
          // button always responds.
          icon={<ReloadOutlined spin={busy} />}
          onClick={refresh}
          aria-label="Refresh"
          title="Refresh"
        />
      </div>

      {isLoading && <Spin />}
      {isError &&
        (expired ? (
          // The session itself is gone, so refetching would fail the same way:
          // window.zpdockSecurity (and its nonce) only comes back with a page load.
          <Alert
            type="error"
            showIcon
            title="Your session expired"
            description="Sign in again to continue — reloading this page is enough if you are still logged in."
            action={
              <Button size="small" onClick={() => window.location.reload()}>
                Reload page
              </Button>
            }
          />
        ) : (
          <Alert
            type="error"
            showIcon
            title={(error as Error)?.message ?? 'Failed to load'}
            action={
              // Scoped to the state query rather than useIsFetching(): an
              // unrelated poller must not disable the only way off this screen.
              <Button size="small" onClick={refresh} loading={isFetching}>
                Try again
              </Button>
            }
          />
        ))}

      {state && (
        <div className="zp-body">
          <nav className="zp-nav">
            {NAV_ITEMS.map((key) => (
              <button
                key={key}
                className={`zp-nav-item ${nav === key ? 'is-active' : ''}`}
                onClick={() => setNav(key)}
              >
                {NAV_ICONS[key]}
                {NAV_LABELS[key]}
              </button>
            ))}
          </nav>
          <div className="zp-content">
            <Suspense fallback={<Spin />}>
            {nav === 'overview' ? (
              <Overview state={state} onNavigate={setNav} />
            ) : nav === 'activity' ? (
              <Activity state={state} onNavigate={setNav} />
            ) : nav === 'login' ? (
              <Login state={state} />
            ) : nav === 'scanner' ? (
              <Scanner state={state} />
            ) : nav === 'access' && PRO_PAGES ? (
              <PRO_PAGES.Access state={state} onNavigate={setNav} />
            ) : nav === 'pro' && PRO_PAGES ? (
              <PRO_PAGES.Pro state={state} />
            ) : null}
            </Suspense>
          </div>
        </div>
      )}
    </div>
  );
}
