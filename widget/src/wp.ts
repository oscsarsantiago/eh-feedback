// WordPress mode: the widget is shipped inside the Eh? Feedback plugin and talks only to the site's own
// REST routes (docs/widget-api.md, "WordPress variant"). The plugin prints its settings as a JSON block:
//   <script type="application/json" id="eh-feedback-config">{"session":"…","tickets":"…","nonce":"…","login":"…","ajax":"…"}</script>
// Every address must be on the page's own site: the widget never sends anything anywhere else.
import { ApiError, errorCode, type Transport } from './api';
import { GENERAL, parseConfig, type FormType } from './form-types';

export const CONFIG_ID = 'eh-feedback-config';

export type WpConfig = {
  /** GET: who is sending, ticket types, the guest form token. */
  session: string;
  /** POST: create a ticket. */
  tickets: string;
  /** WordPress REST nonce ('' when the page was made for a logged-out visitor). */
  nonce: string;
  /** WordPress login page. */
  login: string;
  /** admin-ajax.php, only used to renew an expired nonce. */
  ajax: string;
  /** The screen recorder file (W4b). '' = do not record (the plugin decides who may). */
  recorder: string;
  /** When to record (owner's setting): 'link' = only after a ?feedback=1 link (default), 'everyone' = always. */
  record: 'link' | 'everyone';
};

/** Team members only (0.13.3): who else is on the team, and the "to do what" words. */
export type TeamInfo = { people: { id: string; name: string; you: boolean }[]; actions: string[]; columns: { id: string; name: string }[] };

export type WpSession = {
  loggedIn: boolean;
  name: string;
  canSubmit: boolean;
  guestsEnabled: boolean;
  formToken: string;
  types: FormType[];
  team: TeamInfo | null;
};

/** The team part of the session, read defensively (anything odd: no team extras). */
export function parseTeam(raw: unknown): TeamInfo | null {
  if (typeof raw !== 'object' || raw === null) return null;
  const o = raw as Record<string, unknown>;
  if (!Array.isArray(o.people) || !Array.isArray(o.actions)) return null;
  const people = o.people
    .filter((p): p is Record<string, unknown> => typeof p === 'object' && p !== null && typeof (p as Record<string, unknown>).id === 'string' && /^[1-9][0-9]{0,18}$/.test((p as Record<string, unknown>).id as string))
    .slice(0, 200)
    .map((p) => ({ id: p.id as string, name: typeof p.name === 'string' ? p.name.slice(0, 120) : '', you: p.you === true }));
  const actions = o.actions.filter((a): a is string => typeof a === 'string' && /^[a-z_]{1,20}$/.test(a)).slice(0, 20);
  // 0.14.3: the board's columns for "Status" (older plugins send none: the field is then left out).
  const columns = (Array.isArray(o.columns) ? o.columns : [])
    .filter((c): c is Record<string, unknown> => typeof c === 'object' && c !== null && typeof (c as Record<string, unknown>).id === 'string' && /^[0-9a-f-]{36}$/.test((c as Record<string, unknown>).id as string))
    .slice(0, 100)
    .map((c) => ({ id: c.id as string, name: typeof c.name === 'string' ? c.name.slice(0, 120) : '' }));
  return { people, actions, columns };
}

const NONCE_RE = /^[0-9a-f]{10}$/;

/** An address on the same site as the page (https, or http on a local development host), else null. */
export function sameSite(raw: unknown, pageHref: string): string | null {
  if (typeof raw !== 'string' || raw.length === 0 || raw.length > 2048) return null;
  try {
    const page = new URL(pageHref);
    const u = new URL(raw, page);
    // Same scheme, host and port as the page. (A site without https is plain http on both sides.)
    if (u.origin !== page.origin || (u.protocol !== 'https:' && u.protocol !== 'http:')) return null;
    return u.toString();
  } catch {
    return null;
  }
}

