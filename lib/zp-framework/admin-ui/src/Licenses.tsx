import { useState, type FormEvent } from 'react';
import { request, type ApiError } from './api';
import type { DockBoot, DockLicenseRow, LicenseState } from './types';

/**
 * The ZP Dock "Licences" section (features/dock-licenses.md): one row per suite
 * plugin registered under ZP Dock this request. Each row is a second door to
 * that plugin's own `<slug>/v1/license` routes — nothing here talks to zpdock,
 * stores a key, or knows a licence fact the plugin's Pro tab does not.
 *
 * Status chips and failure copy are ported from zp-speed's
 * `admin-ui/src/pages/License.tsx` with the same strings, so a buyer reads the
 * same sentence on the Dock and on the plugin's own Pro tab.
 */

/** The portal — where licences, sites and orders live (`PORTAL_URL`, landing legal.ts). */
const ACCOUNT_URL = 'https://app.zpdock.com';

/** Verbatim the portal's `proComing` (zpdock-web/src/strings.ts). */
const PRO_COMING = 'Pro coming — your membership already covers it';

const COPY = {
  unreachable:
    'Could not reach the licensing service — your licence is unchanged, try again in a moment',
  session: 'Your session expired — reload this page and try again',
  network: 'The request did not reach this site — check your connection and try again.',
  managed: 'Licence managed by the site owner',
};

type Busy = 'activate' | 'verify' | 'deactivate' | 'force' | null;
type Confirm = 'deactivate' | 'force' | null;
type RowError = { kind: 'unreachable' | 'session' | 'network' | 'throttled' | 'refused'; title: string; text: string };

function fmtDate(unix: number | null): string {
  if (!unix) return 'Never expires';
  return new Date(unix * 1000).toLocaleDateString(undefined, {
    year: 'numeric',
    month: 'short',
    day: 'numeric',
  });
}

function statusTag(lic: LicenseState) {
  if (lic.pro && lic.inGrace) {
    return <span className="zpd-badge is-grace">Active — offline grace</span>;
  }
  if (lic.pro) {
    return <span className="zpd-badge is-active">Active</span>;
  }
  switch (lic.status) {
    case 'expired':
      return <span className="zpd-badge is-bad">Expired</span>;
    case 'suspended':
      return <span className="zpd-badge is-bad">Suspended</span>;
    case 'revoked':
      return <span className="zpd-badge is-bad">Revoked</span>;
    case 'invalid':
      return <span className="zpd-badge is-bad">Invalid</span>;
    default:
      return <span className="zpd-badge is-available">Free</span>;
  }
}

/** What went wrong, and — more importantly — what the customer can do about it. */
function reasonCopy(reason: string): { message: string; description: string } | null {
  switch (reason) {
    case 'license_expired':
      return { message: 'This license has expired', description: 'Renew it to restore Pro features. Your site keeps running on the free modules meanwhile.' };
    case 'license_suspended':
      return { message: 'This license is suspended', description: 'Usually an unpaid or reversed payment. Settle it in your account and Pro comes straight back — no re-activation needed.' };
    case 'license_revoked':
    case 'activation_revoked':
      return { message: 'This activation was revoked', description: 'Contact support, or activate a valid key on this site.' };
    case 'token_unreadable':
      return { message: 'This site needs to be re-activated', description: 'The stored activation could not be read — that happens when a site is cloned, migrated or has its security salts rotated. Enter your key again; it does not use up an extra activation.' };
    case 'domain_mismatch':
      return { message: 'This license is activated on another domain', description: 'Deactivate it there, or activate a key that belongs to this site.' };
    case 'activation_limit_reached':
      return { message: 'All activations for this key are in use', description: 'Free a site in your account, or upgrade the license.' };
    default:
      return null;
  }
}

/** A failed call, in words — never the raw error, never a key. */
function describeError(err: ApiError): RowError {
  if (err.status === 0) {
    return { kind: 'network', title: 'Not sent', text: COPY.network };
  }
  if (err.status === 403 && err.code === 'rest_cookie_invalid_nonce') {
    return { kind: 'session', title: 'Session expired', text: COPY.session };
  }
  if (err.status === 503) {
    return { kind: 'unreachable', title: 'Licensing service unreachable', text: COPY.unreachable };
  }
  if (err.status === 429) {
    const after = Number(err.data.retryAfter ?? 0);
    const wait = after > 0 ? ` Next check in about ${Math.max(1, Math.ceil(after / 60))} min.` : '';
    return { kind: 'throttled', title: 'Checked a moment ago', text: (err.message || 'This site was checked a moment ago. Try again shortly.') + wait };
  }
  const known = reasonCopy(String(err.data.reason ?? ''));
  if (known) {
    return { kind: 'refused', title: known.message, text: known.description };
  }
  return { kind: 'refused', title: 'Request refused', text: err.message || 'The request was refused.' };
}

