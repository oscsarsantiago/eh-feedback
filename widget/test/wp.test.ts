// WordPress mode: settings from the plugin's JSON block, same-site only, cookie + nonce, session handling.
import { afterEach, describe, expect, it, vi } from 'vitest';
import { createTicketAt, friendlyError, ApiError, uploadScreenshot } from '../src/api';
import { wpBackend } from '../src/backend';
import { buildPayload, type PayloadInput } from '../src/payload';
import { CONFIG_ID, fetchSession, loginUrl, parseSession, readWpConfig, renewNonce, sameSite, wpTransport, type WpConfig } from '../src/wp';

const PAGE = 'https://shop.test/products/hat?x=1#frag';
const json = (status: number, body: unknown) => new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });

function settings(obj: unknown, type = 'application/json'): Document {
  const doc = document.implementation.createHTMLDocument('t');
  const s = doc.createElement('script');
  s.id = CONFIG_ID;
  s.type = type;
  s.textContent = typeof obj === 'string' ? obj : JSON.stringify(obj);
  doc.body.append(s);
  return doc;
}

const good = {
  session: 'https://shop.test/wp-json/eh-feedback/v1/session',
  tickets: 'https://shop.test/wp-json/eh-feedback/v1/tickets',
  nonce: '0123456789',
  login: 'https://shop.test/wp-login.php',
  ajax: 'https://shop.test/wp-admin/admin-ajax.php',
  recorder: 'https://shop.test/wp-content/plugins/eh-feedback/assets/eh-recorder.js?ver=0.7.0',
  record: 'link' as const,
};

const cfg = (over: Partial<WpConfig> = {}): WpConfig => ({ ...good, ...over });

describe('readWpConfig', () => {
  it('reads the plugin settings block', () => {
    expect(readWpConfig(settings(good), PAGE)).toEqual({ config: good });
  });
  it('works without pretty permalinks (?rest_route=)', () => {
    const plain = { ...good, session: '/?rest_route=/eh-feedback/v1/session', tickets: '/?rest_route=/eh-feedback/v1/tickets' };
    const out = readWpConfig(settings(plain), PAGE);
    expect(out).toEqual({ config: { ...good, session: 'https://shop.test/?rest_route=/eh-feedback/v1/session', tickets: 'https://shop.test/?rest_route=/eh-feedback/v1/tickets' } });
  });
  it('refuses any address on another site (never sends anything elsewhere)', () => {
    for (const key of ['session', 'tickets'] as const) {
      expect(readWpConfig(settings({ ...good, [key]: 'https://evil.test/x' }), PAGE)).toHaveProperty('error');
      expect(readWpConfig(settings({ ...good, [key]: 'http://shop.test/x' }), PAGE)).toHaveProperty('error'); // other scheme
      expect(readWpConfig(settings({ ...good, [key]: 'javascript:alert(1)' }), PAGE)).toHaveProperty('error');
    }
    // Login / admin-ajax elsewhere: those features are just left out.
    for (const key of ['login', 'ajax', 'recorder'] as const) {
      expect(readWpConfig(settings({ ...good, [key]: 'https://evil.test/x' }), PAGE)).toEqual({ config: { ...good, [key]: '' } });
    }
    expect(loginUrl(cfg({ login: '' }), PAGE)).toBeNull();
  });
  it('records only when the plugin gives a recorder address on this site (W4b)', () => {
    expect(readWpConfig(settings({ ...good, recorder: undefined }), PAGE)).toEqual({ config: { ...good, recorder: '' } });
    expect(readWpConfig(settings({ ...good, recorder: '//evil.test/rec.js' }), PAGE)).toEqual({ config: { ...good, recorder: '' } });
    expect(readWpConfig(settings({ ...good, recorder: 'data:text/javascript,alert(1)' }), PAGE)).toEqual({ config: { ...good, recorder: '' } });
    expect(readWpConfig(settings({ ...good, record: 'everyone' }), PAGE)).toEqual({ config: { ...good, record: 'everyone' } });
    expect(readWpConfig(settings({ ...good, record: 'always' }), PAGE)).toEqual({ config: { ...good, record: 'link' } }); // unknown = careful default
    expect(readWpConfig(settings({ ...good, record: undefined }), PAGE)).toEqual({ config: { ...good, record: 'link' } });
  });
  it('drops a nonce that does not look like one', () => {
    expect(readWpConfig(settings({ ...good, nonce: '<script>' }), PAGE)).toEqual({ config: { ...good, nonce: '' } });
    expect(readWpConfig(settings({ ...good, nonce: undefined }), PAGE)).toEqual({ config: { ...good, nonce: '' } });
  });
  it('fails safely when the block is missing, broken or not JSON', () => {
    expect(readWpConfig(document.implementation.createHTMLDocument('x'), PAGE)).toHaveProperty('error');
    expect(readWpConfig(settings('{oops'), PAGE)).toHaveProperty('error');
    expect(readWpConfig(settings(good, 'text/javascript'), PAGE)).toHaveProperty('error');
    expect(readWpConfig(settings('null'), PAGE)).toHaveProperty('error');
  });
  it('sameSite keeps http for a plain-http site', () => {
    expect(sameSite('/wp-json/x', 'http://old.test/a')).toBe('http://old.test/wp-json/x');
    expect(sameSite('https://old.test/x', 'http://old.test/a')).toBeNull();
  });
});