export function readWpConfig(doc: Document, pageHref: string): { config: WpConfig } | { error: string } {
  const el = doc.getElementById(CONFIG_ID);
  if (!el || el.tagName !== 'SCRIPT' || (el as HTMLScriptElement).type !== 'application/json') return { error: 'settings block not found' };
  let raw: Record<string, unknown>;
  try {
    raw = JSON.parse(el.textContent ?? '') as Record<string, unknown>;
  } catch {
    return { error: 'settings are not valid JSON' };
  }
  if (typeof raw !== 'object' || raw === null) return { error: 'settings are not valid' };
  const session = sameSite(raw.session, pageHref);
  const tickets = sameSite(raw.tickets, pageHref);
  if (!session || !tickets) return { error: 'addresses must be on this website' };
  // Login and admin-ajax live under WordPress' own address, which can differ from the site's (rare). Then the
  // widget simply goes without the "Log in" button / nonce renewal instead of sending anything elsewhere.
  const login = sameSite(raw.login, pageHref) ?? '';
  const ajax = sameSite(raw.ajax, pageHref) ?? '';
  // The recorder runs on the page: like the widget itself it must come from this same site.
  const recorder = sameSite(raw.recorder, pageHref) ?? '';
  const nonce = typeof raw.nonce === 'string' && NONCE_RE.test(raw.nonce) ? raw.nonce : '';
  // Anything but an explicit "everyone" means the careful default.
  const record = raw.record === 'everyone' ? 'everyone' : 'link';
  return { config: { session, tickets, nonce, login, ajax, recorder, record } };
}

/** Requests to WordPress: the login cookie (same site only) plus the REST nonce when there is one. */
export function wpTransport(cfg: WpConfig): Transport {
  return { credentials: 'same-origin', headers: cfg.nonce ? { 'X-WP-Nonce': cfg.nonce } : {} };
}

/** The login page, coming back to this page afterwards. Null if the site's login is on another address. */
export function loginUrl(cfg: WpConfig, pageHref: string): string | null {
  if (!cfg.login) return null;
  const u = new URL(cfg.login);
  u.searchParams.set('redirect_to', pageHref.split('#')[0] ?? pageHref);
  return u.toString();
}

export function parseSession(data: unknown): WpSession | null {
  if (typeof data !== 'object' || data === null) return null;
  const o = data as Record<string, unknown>;
  if (typeof o.logged_in !== 'boolean') return null;
  return {
    loggedIn: o.logged_in,
    name: typeof o.name === 'string' ? o.name.slice(0, 120) : '',
    canSubmit: o.can_submit === true,
    guestsEnabled: o.guests_enabled === true,
    formToken: typeof o.form_token === 'string' ? o.form_token.slice(0, 512) : '',
    types: o.types === undefined ? [GENERAL] : parseConfig({ types: o.types }),
    team: parseTeam(o.team),
  };
}

async function getSession(cfg: WpConfig, doFetch: typeof fetch): Promise<Response> {
  return doFetch(cfg.session, { ...wpTransport(cfg), referrerPolicy: 'no-referrer', signal: AbortSignal.timeout(8000) });
}

/**
 * Who is sending. A page kept in a cache can hold an old nonce: WordPress then answers
 * rest_cookie_invalid_nonce. Ask WordPress for a fresh one (works while logged in); failing that,
 * continue without it (= as a logged-out visitor). Changes cfg.nonce in place.
 */
export async function fetchSession(cfg: WpConfig, doFetch: typeof fetch = fetch): Promise<WpSession> {
  let res: Response;
  try {
    // A page cache can serve the logged-out copy (no nonce) to someone who is logged in. Without a nonce
    // WordPress ignores their login for REST, so they would be told to log in, or sent as a guest. Ask
    // for a nonce first: WordPress gives one only to logged-in people, so guests carry on as before.
    if (!cfg.nonce) cfg.nonce = await renewNonce(cfg, doFetch);
    res = await getSession(cfg, doFetch);
    if (res.status === 403 && cfg.nonce && (await errorCode(res.clone())) === 'rest_cookie_invalid_nonce') {
      cfg.nonce = await renewNonce(cfg, doFetch);
      res = await getSession(cfg, doFetch);
    }
  } catch {
    throw new ApiError(0, 'network');
  }
  if (!res.ok) throw new ApiError(res.status, await errorCode(res));
  const session = parseSession(await res.json().catch(() => null));
  if (!session) throw new ApiError(res.status, 'bad_response');
  return session;
}

/** WordPress' own "give me a fresh REST nonce" (admin-ajax.php?action=rest-nonce). '' if not logged in. */
export async function renewNonce(cfg: WpConfig, doFetch: typeof fetch = fetch): Promise<string> {
  if (!cfg.ajax) return '';
  try {
    const u = new URL(cfg.ajax);
    u.searchParams.set('action', 'rest-nonce');
    const res = await doFetch(u.toString(), { credentials: 'same-origin', referrerPolicy: 'no-referrer' });
    const text = res.ok ? (await res.text()).trim() : '';
    return NONCE_RE.test(text) ? text : '';
  } catch {
    return '';
  }
}
