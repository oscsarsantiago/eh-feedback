// Cleans a screen recording before it is replayed. A recording is a copy of someone's page, sent by
// their browser: it is untrusted, and whoever sent it could have crafted it by hand.
//
// This is the second wall. The first is where the replay runs: a frame without "allow-same-origin"
// (its own empty origin: no access to the site, its cookies or the nonce), inside it rrweb's replay
// frame without "allow-scripts" (nothing from the recording can run), and a security policy that
// blocks every request except pictures and fonts from the site itself (Eh_Feedback_Recordings).
//
// Here, on top of that:
// - only the event kinds we record, with the expected shape; at most MAX_EVENTS;
// - elements that can run code or load other pages are removed (script, iframe, object, embed,
//   base, meta refresh, link other than stylesheets, ...);
// - event-handler attributes (on...), srcdoc and javascript: addresses are removed;
// - every address (src, href, srcset, CSS url()) must be a picture/font folder of the site itself
//   (wp-content, uploads, wp-includes: the paths the plugin prints), a #fragment or a data:
//   picture. Query strings and fragments are cut off. Anything else is emptied, and CSS @import is
//   removed. So a hand-made recording can't make the viewer's browser call other site addresses
//   (wp-admin actions, login links, REST routes) when it is played.

export const MAX_EVENTS = 50_000;

export type RecEvent = { type: number; data: Record<string, unknown>; timestamp: number };

type Node = Record<string, unknown> & { type?: unknown; tagName?: unknown; attributes?: unknown; childNodes?: unknown; textContent?: unknown };

/** Element kinds that never appear in a replay. */
const DROP_TAGS = new Set([
  'script',
  'noscript',
  'iframe',
  'frame',
  'frameset',
  'object',
  'embed',
  'applet',
  'portal',
  'fencedframe',
  'base',
  'template',
  // SVG animation elements can rewrite another element's attributes (for example its href) while
  // the page plays, after this cleaning ran (W6).
  'set',
  'animate',
]);

/** Server-side script files: never requested by a replay, whatever folder they are in (W6). */
const SCRIPT_FILE = /\.(php\d?|phtml|phar)(\/|$)/i;

/**
 * A CSS name (function or @rule) written with backslash escapes, for example `\75 rl(` (= `url(`)
 * or `@\69mport` (= `@import`). Browsers read the escapes, so the plain-text checks below would
 * miss them (W6). Real page styles never need escapes in these names: they are disabled.
 */