describe('requests in WordPress mode', () => {
  it('sends the login cookie (same site only) and the nonce', () => {
    expect(wpTransport(cfg())).toEqual({ credentials: 'same-origin', headers: { 'X-WP-Nonce': '0123456789' } });
    expect(wpTransport(cfg({ nonce: '' }))).toEqual({ credentials: 'same-origin', headers: {} });
  });
  it('creates the ticket at the given address and reads WordPress error codes', async () => {
    let seen: { url: string; init: RequestInit } | undefined;
    const ok = (async (url: string, init: RequestInit) => {
      seen = { url, init };
      return json(201, { ref: 'EH-3', number: 3, upload: null });
    }) as unknown as typeof fetch;
    const p = buildPayload(input());
    await expect(createTicketAt(good.tickets, p, wpTransport(cfg()), ok)).resolves.toEqual({ ref: 'EH-3', number: 3, upload: null });
    expect(seen!.url).toBe(good.tickets);
    expect(seen!.init).toMatchObject({ method: 'POST', credentials: 'same-origin' });
    expect(seen!.init.headers).toMatchObject({ 'X-WP-Nonce': '0123456789', 'Content-Type': 'application/json' });
    const bad = (async () => json(400, { code: 'too_fast', message: 'x', data: { status: 400 } })) as unknown as typeof fetch;
    await expect(createTicketAt(good.tickets, p, wpTransport(cfg()), bad)).rejects.toMatchObject({ status: 400, code: 'too_fast' });
  });
  it('passes on "check your email" for guests (follow), and ignores anything else in that field', async () => {
    const p = buildPayload(input());
    const answer = (follow: unknown) => (async () => json(201, { ref: 'EH-4', number: 4, upload: null, follow })) as unknown as typeof fetch;
    await expect(createTicketAt(good.tickets, p, wpTransport(cfg()), answer('email'))).resolves.toEqual({ ref: 'EH-4', number: 4, upload: null, follow: 'email' });
    await expect(createTicketAt(good.tickets, p, wpTransport(cfg()), answer(null))).resolves.toEqual({ ref: 'EH-4', number: 4, upload: null });
    await expect(createTicketAt(good.tickets, p, wpTransport(cfg()), answer('<b>x</b>'))).resolves.toEqual({ ref: 'EH-4', number: 4, upload: null });
  });
  it('uploads with POST when the server asks for it, on the same site only', async () => {
    let seen: RequestInit | undefined;
    const f = (async (_u: string, init: RequestInit) => {
      seen = init;
      return new Response(null, { status: 204 });
    }) as unknown as typeof fetch;
    const upload = { url: 'https://shop.test/wp-json/eh-feedback/v1/uploads/tok', method: 'POST' as const, headers: { 'Content-Type': 'image/webp' }, expires_at: '' };
    await uploadScreenshot(upload, 'https://shop.test', new Blob(['x']), f, wpTransport(cfg()));
    expect(seen).toMatchObject({ method: 'POST', credentials: 'same-origin' });
    await expect(uploadScreenshot({ ...upload, url: 'https://evil.test/u' }, 'https://shop.test', new Blob(['x']), f, wpTransport(cfg()))).rejects.toBeInstanceOf(ApiError);
  });
  it('has plain words for the new WordPress answers', () => {
    for (const code of ['too_fast', 'form_expired', 'spam_suspected', 'login_required', 'rest_cookie_invalid_nonce', 'no_project_access']) {
      const text = friendlyError(new ApiError(400, code));
      expect(text).not.toContain(code);
      expect(text).not.toMatch(/Something went wrong/);
    }
  });
  it('login link comes back to this page (without the #fragment)', () => {
    expect(loginUrl(cfg(), PAGE)).toBe('https://shop.test/wp-login.php?redirect_to=https%3A%2F%2Fshop.test%2Fproducts%2Fhat%3Fx%3D1');
  });
});

