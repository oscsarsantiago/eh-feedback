// WordPress build: settings come from a JSON block the plugin prints on the page
// (Eh_Feedback_Dashboard::config), never from the build. Only this site's own addresses are accepted.

export type WpConfig = {
  /** REST address of the plugin, with a trailing slash, e.g. https://example.com/wp-json/eh-feedback/v1/ */
  root: string;
  /** WordPress REST nonce: proves the request comes from a page this person is looking at. */
  nonce: string;
  user: { id: string; name: string };
  login: string;
  /** admin-ajax.php, used only to get a fresh nonce when a page was left open for hours. */
  ajax: string;
  /** The support note (team and owners only; null for everyone else, or while dismissed). */
  support?: SupportNote | null;
  /** The plugin's settings page on this site (owners only; empty otherwise). */
  settings?: string;
};

/** The small coffee card: words, an https link, and the dismiss form (admin-post.php on this site). */
export type SupportNote = { text: string; label: string; url: string; dismiss: { url: string; action: string; nonce: string } };

/** The support note, checked: plain words, an https link, and a dismiss form posting to this site only. */
export function readSupport(v: unknown): SupportNote | null {
  if (!v || typeof v !== 'object') return null;
  const o = v as Record<string, unknown>;
  const d = (o.dismiss ?? {}) as Record<string, unknown>;
  const text = typeof o.text === 'string' ? o.text.slice(0, 300) : '';
  const label = typeof o.label === 'string' ? o.label.slice(0, 80) : '';
  let url = '';
  try {
    const u = new URL(typeof o.url === 'string' ? o.url : '');
    if (u.protocol === 'https:') url = u.href;
  } catch {
    url = '';
  }
  const action = typeof d.action === 'string' && /^[a-z0-9_]{1,60}$/.test(d.action) ? d.action : '';
  const nonce = typeof d.nonce === 'string' && /^[A-Za-z0-9]{6,32}$/.test(d.nonce) ? d.nonce : '';
  if (!text || !label || !url || !action || !nonce || !sameSite(d.url)) return null;
  return { text, label, url, dismiss: { url: new URL(d.url as string, window.location.href).href, action, nonce } };
}

export const CONFIG_ELEMENT_ID = 'eh-feedback-dashboard-config';

function sameSite(url: unknown): url is string {
  if (typeof url !== 'string') return false;
  try {
    return new URL(url, window.location.href).origin === window.location.origin;
  } catch {
    return false;
  }
}

/** Reads and checks the JSON block. null = missing or not trustworthy (the screen then says so). */
export function readWpConfig(doc: Document = document): WpConfig | null {
  const el = doc.getElementById(CONFIG_ELEMENT_ID);
  if (!el?.textContent) return null;
  let raw: unknown;
  try {
    raw = JSON.parse(el.textContent);
  } catch {
    return null;
  }
  if (typeof raw !== 'object' || raw === null) return null;
  const r = raw as Record<string, unknown>;
  const user = r.user as Record<string, unknown> | undefined;
  if (!sameSite(r.root) || typeof r.nonce !== 'string' || !r.nonce || typeof user?.id !== 'string' || typeof user.name !== 'string') return null;
  if (typeof r.login !== 'string' || !/^https?:\/\//i.test(r.login)) return null;
  return {
    root: r.root.endsWith('/') ? r.root : `${r.root}/`,
    nonce: r.nonce,
    user: { id: user.id, name: user.name },
    login: r.login,
    ajax: sameSite(r.ajax) ? r.ajax : '',
    support: readSupport(r.support),
    settings: sameSite(r.settings) ? r.settings : '',
  };
}

const empty: WpConfig = { root: '', nonce: '', user: { id: '', name: '' }, login: '', ajax: '', support: null };

/** The live settings (the nonce can be renewed). Tests replace it with setWpConfig(). */
export const wp: WpConfig = readWpConfig() ?? { ...empty };

export function setWpConfig(next: WpConfig | null): void {
  Object.assign(wp, next ?? empty);
}

// Same names the hosted build uses, so screens that read `config` keep working unchanged.
export const config = {
  supabaseUrl: '',
  supabaseAnonKey: '',
  get apiUrl(): string {
    return wp.root.replace(/\/+$/, '');
  },
};

export function currentConfigProblem(): string | null {
  return wp.root && wp.nonce && wp.user.id
    ? null
    : 'The feedback board could not start: this page did not get its settings from WordPress. Reload the page, or log in again.';
}

/** The support note (WordPress build only). */
export function supportNote(): SupportNote | null {
  return wp.support ?? null;
}

/** The plugin's settings page, for the owners who may change it (else null). */
export function settingsUrl(): string | null {
  return wp.settings || null;
}
