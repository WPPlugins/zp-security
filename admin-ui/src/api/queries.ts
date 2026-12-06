import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { App } from 'antd';
import { securityApi } from './securityApi';
import type { EventsQuery, IpRuleInput } from './types';

const STATE_KEY = ['zp-security', 'state'] as const;

/**
 * The whole UI hangs off GET /state. (It polled every 2 s while a scan job ran;
 * there is no scanner in this release, so nothing polls — `honest-shells`.)
 */
export function useSecurityState() {
  return useQuery({
    queryKey: STATE_KEY,
    queryFn: securityApi.getState,
  });
}

/** Invalidate state on success, toast on error. */
function useStateMutation<TArgs extends unknown[]>(
  fn: (...args: TArgs) => Promise<unknown>,
  successMessage?: string,
) {
  const qc = useQueryClient();
  const { message } = App.useApp();
  return useMutation({
    mutationFn: (args: TArgs) => fn(...args),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: STATE_KEY });
      if (successMessage) message.success(successMessage);
    },
    onError: (e: Error) => message.error(e.message),
  });
}

export function useSetModule() {
  const m = useStateMutation(
    (module: string, enabled: boolean) => securityApi.setModule(module, enabled),
  );
  return { ...m, set: (module: string, enabled: boolean) => m.mutate([module, enabled]) };
}

export function useSaveModule() {
  const m = useStateMutation(
    (module: string, values: Record<string, unknown>) =>
      securityApi.saveModule(module, values),
    'Saved',
  );
  return {
    ...m,
    save: (module: string, values: Record<string, unknown>) =>
      m.mutate([module, values]),
  };
}

export function useReleaseLockout() {
  const m = useStateMutation(
    (id: number) => securityApi.releaseLockout(id),
    'Lockout cleared',
  );
  return { ...m, release: (id: number) => m.mutate([id]) };
}

// ---- ip-rules ----

const IP_RULES_KEY = ['zp-security', 'ip-rules'] as const;

/**
 * GET /ip-rules — only while the module is live: a locked or OFF module has no
 * routes (404), so the Access tab must not fetch then.
 */
export function useIpRules(enabled: boolean) {
  return useQuery({ queryKey: IP_RULES_KEY, queryFn: securityApi.ipRules, enabled });
}

/** Invalidate the list and /state (its ip_rules counts) after a mutation. */
function useIpRulesInvalidate() {
  const qc = useQueryClient();
  return () => {
    qc.invalidateQueries({ queryKey: IP_RULES_KEY });
    qc.invalidateQueries({ queryKey: STATE_KEY });
  };
}

/** Errors come back to the caller: a 409 self-deny may need a confirm dialog. */
export function useAddIpRule() {
  const invalidate = useIpRulesInvalidate();
  return useMutation({
    mutationFn: (body: IpRuleInput) => securityApi.addIpRule(body),
    onSuccess: invalidate,
  });
}

export function useDeleteIpRule() {
  const invalidate = useIpRulesInvalidate();
  const { message } = App.useApp();
  return useMutation({
    mutationFn: (id: string) => securityApi.deleteIpRule(id),
    onSuccess: () => {
      invalidate();
      message.success('Rule removed');
    },
    onError: (e: Error) => message.error(e.message),
  });
}

export function useBanLockout() {
  const invalidate = useIpRulesInvalidate();
  const { message } = App.useApp();
  return useMutation({
    mutationFn: (id: number) => securityApi.banLockout(id),
    onSuccess: (rule) => {
      invalidate();
      message.success(`${rule.cidr} is now denied`);
    },
    onError: (e: Error) => message.error(e.message),
  });
}

/** Paginated activity log for the Activity tab filters (§7 GET /events). */
export function useEvents(query: EventsQuery) {
  return useQuery({
    queryKey: ['zp-security', 'events', query],
    queryFn: () => securityApi.events(query),
    placeholderData: keepPreviousData,
  });
}

export function useActivateLicense() {
  const qc = useQueryClient();
  const { message } = App.useApp();
  return useMutation({
    mutationFn: (licenseKey: string) => securityApi.activateLicense(licenseKey),
    onSuccess: (s) => {
      qc.invalidateQueries({ queryKey: STATE_KEY });
      s.pro
        ? message.success('License activated — Pro features unlocked')
        : message.warning('License stored, but Pro is not active yet.');
    },
    onError: (e: Error) => message.error(e.message),
  });
}

/**
 * Deactivation can fail: the server refusing to release this site means the slot is
 * still ours, and clearing locally would strand it. The error reaches the card so it
 * can offer "Disconnect anyway".
 */
export function useDeactivateLicense() {
  const qc = useQueryClient();
  const { message } = App.useApp();
  return useMutation({
    mutationFn: (force: boolean = false) => securityApi.deactivateLicense(force),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: STATE_KEY });
      message.success('License deactivated on this site');
    },
    onError: (e: Error) => message.error(e.message),
  });
}

/** "Check now": re-verify against zpdock without burning an activation slot. */
export function useRecheckLicense() {
  const qc = useQueryClient();
  const { message } = App.useApp();
  return useMutation({
    mutationFn: () => securityApi.recheckLicense(),
    onSuccess: (s) => {
      qc.invalidateQueries({ queryKey: STATE_KEY });
      s.pro
        ? message.success('License checked — Pro is active')
        : message.warning('Checked, but Pro is still not active.');
    },
    onError: (e: Error) => message.error(e.message),
  });
}
