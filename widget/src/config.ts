// Settings come from the script tag. Everything here is public; the widget holds no secrets.
//   <script src="https://.../widget.js" data-project="pk_..." data-turnstile-site-key="0x..." async></script>
// Optional: data-api="https://api.example.com" (defaults to the address the script was loaded from).

export type Config = { project: string; api: string; turnstileSiteKey: string };

const PROJECT_RE = /^pk_[0-9a-f]{32}$/;
const LOCAL_HOST_RE = /^(localhost|127\.0\.0\.1|\[::1\])$|\.(localhost|test)$/;

export function readConfig(script: HTMLScriptElement | null, pageHref: string): { config: Config } | { error: string } {
  if (!script) return { error: 'script tag not found' };
  const project = (script.dataset.project ?? '').trim();
  if (!PROJECT_RE.test(project)) return { error: 'data-project is missing or not a valid project key' };

  let api: URL;
  try {
    api = new URL(script.dataset.api?.trim() || new URL(script.src || '', pageHref).origin);
  } catch {
    return { error: 'data-api is not a valid address' };
  }
  const secure = api.protocol === 'https:' || (api.protocol === 'http:' && LOCAL_HOST_RE.test(api.hostname));
  if (!secure) return { error: 'data-api must be an https address' };

  return { config: { project, api: api.origin, turnstileSiteKey: (script.dataset.turnstileSiteKey ?? '').trim() } };
}