describe('session', () => {
  afterEach(() => vi.restoreAllMocks());
  it('parses the answer defensively', () => {
    expect(parseSession(null)).toBeNull();
    expect(parseSession({ logged_in: 'yes' })).toBeNull();
    const s = parseSession({ logged_in: false, guests_enabled: true, can_submit: true, form_token: 'abc', types: [{ key: 'bug', name: 'Bug', fields: [] }, { key: 'evil', name: 'x' }] });
    expect(s).toMatchObject({ loggedIn: false, guestsEnabled: true, canSubmit: true, formToken: 'abc' });
    expect(s!.types.map((t) => t.key)).toEqual(['general', 'bug']);
  });
  it('renews an expired nonce once, then asks again', async () => {
    const calls: string[] = [];
    const f = (async (url: string, init: RequestInit) => {
      calls.push(`${url} ${(init.headers as Record<string, string> | undefined)?.['X-WP-Nonce'] ?? '-'}`);
      if (url.includes('admin-ajax')) return new Response('abcdef0123', { status: 200 });
      if ((init.headers as Record<string, string>)['X-WP-Nonce'] === '0123456789') return json(403, { code: 'rest_cookie_invalid_nonce' });
      return json(200, { logged_in: true, name: 'Ann', can_submit: true, guests_enabled: false, form_token: '' });
    }) as unknown as typeof fetch;
    const c = cfg();
    const s = await fetchSession(c, f);
    expect(s).toMatchObject({ loggedIn: true, name: 'Ann' });
    expect(c.nonce).toBe('abcdef0123');
    expect(calls).toHaveLength(3);
    expect(calls[1]).toContain('action=rest-nonce');
  });
  it('continues without the nonce when it cannot be renewed (logged out meanwhile)', async () => {
    const f = (async (url: string, init: RequestInit) => {
      if (url.includes('admin-ajax')) return new Response('0', { status: 400 });
      if ((init.headers as Record<string, string>)['X-WP-Nonce']) return json(403, { code: 'rest_cookie_invalid_nonce' });
      return json(200, { logged_in: false, guests_enabled: true, can_submit: true, form_token: 't' });
    }) as unknown as typeof fetch;
    const c = cfg();
    await expect(fetchSession(c, f)).resolves.toMatchObject({ loggedIn: false, formToken: 't' });
    expect(c.nonce).toBe('');
  });
  it('a cached logged-out page (no nonce) still finds a logged-in person', async () => {
    const calls: string[] = [];
    const f = (async (url: string, init: RequestInit) => {
      calls.push(url);
      if (url.includes('admin-ajax')) return new Response('fedcba9876', { status: 200 });
      const nonce = (init.headers as Record<string, string>)['X-WP-Nonce'];
      // WordPress ignores the login cookie for REST unless a nonce comes with it.
      return json(200, nonce === 'fedcba9876' ? { logged_in: true, name: 'Ann', can_submit: true } : { logged_in: false, can_submit: false });
    }) as unknown as typeof fetch;
    const c = cfg({ nonce: '' });
    await expect(fetchSession(c, f)).resolves.toMatchObject({ loggedIn: true, name: 'Ann' });
    expect(c.nonce).toBe('fedcba9876');
    expect(calls).toHaveLength(2);
    expect(calls[0]).toContain('action=rest-nonce');
  });
  it('a real guest (no nonce, WordPress gives none) carries on as a guest', async () => {
    const calls: string[] = [];
    const f = (async (url: string) => {
      calls.push(url);
      if (url.includes('admin-ajax')) return new Response('0', { status: 400 });
      return json(200, { logged_in: false, guests_enabled: true, can_submit: true, form_token: 't' });
    }) as unknown as typeof fetch;
    const c = cfg({ nonce: '' });
    await expect(fetchSession(c, f)).resolves.toMatchObject({ loggedIn: false, formToken: 't' });
    expect(c.nonce).toBe('');
    expect(calls).toHaveLength(2);
  });
  it('without an admin-ajax address it just asks for the session', async () => {
    const calls: string[] = [];
    const f = (async (url: string) => {
      calls.push(url);
      return json(200, { logged_in: false });
    }) as unknown as typeof fetch;
    await fetchSession(cfg({ nonce: '', ajax: '' }), f);
    expect(calls).toEqual([good.session]);
  });
  it('renewNonce only accepts a nonce-shaped answer', async () => {
    const f = (async () => new Response('<html>login</html>', { status: 200 })) as unknown as typeof fetch;
    await expect(renewNonce(cfg(), f)).resolves.toBe('');
  });
  it('a dropped connection is a network error', async () => {
    const f = (async () => {
      throw new TypeError('x');
    }) as unknown as typeof fetch;
    await expect(fetchSession(cfg(), f)).rejects.toMatchObject({ code: 'network' });
  });
  it('wpBackend maps logged in / guests / blocked', async () => {
    const answers = [
      { logged_in: true, can_submit: false, guests_enabled: true, name: 'Bo' },
      { logged_in: false, can_submit: false, guests_enabled: false },
    ];
    vi.stubGlobal(
      'fetch',
      vi.fn(async () => json(200, answers.shift())),
    );
    const b = wpBackend(cfg());
    expect(b.api).toBe('https://shop.test');
    await expect(b.session()).resolves.toMatchObject({ guest: false, blocked: true, name: 'Bo' });
    await expect(b.session()).resolves.toMatchObject({ guest: true, guestsEnabled: false, blocked: false });
    expect(b.login(PAGE)).toContain('/wp-login.php?redirect_to=');
    vi.unstubAllGlobals();
  });
  it('keeps the "View ticket" link only when it is on the page\'s own site', async () => {
    const here = `${location.origin}/?eh=EH-7`;
    const views: unknown[] = [here, 'https://evil.test/?eh=EH-7', 'javascript:alert(1)', null, 42];
    vi.stubGlobal(
      'fetch',
      vi.fn(async () => json(201, { ref: 'EH-7', number: 7, upload: null, view: views.shift() })),
    );
    const b = wpBackend(cfg());
    const p = buildPayload(input());
    await expect(b.create(p)).resolves.toEqual({ ref: 'EH-7', number: 7, upload: null, view: here });
    for (let i = 0; i < 4; i++) await expect(b.create(p)).resolves.toEqual({ ref: 'EH-7', number: 7, upload: null });
    vi.unstubAllGlobals();
  });
});

