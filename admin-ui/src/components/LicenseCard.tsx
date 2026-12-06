import { useState } from 'react';
import { Alert, Button, Input, Popconfirm, Space, Tag } from 'antd';
import {
  CheckCircleOutlined,
  CrownOutlined,
  KeyOutlined,
  ReloadOutlined,
} from '@ant-design/icons';
import type { LicenseState } from '../api/types';
import {
  useActivateLicense,
  useDeactivateLicense,
  useRecheckLicense,
} from '../api/queries';

// Copied from zp-speed's License card — same framework License block, same
// activation/deactivation REST. Only the product name differs.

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
    return <Tag color="orange">Active — offline grace</Tag>;
  }
  if (lic.pro) {
    return (
      <Tag color="green" icon={<CheckCircleOutlined />}>
        Active
      </Tag>
    );
  }
  switch (lic.status) {
    case 'expired':
      return <Tag color="red">Expired</Tag>;
    case 'suspended':
      return <Tag color="volcano">Suspended</Tag>;
    case 'revoked':
      return <Tag color="red">Revoked</Tag>;
    case 'invalid':
      return <Tag color="red">Invalid</Tag>;
    default:
      return <Tag>Free</Tag>;
  }
}

/**
 * The unlicensed summary line. Built from `proFeaturesInBuild()` (pages/Pro.tsx)
 * so it can only name what this build carries — until 2026-10-29 it was a fixed
 * string promising authenticator 2FA (Free since 2026-10-24), plugin/theme scans
 * and scheduled reports, none of which this build has.
 */
export function proSummary(names: string[]): string {
  return names.length === 0
    ? 'No Pro features ship in this version yet.'
    : `Pro adds: ${names.join(', ')}.`;
}

/** In place of the change buttons when this user may not change the licence — the
 *  same words as the ZP Dock Licences row and zp-speed's card, its own test id. */
function ManagedLine() {
  return (
    <span className="zp-help" data-testid="zp-license-managed">
      Licence managed by the site owner
    </span>
  );
}

