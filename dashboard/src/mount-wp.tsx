import { StrictMode } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { App } from './App-wp';
import css from './styles.css?inline';

function addStyles(shadow: ShadowRoot): void {
  try {
    // A constructable style sheet is not an inline <style>, so a site's strict CSP does not block it.
    const sheet = new CSSStyleSheet();
    sheet.replaceSync(css);
    shadow.adoptedStyleSheets = [sheet];
  } catch {
    const style = document.createElement('style');
    style.textContent = css;
    shadow.appendChild(style);
  }
}

/**
 * In wp-admin, keeps `--eh-wp-menu` on the app set to the width of the left admin menu (160px,
 * 36px when folded, 0 when WordPress hides it on small screens), so the ticket panel and the
 * enlarged picture start to the right of it instead of under it.
 */
function trackAdminMenu(app: HTMLElement): void {
  const menu = document.getElementById('adminmenuback') ?? document.getElementById('adminmenuwrap');
  if (!menu || typeof ResizeObserver === 'undefined') return;
  const update = () => {
    const box = menu.getBoundingClientRect();
    // Only a menu on the left edge (not a right-to-left admin) pushes the panel.
    const width = box.width > 0 && box.left < 1 ? Math.round(box.right) : 0;
    app.style.setProperty('--eh-wp-menu', `${width}px`);
  };
  update();
  new ResizeObserver(update).observe(menu);
  window.addEventListener('resize', update);
}

/**
 * Draws the dashboard inside a Shadow DOM on the given element: the theme's styles cannot reach
 * it, and ours cannot leak out into the theme or into wp-admin.
 */
export function mountDashboard(host: HTMLElement): Root {
  const shadow = host.shadowRoot ?? host.attachShadow({ mode: 'open' });
  addStyles(shadow);
  const app = document.createElement('div');
  app.className = 'eh-app';
  shadow.appendChild(app);
  trackAdminMenu(app);
  const root = createRoot(app);
  root.render(
    <StrictMode>
      <App />
    </StrictMode>,
  );
  return root;
}
