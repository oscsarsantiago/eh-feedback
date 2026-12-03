import { useEffect, useRef } from 'react';

// Live updates without a reload: ask the server again every few seconds while the page is open.
// WordPress has no push channel (no WebSockets on ordinary hosting), so this is plain polling:
// - only while the tab is visible (a hidden tab costs the server nothing);
// - at once when the person comes back to the tab;
// - never two checks at the same time, and never while a mouse/finger button is held (dragging).
// The callback decides itself whether to use the answer (see BoardPage: not while saving).

export const LIVE_MS = 10_000;

let pointerDown = false;
let listening = false;
function trackPointer() {
  if (listening || typeof window === 'undefined') return;
  listening = true;
  window.addEventListener('pointerdown', () => (pointerDown = true), true);
  for (const type of ['pointerup', 'pointercancel', 'dragend', 'blur'] as const) window.addEventListener(type, () => (pointerDown = false), true);
}

/** Calls `check` every `ms` while the page is visible (and right away when it becomes visible). */
export function useLive(check: () => Promise<unknown>, enabled = true, ms = LIVE_MS) {
  const latest = useRef(check);
  useEffect(() => {
    latest.current = check;
  }, [check]);

  useEffect(() => {
    if (!enabled) return;
    trackPointer();
    let running = false;
    const run = () => {
      if (running || pointerDown || document.visibilityState !== 'visible') return;
      running = true;
      latest
        .current()
        .catch(() => undefined) // offline for a moment: try again next round, stay quiet
        .finally(() => (running = false));
    };
    const onVisible = () => {
      if (document.visibilityState === 'visible') run();
    };
    const timer = window.setInterval(run, ms);
    document.addEventListener('visibilitychange', onVisible);
    window.addEventListener('focus', run);
    return () => {
      window.clearInterval(timer);
      document.removeEventListener('visibilitychange', onVisible);
      window.removeEventListener('focus', run);
    };
  }, [enabled, ms]);
}