export function LicenseCard({ lic, proNames }: { lic: LicenseState; proNames: string[] }) {
  // Framework 0.5.0: may *this* user change the licence? Absent means an older
  // framework copy answered, whose routes still take manage_options — so true.
  // When false the controls go and the facts stay (hidden, never disabled).
  const canManage = lic.canManage !== false;
  const activate = useActivateLicense();
  const deactivate = useDeactivateLicense();
  const recheck = useRecheckLicense();
  const [key, setKey] = useState('');
  const [refused, setRefused] = useState(false);

  const onDeactivate = (force: boolean) =>
    deactivate.mutate(force, {
      onSuccess: () => setRefused(false),
      // The server would not release the slot — offer the local-only way out
      // instead of pretending the site was disconnected.
      onError: () => setRefused(true),
    });

  const onActivate = () =>
    activate.mutate(key.trim(), { onSuccess: () => setKey('') });

  return (
    <>
      <div className="zp-card">
        <div className="zp-card-head">
          <div className="zp-card-head-l">
            <span className="zp-icon">
              <CrownOutlined />
            </span>
            <div>
              <div className="zp-card-title">
                ZP Security Pro {statusTag(lic)}
              </div>
              <div className="zp-card-desc">
                {lic.licensed
                  ? `Licensed to ${lic.domain || 'this site'}`
                  : proSummary(proNames)}
              </div>
            </div>
          </div>
        </div>

        {lic.licensed ? (
          <>
            <div className="zp-field">
              <div className="zp-field-main">
                <div className="zp-field-label">License key</div>
              </div>
              <div className="zp-field-control">
                <code>{lic.keyMasked || '••••'}</code>
              </div>
            </div>
            <div className="zp-field">
              <div className="zp-field-main">
                <div className="zp-field-label">Expires</div>
              </div>
              <div className="zp-field-control">{fmtDate(lic.expiresAt)}</div>
            </div>
            <div className="zp-card-foot">
              {canManage ? (
                <Space>
                  {/* The recovery path: a site whose scheduled check is broken, or
                      whose last check was rate-limited, can ask right now. */}
                  <Button
                    icon={<ReloadOutlined />}
                    loading={recheck.isPending}
                    onClick={() => recheck.mutate()}
                  >
                    Check now
                  </Button>
                  <Popconfirm
                    title="Deactivate this site?"
                    description="This frees the activation slot so you can use it elsewhere. Pro features turn off here."
                    okText="Deactivate"
                    onConfirm={() => onDeactivate(false)}
                  >
                    <Button danger loading={deactivate.isPending}>
                      Deactivate
                    </Button>
                  </Popconfirm>
                </Space>
              ) : (
                <ManagedLine />
              )}
            </div>
          </>
        ) : canManage ? (
          <>
            <div className="zp-field">
              <div className="zp-field-main">
                <div className="zp-field-label">Enter your license key</div>
                <div className="zp-field-help">
                  From your ZP Dock order, in the form{' '}
                  <code>LIC1-XXXXXXXXXXXX-…</code>.
                </div>
              </div>
              <div className="zp-field-control">
                <Input
                  value={key}
                  onChange={(e) => setKey(e.target.value)}
                  onPressEnter={onActivate}
                  placeholder="LIC1-…"
                  prefix={<KeyOutlined />}
                  style={{ width: 340 }}
                  autoComplete="off"
                />
              </div>
            </div>
            <div className="zp-card-foot">
              <Button
                type="primary"
                icon={<CrownOutlined />}
                loading={activate.isPending}
                disabled={key.trim().length === 0}
                onClick={onActivate}
              >
                Activate
              </Button>
            </div>
          </>
        ) : (
          <div className="zp-card-foot">
            <ManagedLine />
          </div>
        )}
      </div>

      {refused && (
        <Alert
          type="error"
          showIcon
          style={{ borderRadius: 12 }}
          title="This site was not released"
          description="ZP Dock refused to free the activation, so it is still counted against your license. Try again in a moment — or disconnect locally, which turns Pro off here but leaves the slot in use until support frees it."
          action={
            <Popconfirm
              title="Disconnect anyway?"
              description="The activation slot stays used until you free it from your account."
              okText="Disconnect"
              onConfirm={() => onDeactivate(true)}
            >
              <Button size="small" danger loading={deactivate.isPending}>
                Disconnect anyway
              </Button>
            </Popconfirm>
          }
        />
      )}

      {/* A check that could not be completed is not a verdict. */}
      {lic.lastError && lic.pro && (
        <Alert
          type="info"
          showIcon
          style={{ borderRadius: 12 }}
          title="The last license check did not go through"
          description={
            lic.lastError === 'rate_limited'
              ? 'ZP Dock asked us to slow down. Pro stays on; the next scheduled check will pick it up.'
              : 'ZP Dock could not be reached. Pro stays on while the offline grace window lasts.'
          }
        />
      )}

      {!lic.pro && lic.reason && (
        <Alert
          type="warning"
          showIcon
          style={{ borderRadius: 12 }}
          title={
            lic.reason === 'license_suspended'
              ? 'This license is suspended'
              : lic.reason === 'token_unreadable'
                ? 'This site needs to be re-activated'
                : 'Pro is not active'
          }
          description={
            lic.reason === 'license_expired'
              ? 'This license has expired. Renew it to restore Pro features.'
              : lic.reason === 'license_suspended'
                ? 'Usually an unpaid or reversed payment. Settle it in your account and Pro comes straight back — no re-activation needed.'
                : lic.reason === 'token_unreadable'
                  ? 'The stored activation could not be read — that happens when a site is cloned, migrated or has its salts rotated. Enter your key again; it does not use up an extra activation.'
                  : lic.reason === 'license_revoked' || lic.reason === 'activation_revoked'
                    ? 'This activation was revoked. Contact support or re-activate with a valid key.'
                    : `Could not activate: ${lic.reason}.`
          }
          action={
            lic.renewUrl ? (
              <Button size="small" type="primary" href={lic.renewUrl} target="_blank" rel="noreferrer">
                Renew
              </Button>
            ) : undefined
          }
        />
      )}
    </>
  );
}