function LicenseRow({ row, rest }: { row: DockLicenseRow; rest: DockBoot['rest'] }) {
  const [lic, setLic] = useState<LicenseState | null>(row.license);
  const [key, setKey] = useState('');
  const [busy, setBusy] = useState<Busy>(null);
  const [confirm, setConfirm] = useState<Confirm>(null);
  const [refused, setRefused] = useState(false);
  const [error, setError] = useState<RowError | null>(null);

  const base = `${row.slug}/v1/license`;

  const run = async (what: Exclude<Busy, null>, call: () => Promise<LicenseState>) => {
    setBusy(what);
    setError(null);
    setConfirm(null);
    try {
      const next = await call();
      setLic(next);
      if (what === 'activate') setKey('');
      if (what === 'deactivate' || what === 'force') setRefused(false);
    } catch (e) {
      const err = e as ApiError;
      // The server would not release the slot: offer the local-only way out
      // rather than pretending the site was disconnected.
      if (what === 'deactivate' && (err.status === 409 || err.status === 503)) {
        setRefused(true);
      } else {
        setError(describeError(err));
      }
    } finally {
      setBusy(null);
    }
  };

  const onActivate = (e: FormEvent) => {
    e.preventDefault();
    const licenseKey = key.trim();
    if (!licenseKey || busy) return;
    void run('activate', () => request<LicenseState>(rest, 'POST', base, { licenseKey }));
  };

  const name = <div className="zpd-lic-name">{row.name}</div>;

  // A plugin whose data is moving to the new names this request: nothing to do but wait.
  if (row.updating) {
    return (
      <div
        className="zpd-lic-row"
        data-testid="dock-license-row"
        data-slug={row.slug}
        data-page={row.page ? '1' : '0'}
        data-kind="updating"
      >
        {name}
        <div className="zpd-lic-body">
          <p className="zpd-lic-note">Updating — this plugin is moving its settings. Reload the page in a moment.</p>
        </div>
      </div>
    );
  }

  // A plugin that booted without License/: nothing to paste, and the row says why.
  if (!row.licensed || !lic) {
    return (
      <div
        className="zpd-lic-row"
        data-testid="dock-license-row"
        data-slug={row.slug}
        data-page={row.page ? '1' : '0'}
        data-kind="none"
      >
        {name}
        <div className="zpd-lic-body">
          {row.edition === 'lite' ? (
            <p className="zpd-lic-note">
              Lite build — Pro keys activate in the Pro build.{' '}
              <a href={ACCOUNT_URL} target="_blank" rel="noreferrer">
                Your account
              </a>
            </p>
          ) : (
            <p className="zpd-lic-note">{PRO_COMING}</p>
          )}
        </div>
      </div>
    );
  }

  const problem = !lic.pro && lic.reason ? reasonCopy(lic.reason) : null;
  const disabled = busy !== null;
  // The licence-change routes need the `zpdock_framework/license_capability` capability:
  // a user without it reads the card but is offered nothing that would 403.
  const canManage = lic.canManage !== false;

  return (
    <div
      className="zpd-lic-row"
      data-testid="dock-license-row"
      data-slug={row.slug}
      data-page={row.page ? '1' : '0'}
      data-kind={lic.licensed ? 'key' : 'input'}
    >
      {name}
      <div className="zpd-lic-body">
        {lic.licensed ? (
          <>
            <div className="zpd-lic-facts">
              {statusTag(lic)}
              <code className="zpd-lic-key">{lic.keyMasked || '••••'}</code>
              <span>{lic.expiresAt ? `Expires ${fmtDate(lic.expiresAt)}` : fmtDate(null)}</span>
              {lic.domain && <span>{lic.domain}</span>}
            </div>
            {canManage ? (
              <div className="zpd-lic-actions">
                {confirm === 'deactivate' ? (
                  <>
                    <span className="zpd-lic-confirm">
                      Deactivate this site? This frees the activation slot so you can use it elsewhere.
                      Pro features turn off here.
                    </span>
                    <button
                      type="button"
                      className="zpd-btn zpd-btn-danger"
                      disabled={disabled}
                      onClick={() => void run('deactivate', () => request<LicenseState>(rest, 'DELETE', base))}
                    >
                      {busy === 'deactivate' ? 'Deactivating…' : 'Deactivate'}
                    </button>
                    <button type="button" className="zpd-btn zpd-btn-ghost" disabled={disabled} onClick={() => setConfirm(null)}>
                      Cancel
                    </button>
                  </>
                ) : (
                  <>
                    <button
                      type="button"
                      className="zpd-btn zpd-btn-ghost"
                      disabled={disabled}
                      onClick={() => void run('verify', () => request<LicenseState>(rest, 'POST', `${base}/verify`, {}))}
                    >
                      {busy === 'verify' ? 'Checking…' : 'Check now'}
                    </button>
                    <button
                      type="button"
                      className="zpd-btn zpd-btn-ghost is-danger"
                      disabled={disabled}
                      onClick={() => setConfirm('deactivate')}
                    >
                      Deactivate
                    </button>
                  </>
                )}
              </div>
            ) : (
              <p className="zpd-lic-note" data-testid="dock-license-managed">
                {COPY.managed}
              </p>
            )}
          </>
        ) : !canManage ? (
          <p className="zpd-lic-note" data-testid="dock-license-managed">
            {COPY.managed}
          </p>
        ) : (
          <form className="zpd-lic-form" onSubmit={onActivate}>
            <input
              className="zpd-lic-input"
              type="text"
              value={key}
              onChange={(e) => setKey(e.target.value)}
              placeholder="LIC1-…"
              aria-label={`${row.name} licence key`}
              data-testid="dock-license-key"
              autoComplete="off"
              spellCheck={false}
              disabled={disabled}
            />
            <button type="submit" className="zpd-btn zpd-btn-primary" disabled={disabled || key.trim() === ''}>
              {busy === 'activate' ? 'Activating…' : 'Activate'}
            </button>
          </form>
        )}

        {refused && canManage && (
          <div className="zpd-lic-msg is-error" data-testid="dock-license-refused">
            <strong>This site was not released</strong>
            <span>
              ZP Dock refused to free the activation, so it is still counted against your license. Try
              again in a moment — or disconnect locally, which turns Pro off here but leaves the slot in
              use until support frees it.
            </span>
            {confirm === 'force' ? (
              <span className="zpd-lic-actions">
                <span className="zpd-lic-confirm">
                  Disconnect anyway? The activation slot stays used until you free it from your account.
                </span>
                <button
                  type="button"
                  className="zpd-btn zpd-btn-danger"
                  disabled={disabled}
                  onClick={() =>
                    void run('force', () => request<LicenseState>(rest, 'DELETE', `${base}?force=1`))
                  }
                >
                  {busy === 'force' ? 'Disconnecting…' : 'Disconnect'}
                </button>
                <button type="button" className="zpd-btn zpd-btn-ghost" disabled={disabled} onClick={() => setConfirm(null)}>
                  Cancel
                </button>
              </span>
            ) : (
              <span className="zpd-lic-actions">
                <button
                  type="button"
                  className="zpd-btn zpd-btn-ghost is-danger"
                  disabled={disabled}
                  onClick={() => setConfirm('force')}
                >
                  Disconnect locally
                </button>
              </span>
            )}
          </div>
        )}

        {error && (
          <div className="zpd-lic-msg is-error" role="alert" data-testid="dock-license-error" data-kind={error.kind}>
            <strong>{error.title}</strong>
            <span>{error.text}</span>
          </div>
        )}

        {/* A check that could not be completed is not a verdict: say so plainly,
            and keep the license state as it was. */}
        {lic.lastError && lic.pro && (
          <div className="zpd-lic-msg is-info">
            <strong>The last license check did not go through</strong>
            <span>
              {lic.lastError === 'rate_limited'
                ? 'ZP Dock asked us to slow down. Pro stays on; the next scheduled check will pick it up.'
                : 'ZP Dock could not be reached. Pro stays on while the offline grace window lasts.'}
            </span>
          </div>
        )}

        {problem && (
          <div className="zpd-lic-msg is-warn" data-testid="dock-license-problem">
            <strong>{problem.message}</strong>
            <span>{problem.description}</span>
            {lic.renewUrl && (
              <a href={lic.renewUrl} target="_blank" rel="noreferrer">
                Renew
              </a>
            )}
          </div>
        )}
      </div>
    </div>
  );
}

export function Licenses({ rows, rest }: { rows: DockLicenseRow[]; rest: DockBoot['rest'] }) {
  if (rows.length === 0) return null;

  return (
    <section className="zpd-lic" aria-labelledby="zpd-lic-heading" data-testid="dock-licenses">
      <div className="zpd-section" id="zpd-lic-heading">
        Licences
      </div>
      <div className="zpd-lic-list">
        {rows.map((row) => (
          <LicenseRow key={row.slug} row={row} rest={rest} />
        ))}
      </div>
    </section>
  );
}
