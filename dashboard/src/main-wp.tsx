import { mountDashboard } from './mount-wp';

// WordPress plugin build: starts on the box the shortcode / wp-admin page printed.
const host = document.getElementById('eh-feedback-root');
if (host && !host.shadowRoot) mountDashboard(host);
