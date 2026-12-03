// Entry point. Hosted: <script src=".../widget.js" data-project="pk_..." data-turnstile-site-key="..." async></script>
// WordPress plugin build (__EH_WP__): settings come from the plugin's JSON block (see wp.ts).
// Adds one element to the page (closed Shadow DOM) and listens for errors. No globals are created.
import { hostedBackend, wpBackend, type Backend } from './backend';
import { ConsoleBuffer, installConsoleCapture } from './console-buffer';
import { readConfig } from './config';
import { HOST_TAG, Widget } from './ui';
import { loadRecorder, recordingWanted, rememberLink } from './recorder-link';
import { readWpConfig } from './wp';

function backend(): { backend: Backend; turnstile: string; recorder: string } | { error: string } {
  if (__EH_WP__) {
    const wp = readWpConfig(document, location.href);
    if ('error' in wp) return wp;
    // W4b: record only when the owner's mode says so for this page view (see recorder-link.ts).
    rememberLink(document, location);
    const record = wp.config.recorder && recordingWanted(wp.config.record, location.search, document.cookie);
    return { backend: wpBackend(wp.config), turnstile: '', recorder: record ? wp.config.recorder : '' };
  }
  const script = (document.currentScript as HTMLScriptElement | null) ?? document.querySelector<HTMLScriptElement>('script[data-project]');
  const result = readConfig(script, location.href);
  return 'error' in result ? result : { backend: hostedBackend(result.config), turnstile: result.config.turnstileSiteKey, recorder: '' };
}

function start(): void {
  if (document.querySelector(HOST_TAG)) return; // the script was included twice
  const result = backend();
  if ('error' in result) {
    console.warn(`[Eh? Feedback] not started: ${result.error}`);
    return;
  }
  const errors = new ConsoleBuffer();
  installConsoleCapture(window, errors);
  const mount = () => {
    const widget = new Widget(result.backend, errors, result.turnstile);
    // WordPress mode (W4b): the 15 s screen recorder, only when the plugin gave its address.
    if (__EH_WP__ && result.recorder) {
      void loadRecorder(result.recorder).then((rec) => {
        if (rec) widget.useRecorder(rec);
      });
    }
  };
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', mount, { once: true });
  else mount();
}

try {
  start();
} catch (e) {
  console.warn('[Eh? Feedback] could not start', e); // never break the client's page
}
