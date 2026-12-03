// Cloudflare Turnstile: the "are you a real person" check guests pass before sending feedback.
// Cloudflare's script is loaded only when the form opens. The site key is public.

type TurnstileApi = {
  render(el: HTMLElement, opts: Record<string, unknown>): string;
  reset(id: string): void;
  remove(id: string): void;
};

declare global {
  interface Window {
    turnstile?: TurnstileApi;
  }
}

const SCRIPT_URL = 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit';
let loading: Promise<TurnstileApi> | undefined;

function load(): Promise<TurnstileApi> {
  loading ??= new Promise<TurnstileApi>((resolve, reject) => {
    if (window.turnstile) return resolve(window.turnstile);
    const s = document.createElement('script');
    s.src = SCRIPT_URL;
    s.async = true;
    s.onload = () => (window.turnstile ? resolve(window.turnstile) : reject(new Error('turnstile missing')));
    s.onerror = () => {
      loading = undefined; // allow another try later
      reject(new Error('turnstile blocked'));
    };
    document.head.appendChild(s);
  });
  return loading;
}

export type TurnstileHandle = { reset(): void; remove(): void };

export async function mountTurnstile(
  container: HTMLElement,
  siteKey: string,
  on: { token(t: string): void; lost(): void; error(): void },
): Promise<TurnstileHandle> {
  const api = await load();
  const id = api.render(container, {
    sitekey: siteKey,
    appearance: 'interaction-only', // invisible unless Cloudflare needs the person to do something
    size: 'flexible',
    callback: (t: string) => on.token(t),
    'expired-callback': () => on.lost(),
    'timeout-callback': () => on.lost(),
    'error-callback': () => on.error(),
  });
  return { reset: () => api.reset(id), remove: () => api.remove(id) };
}
