import { useCallback, useEffect, useRef, useState } from 'react';

/**
 * Keep the active nav tab in sync with the `tab` query-string param so the
 * page reopens on the same tab (e.g. admin.php?page=zp-backup&tab=schedule).
 * Mirrors zp-speed/admin-ui/src/useTabParam.ts.
 */
export function useTabParam<T extends string>(
  valid: readonly T[],
  fallback: T,
): [T, (next: T) => void] {
  const validRef = useRef(valid);
  validRef.current = valid;
  const fallbackRef = useRef(fallback);
  fallbackRef.current = fallback;

  const read = useCallback((): T => {
    const raw = new URLSearchParams(window.location.search).get('tab');
    return raw && (validRef.current as readonly string[]).includes(raw)
      ? (raw as T)
      : fallbackRef.current;
  }, []);

  const [tab, setTab] = useState<T>(read);

  const select = useCallback((next: T) => {
    setTab(next);
    const params = new URLSearchParams(window.location.search);
    params.set('tab', next);
    window.history.replaceState(
      window.history.state,
      '',
      `${window.location.pathname}?${params.toString()}${window.location.hash}`,
    );
  }, []);

  useEffect(() => {
    const onPop = () => setTab(read());
    window.addEventListener('popstate', onPop);
    return () => window.removeEventListener('popstate', onPop);
  }, [read]);

  return [tab, select];
}