// A whole name (letters, digits, -, _ and escapes) followed by "(". It only starts where a name
// starts and the lookahead + back-reference take the name in one go, so a long hand-made text
// can't make it slow (no backtracking).
const FUNCTION_NAME = /(?<![A-Za-z0-9_\\-])(?=((?:\\[0-9A-Fa-f]{1,6}[ \t\n\r\f]?|\\[^\n\r\f0-9A-Fa-f]|[A-Za-z0-9_-])+))\1\(/g;
const ESCAPED_AT_RULE = /@(?:[A-Za-z0-9_-]|\\[^\n\r\f])*\\/g;

/** Attributes that hold an address. */
const URL_ATTRS = new Set([
  'src',
  'href',
  'xlink:href',
  'poster',
  'background',
  'action',
  'formaction',
  'data',
  'codebase',
  'cite',
  'longdesc',
  'manifest',
  'ping',
  'lowsrc',
  'dynsrc',
  'rr_dataurl',
]);
const SRCSET_ATTRS = new Set(['srcset', 'imagesrcset']);
const DROP_ATTRS = new Set(['srcdoc', 'http-equiv', 'integrity', 'nonce']);

/** Default media folders when the player page names none (WordPress' standard layout). */
export const DEFAULT_PATHS = ['/wp-content/', '/wp-includes/'];

export class Sanitizer {
  private readonly origins: Set<string>;
  private readonly paths: string[];
  /** Tag of each element seen so far (attribute changes only carry the element's number). */
  private readonly tags = new Map<number, string>();

  constructor(origins: string[], paths: string[] = DEFAULT_PATHS) {
    this.origins = new Set(origins.filter((o) => /^https?:\/\/[^/]+$/.test(o)));
    this.paths = paths.filter((p) => /^\/[A-Za-z0-9._~/%-]*\/$/.test(p) && !p.includes('..'));
  }

  /**
   * The address to keep, or null to drop it: '' and #fragments as they are, data: pictures as they
   * are, and http(s) addresses on the site inside a media folder, without query or fragment.
   * The path is checked after the browser's own normalisation, so "/wp-content/../wp-admin/" is
   * seen as "/wp-admin/" and dropped.
   */
  cleanUrl(raw: string): string | null {
    const v = raw.trim();
    if (v === '') return '';
    if (/^#[\w-]*$/.test(v)) return v;
    if (/^data:image\/(png|gif|jpe?g|webp|avif|bmp|x-icon|svg\+xml)[;,]/i.test(v)) return v;
    try {
      const u = new URL(v);
      if ((u.protocol !== 'https:' && u.protocol !== 'http:') || !this.origins.has(u.origin) || u.username || u.password) return null;
      if (!this.paths.some((p) => u.pathname.startsWith(p))) return null;
      // A plugin's or theme's .php file is a program, not a picture: a hand-made recording could
      // otherwise make the viewer's browser call it (checked on the decoded path: ".ph%70" = ".php").
      let decoded: string;
      try {
        decoded = decodeURIComponent(u.pathname);
      } catch {
        return null;
      }
      if (SCRIPT_FILE.test(u.pathname) || SCRIPT_FILE.test(decoded)) return null;
      return u.origin + u.pathname;
    } catch {
      return null; // Relative addresses are made absolute by rrweb when recording; anything else is refused.
    }
  }

  safeUrl(raw: string): boolean {
    return this.cleanUrl(raw) !== null;
  }

  css(text: string): string {
    return text
      .replace(FUNCTION_NAME, (whole: string) => (whole.includes('\\') ? 'none(' : whole))
      .replace(ESCAPED_AT_RULE, '@x-escaped-')
      .replace(/@import[^;]*;?/gi, '')
      .replace(/url\(\s*(['"]?)(.*?)\1\s*\)/gi, (_whole, _q: string, url: string) => {
        const clean = this.cleanUrl(url);
        return clean === null || clean === '' ? 'url("")' : `url("${clean.replace(/["\\\n\r]/g, '')}")`;
      })
      .replace(/(-webkit-)?image-set\s*\(/gi, 'none-set(')
      .replace(/expression\s*\(/gi, 'none(')
      .replace(/-moz-binding\s*:/gi, '-x-binding:');
  }

  private srcset(text: string): string {
    return text
      .split(',')
      .flatMap((part) => {
        const [url = '', ...size] = part.trim().split(/\s+/);
        const clean = this.cleanUrl(url);
        return clean ? [[clean, ...size.filter((s) => /^[0-9.]+[wx]$/.test(s))].join(' ')] : [];
      })
      .join(', ');
  }

  /** Cleans one attribute value; undefined = remove the attribute. */
  attr(tag: string, name: string, value: unknown): unknown {
    const n = name.toLowerCase();
    if (n.startsWith('on') || DROP_ATTRS.has(n)) return undefined;
    if (value === null) return null; // "remove this attribute" in a change event
    if (n === 'style' && typeof value === 'object') return this.styleObject(value as Record<string, unknown>);
    if (typeof value !== 'string' && typeof value !== 'number' && typeof value !== 'boolean') return undefined;
    const v = String(value);
    if (/^\s*(javascript|vbscript):/i.test(v)) return undefined;
    if (n === 'style' || n === '_csstext') return this.css(v);
    if (SRCSET_ATTRS.has(n)) return this.srcset(v);
    if (tag === 'link' && (n === 'href' || n === 'rel')) return undefined; // Only inlined stylesheets stay: the CSS itself is in _cssText.
    if (tag === 'meta' && n === 'content') return undefined;
    if (URL_ATTRS.has(n)) return this.cleanUrl(v) ?? undefined;
    return value;
  }

  private styleObject(o: Record<string, unknown>): Record<string, unknown> {
    const out: Record<string, unknown> = {};
    for (const [k, v] of Object.entries(o)) {
      if (typeof v === 'string') out[k] = this.css(v);
      else if (Array.isArray(v)) out[k] = v.map((x) => (typeof x === 'string' ? this.css(x) : x));
      else if (v === false || v === null) out[k] = v;
    }
    return out;
  }

  private attrs(tag: string, raw: unknown): Record<string, unknown> {
    const out: Record<string, unknown> = {};
    if (typeof raw !== 'object' || raw === null) return out;
    for (const [name, value] of Object.entries(raw as Record<string, unknown>)) {
      const clean = this.attr(tag, name, value);
      if (clean !== undefined) out[name] = clean;
    }
    return out;
  }

  /** A serialized page node and its children; null = leave it out. */
  node(raw: unknown, inStyle = false): Node | null {
    if (typeof raw !== 'object' || raw === null) return null;
    const n = { ...(raw as Node) };
    if (n.type === 2) {
      const tag = typeof n.tagName === 'string' ? n.tagName.toLowerCase() : '';
      if (!tag || DROP_TAGS.has(tag)) return null;
      const attrs = (n.attributes ?? {}) as Record<string, unknown>;
      if (tag === 'meta' && 'http-equiv' in attrs) return null;
      // rrweb stores a stylesheet it could read as <link _cssText="..."> (without rel or href) and
      // replays it as a <style>. Every other <link> (preconnect, prefetch, icons, feeds, a stylesheet
      // from another site it could not read) is left out.
      if (tag === 'link' && typeof attrs._cssText !== 'string') return null;
      if (typeof n.id === 'number') this.tags.set(n.id, tag);
      n.attributes = this.attrs(tag, attrs);
      n.childNodes = this.children(n.childNodes, tag === 'style');
      return n;
    }
    if (n.type === 3) {
      if (typeof n.textContent === 'string' && (inStyle || n.isStyle === true)) n.textContent = this.css(n.textContent);
      return n;
    }
    if (n.type === 0 || n.type === 1 || n.type === 4 || n.type === 5) {
      if ('childNodes' in n) n.childNodes = this.children(n.childNodes, false);
      return n;
    }
    return null;
  }

  private children(raw: unknown, inStyle: boolean): Node[] {
    if (!Array.isArray(raw)) return [];
    const out: Node[] = [];
    for (const c of raw) {
      const clean = this.node(c, inStyle);
      if (clean) out.push(clean);
    }
    return out;
  }

  private rules<T>(list: unknown, clean: (x: Record<string, unknown>) => T): T[] {
    return Array.isArray(list) ? list.filter((x) => typeof x === 'object' && x !== null).map((x) => clean(x as Record<string, unknown>)) : [];
  }

  /** One recorded event, cleaned; null = leave it out. */
  event(raw: unknown): RecEvent | null {
    if (typeof raw !== 'object' || raw === null) return null;
    const e = raw as Record<string, unknown>;
    if (!Number.isInteger(e.type) || (e.type as number) < 0 || (e.type as number) > 4) return null;
    if (typeof e.timestamp !== 'number' || !Number.isFinite(e.timestamp)) return null;
    if (typeof e.data !== 'object' || e.data === null || Array.isArray(e.data)) return null;
    const type = e.type as number;
    const data = { ...(e.data as Record<string, unknown>) };
    if (type === 4) {
      // Meta: the page address and size. The address is kept only when it is on the site.
      // Never loaded; kept only as the page's own address (no query) when it is on the site.
      let href = '';
      try {
        const u = new URL(String(data.href));
        if (this.origins.has(u.origin)) href = u.origin + u.pathname;
      } catch {
        /* not an address */
      }
      data.href = href;
    } else if (type === 2) {
      const node = this.node(data.node);
      if (!node) return null;
      data.node = node;
    } else if (type === 3) {
      const clean = this.incremental(data);
      if (!clean) return null;
      return { type, data: clean, timestamp: e.timestamp };
    }
    return { type, data, timestamp: e.timestamp };
  }

  private incremental(data: Record<string, unknown>): Record<string, unknown> | null {
    switch (data.source) {
      case 0: {
        // Page changes: added nodes, changed attributes and texts.
        const adds = Array.isArray(data.adds)
          ? data.adds.flatMap((a: unknown) => {
              if (typeof a !== 'object' || a === null) return [];
              const node = this.node((a as Record<string, unknown>).node);
              return node ? [{ ...(a as Record<string, unknown>), node }] : [];
            })
          : [];
        const attributes = Array.isArray(data.attributes)
          ? data.attributes.flatMap((m: unknown) => {
              if (typeof m !== 'object' || m === null) return [];
              const r = m as Record<string, unknown>;
              const tag = typeof r.id === 'number' ? (this.tags.get(r.id) ?? '') : '';
              return [{ ...r, attributes: this.attrs(tag, r.attributes) }];
            })
          : [];
        // Text changes are plain text; one inside a <style> could hold CSS addresses, so those are cleaned.
        const texts = Array.isArray(data.texts)
          ? data.texts.map((t: unknown) => {
              const r = (typeof t === 'object' && t !== null ? t : {}) as Record<string, unknown>;
              return typeof r.value === 'string' && /url\(|@import|image-set/i.test(r.value) ? { ...r, value: this.css(r.value) } : r;
            })
          : [];
        return { ...data, adds, attributes, texts, removes: Array.isArray(data.removes) ? data.removes : [] };
      }
      case 8: // CSS rules added to a stylesheet
        return { ...data, adds: this.rules(data.adds, (r) => ({ ...r, rule: typeof r.rule === 'string' ? this.css(r.rule) : '' })) };
      case 13: {
        // One CSS property changed
        const set = data.set as Record<string, unknown> | undefined;
        return set && typeof set.value === 'string' ? { ...data, set: { ...set, value: this.css(set.value) } } : data;
      }
      case 15: // Constructed style sheets
        return {
          ...data,
          styles: this.rules(data.styles, (s) => ({
            ...s,
            rules: this.rules(s.rules, (r) => ({ ...r, rule: typeof r.rule === 'string' ? this.css(r.rule) : '' })),
          })),
        };
      case 1: // mouse moves
      case 2: // clicks
      case 3: // scrolling
      case 4: // window size
      case 5: // typed values (already masked when recorded)
      case 6: // touch moves
      case 7: // media play/pause
      case 12: // drags
      case 14: // text selection
        return data;
      default:
        // Canvas pixels, fonts, logs and anything unknown are left out.
        return null;
    }
  }
}

/** The recording file's JSON, checked and cleaned. Throws when it is not one of ours. */
export function cleanRecording(raw: unknown, origins: string[], paths: string[] = DEFAULT_PATHS): RecEvent[] {
  if (typeof raw !== 'object' || raw === null) throw new Error('not a recording');
  const r = raw as Record<string, unknown>;
  if (r.v !== 1 || !Array.isArray(r.events) || r.events.length > MAX_EVENTS) throw new Error('not a recording');
  const s = new Sanitizer(origins, paths);
  const out: RecEvent[] = [];
  for (const e of r.events) {
    const clean = s.event(e);
    if (clean) out.push(clean);
  }
  if (out.length < 2 || !out.some((e) => e.type === 2)) throw new Error('not a recording');
  return out;
}
