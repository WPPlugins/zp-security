import { Fragment } from 'react';
import { Button, Switch } from 'antd';
import {
  AuditOutlined,
  LockOutlined,
  RightOutlined,
  SafetyOutlined,
} from '@ant-design/icons';
import type { SecurityState } from '../api/types';
import { useSaveModule, useSetModule } from '../api/queries';
import {
  GROUP_LABELS,
  MODULES,
  MODULE_TWEAKS,
  type ModuleGroup,
} from '../catalog/modules';
import { SectionTitle } from '../components/SectionTitle';
import { StatCard } from '../components/StatCard';
import { ModuleRow } from '../components/ModuleRow';
import { SuiteCrossSell } from '../components/SuiteCrossSell';
import type { NavKey } from '../App';

const GROUP_ORDER: ModuleGroup[] = ['hardening', 'login', 'access', 'monitoring'];

export function Overview({
  state,
  onNavigate,
}: {
  state: SecurityState;
  onNavigate: (tab: NavKey) => void;
}) {
  const setModule = useSetModule();
  const save = useSaveModule();
  // Lock and hold states come from the server (`Registry::describe()`), never
  // from `pro && !license.pro` here — the registry is what decides what runs.
  const metaOf = (id: string) => state.modules.find((m) => m.id === id);

  /** This tweak's switch is the one currently saving. */
  const savingTweak = (moduleId: string, key: string) =>
    save.isPending &&
    save.variables?.[0] === moduleId &&
    key in ((save.variables?.[1] ?? {}) as Record<string, unknown>);

  const s = state.summary;

  return (
    <>
      <div className="zp-stats">
        <StatCard
          icon={<SafetyOutlined />}
          tint="blue"
          label="Hardening active"
          value={`${s.hardening_active}/${s.hardening_total}`}
          sub="protective tweaks enforced"
        />
        <StatCard
          icon={<LockOutlined />}
          tint={s.active_lockouts > 0 ? 'purple' : 'green'}
          label="Active lockouts"
          value={s.active_lockouts}
          sub={s.active_lockouts > 0 ? 'IPs blocked right now' : 'no blocked logins'}
        />
        <StatCard
          icon={<AuditOutlined />}
          tint={s.events_peak_severity >= 2 ? 'purple' : 'green'}
          label="Events today"
          value={s.events_today}
          sub="in the last 24 hours"
        />
      </div>

      {GROUP_ORDER.map((group) => {
        // Only modules present in this build: the catalog may know more.
        const mods = MODULES.filter((m) => m.group === group && metaOf(m.id));
        if (mods.length === 0) return null;
        return (
          <div key={group} style={{ marginBottom: 20 }}>
            <SectionTitle>{GROUP_LABELS[group]}</SectionTitle>
            <div className="zp-card">
              {mods.map((info) => {
                const meta = metaOf(info.id)!;
                const locked = !!meta.locked;
                const held = !locked && (meta.blocked?.length ?? 0) > 0;
                const enabled = meta.enabled;
                const live = enabled && !locked && !held;
                const tweaks = MODULE_TWEAKS[info.id] ?? [];
                const values = (state.settings[info.id] ?? {}) as Record<string, unknown>;
                return (
                  <Fragment key={info.id}>
                    <ModuleRow
                      icon={info.icon}
                      title={info.title}
                      desc={info.desc}
                      enabled={enabled}
                      pro={!!meta.pro}
                      locked={locked}
                      blocked={meta.blocked}
                      onUnlock={() => onNavigate('pro')}
                      loading={
                        setModule.isPending &&
                        setModule.variables?.[0] === info.id
                      }
                      onToggle={(next) => setModule.set(info.id, next)}
                      extra={
                        info.configTab && live ? (
                          <Button
                            type="link"
                            size="small"
                            style={{ paddingInline: 0, height: 'auto', marginTop: 2 }}
                            onClick={() => onNavigate(info.configTab as NavKey)}
                          >
                            Configure <RightOutlined style={{ fontSize: 10 }} />
                          </Button>
                        ) : undefined
                      }
                    />
                    {live &&
                      tweaks.map((t) => (
                        <div className="zp-field zp-subfield" key={t.key}>
                          <div className="zp-field-main">
                            <div className="zp-field-label">{t.label}</div>
                            <div className="zp-field-help">{t.help}</div>
                          </div>
                          <div className="zp-field-control">
                            <Switch
                              size="small"
                              checked={Boolean(values[t.key])}
                              loading={savingTweak(info.id, t.key)}
                              onChange={(on) => save.save(info.id, { [t.key]: on })}
                            />
                          </div>
                        </div>
                      ))}
                  </Fragment>
                );
              })}
            </div>
          </div>
        );
      })}

      <SuiteCrossSell apps={window.zpdockSecurity?.suite} />
    </>
  );
}
