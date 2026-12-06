import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { App } from './App';
import './styles.css';

const el = document.getElementById('zp-dock-root');
if (!el) throw new Error('#zp-dock-root not found');

createRoot(el).render(
  <StrictMode>
    <App />
  </StrictMode>,
);
