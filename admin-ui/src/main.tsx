import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { ConfigProvider, App as AntApp } from 'antd';
import { App } from './App';
import { theme } from './theme';
import './styles.css';

// refetchOnWindowFocus stays ON: a WP admin screen is routinely left open while
// the site changes underneath it (another tab, WP-CLI, cron), so coming back to
// the tab should show the truth. It is also what keeps the nonce rotating —
// see the live-refresh chunk in the framework docs.
const queryClient = new QueryClient({
  defaultOptions: { queries: { retry: false, refetchOnWindowFocus: true } },
});

// Only load the mock network layer during standalone dev.
// In the WP build this import is tree-shaken away.
async function enableMocking() {
  if (!import.meta.env.DEV) return;
  const { worker } = await import('./mocks/browser');
  await worker.start({ onUnhandledRequest: 'bypass' });
}

enableMocking().then(() => {
  const el = document.getElementById('zp-security-root');
  if (!el) throw new Error('#zp-security-root not found');
  createRoot(el).render(
    <StrictMode>
      <ConfigProvider theme={theme}>
        <AntApp>
          <QueryClientProvider client={queryClient}>
            <App />
          </QueryClientProvider>
        </AntApp>
      </ConfigProvider>
    </StrictMode>,
  );
});
