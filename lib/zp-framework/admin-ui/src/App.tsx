import { getBoot, APP_LOGOS } from './data';
import { Licenses } from './Licenses';
import type { SuiteApp } from './types';
import dockLogo from './assets/zp-dock.svg';

const STATUS_LABEL: Record<SuiteApp['status'], string> = {
  active: 'Active',
  available: 'Available',
  soon: 'Coming soon',
};

function AppCard({ app }: { app: SuiteApp }) {
  const style = { '--zpd-accent': app.accent } as React.CSSProperties;
  const logo = APP_LOGOS[app.slug];

  return (
    <div className={`zpd-card ${app.status === 'active' ? 'is-open' : ''}`} style={style}>
      {logo && <img className="zpd-card-bg" src={logo} alt="" aria-hidden="true" />}
      <div className="zpd-card-top">
        <span className="zpd-tile">
          {logo && <img src={logo} alt="" aria-hidden="true" />}
        </span>
        <div className="zpd-card-name">{app.name}</div>
      </div>
      <p className="zpd-card-tag">{app.tagline}</p>
      <div className="zpd-card-foot">
        <span className={`zpd-badge is-${app.status}`}>{STATUS_LABEL[app.status]}</span>
        {app.status === 'active' ? (
          <a className="zpd-btn zpd-btn-primary" href={app.url}>
            Open →
          </a>
        ) : app.status === 'available' ? (
          <a
            className="zpd-btn zpd-btn-ghost"
            href={app.url}
            target="_blank"
            rel="noreferrer"
          >
            Learn more
          </a>
        ) : (
          <span className="zpd-btn zpd-btn-disabled">Soon</span>
        )}
      </div>
    </div>
  );
}

export function App() {
  const { apps, proUrl, rest, licenses } = getBoot();

  return (
    <div className="zpd-app">
      <div className="zpd-head">
        <img src={dockLogo} alt="" aria-hidden="true" />
        <div>
          <h1 className="zpd-head-title">ZP Dock</h1>
          <div className="zpd-head-sub">Your ZP Dock apps, in one place</div>
        </div>
      </div>

      <div className="zpd-hero">
        <h2>One dashboard for a faster, safer, backed-up site</h2>
        <p>
          ZP Dock is a suite of focused WordPress apps that share one clean
          admin. Manage the apps you have, and discover the ones you don't — all
          from here.
        </p>
      </div>

      <div className="zpd-section">Suite apps</div>
      <div className="zpd-grid">
        {apps.map((app) => (
          <AppCard key={app.slug} app={app} />
        ))}
      </div>

      <Licenses rows={licenses ?? []} rest={rest} />

      <div className="zpd-pro">
        <div className="zpd-pro-body">
          <div className="zpd-pro-title">ZP Dock Pro</div>
          <div className="zpd-pro-sub">
            A ZP Dock Pro membership unlocks the Pro features of every app in
            the suite; a Solo licence unlocks one app on one site.
          </div>
        </div>
        <a className="zpd-btn" href={proUrl}>
          See Pro
        </a>
      </div>
    </div>
  );
}