function input(over: Partial<PayloadInput> = {}): PayloadInput {
  return {
    comment: 'Hello',
    guest: null,
    pageHref: PAGE,
    pin: null,
    info: { viewport_w: 1, viewport_h: 1, screen_w: 1, screen_h: 1, device_pixel_ratio: 1, browser: null, browser_version: null, os: null, device: null },
    consoleErrors: [],
    screenshot: { status: 'skipped', reason: null },
    ...over,
  };
}

describe('payload in WordPress mode', () => {
  it('a logged-in person sends no guest details and no Turnstile token', () => {
    const p = buildPayload(input({ wp: { formToken: '', trap: '' } }));
    expect(p).not.toHaveProperty('guest');
    expect(p).not.toHaveProperty('turnstile_token');
    expect(p).not.toHaveProperty('form_token');
    expect(p.hp).toBe('');
  });
  it('a guest sends name, email, the form token and the (empty) trap field', () => {
    const p = buildPayload(input({ guest: { name: ' Ann ', email: 'a@b.test' }, wp: { formToken: 'tok.sig', trap: '' } }));
    expect(p.guest).toEqual({ name: 'Ann', email: 'a@b.test' });
    expect(p.form_token).toBe('tok.sig');
    expect(p).not.toHaveProperty('turnstile_token');
  });
  it('hosted mode still sends the Turnstile token', () => {
    const p = buildPayload(input({ guest: { name: 'A', email: 'a@b.test' }, turnstileToken: 'ts' }));
    expect(p.turnstile_token).toBe('ts');
    expect(p).not.toHaveProperty('hp');
  });
});
