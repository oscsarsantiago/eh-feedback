// W4b: the screen-recording player on the ticket. The recorded page is untrusted, so the player
// frame must stay sandboxed WITHOUT allow-same-origin, and only our own frame gets the bytes.
import { act, fireEvent, render, screen } from '@testing-library/react';
import { gzipSync } from 'node:zlib';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { isFromFrame, PLAYER_SANDBOX, PLAYER_TIMEOUT_MS, readMeta, Recording } from '../src/components/Recording';
import { gunzip, readCommand, readList, readOrigins, REPLAY_RULES } from '../src/player/main';
import { cleanRecording, Sanitizer } from '../src/player/sanitize';
import { fullTicket } from './fixtures';

const api = vi.hoisted(() => ({
  fetchRecording: vi.fn(),
  recordingPlayerUrl: vi.fn(() => 'http://localhost:3000/wp-json/eh-feedback/v1/player?_wpnonce=abc'),
}));
vi.mock('../src/api', () => api);

afterEach(() => vi.clearAllMocks());

const SITE = 'https://shop.test';

describe('Recording on the ticket', () => {
  it('shows nothing when the ticket has no recording', () => {
    const { container } = render(<Recording ticket={fullTicket({ recording_key: null })} />);
    expect(container.textContent).toBe('');
  });

  it('plays in a frame sandboxed without allow-same-origin', async () => {
    api.fetchRecording.mockResolvedValue(new ArrayBuffer(8));
    render(<Recording ticket={fullTicket({ recording_key: 'yes' })} />);
    // The player loads at once with the ticket (no "play" click first).
    const frame = document.querySelector('iframe')!;
    expect(frame.getAttribute('sandbox')).toBe('allow-scripts');
    expect(PLAYER_SANDBOX).toBe('allow-scripts');
    expect(frame.getAttribute('sandbox')).not.toMatch(/allow-same-origin|allow-top-navigation|allow-popups|allow-forms/);
    expect(frame.getAttribute('referrerpolicy')).toBe('no-referrer');
    expect(frame.getAttribute('src')).toBe(api.recordingPlayerUrl());
    expect(api.fetchRecording).toHaveBeenCalledWith(fullTicket().id);
  });

  it('hands the bytes only to its own frame (origin "null"), never to another window', async () => {
    api.fetchRecording.mockResolvedValue(new Uint8Array([1, 2, 3]).buffer);
    render(<Recording ticket={fullTicket({ recording_key: 'yes' })} />);
    const frame = document.querySelector('iframe')!;
    const post = vi.spyOn(frame.contentWindow!, 'postMessage');

    // From another window, or from our frame but with a real origin: ignored.
    await act(async () => {
      window.dispatchEvent(new MessageEvent('message', { data: { eh: 'player-ready' }, origin: 'null', source: window }));
      window.dispatchEvent(new MessageEvent('message', { data: { eh: 'player-ready' }, origin: SITE, source: frame.contentWindow }));
      await Promise.resolve();
    });
    expect(post).not.toHaveBeenCalled();

    await act(async () => {
      window.dispatchEvent(new MessageEvent('message', { data: { eh: 'player-ready' }, origin: 'null', source: frame.contentWindow }));
      await new Promise((r) => setTimeout(r, 0));
    });
    expect(post).toHaveBeenCalledTimes(1);
    const [msg] = post.mock.calls[0]!;
    expect((msg as { eh: string }).eh).toBe('recording');
    expect(new Uint8Array((msg as { bytes: ArrayBuffer }).bytes)).toEqual(new Uint8Array([1, 2, 3]));
  });

  it('sizes the frame from the player and sends play/pause only to its own frame', async () => {
    api.fetchRecording.mockResolvedValue(new ArrayBuffer(4));
    render(<Recording ticket={fullTicket({ recording_key: 'yes' })} />);
    const frame = document.querySelector('iframe')!;
    const post = vi.spyOn(frame.contentWindow!, 'postMessage');
    const from = (data: unknown, source: MessageEventSource | null = frame.contentWindow) =>
      act(async () => {
        window.dispatchEvent(new MessageEvent('message', { data, origin: 'null', source }));
        await Promise.resolve();
      });
    await from({ eh: 'player-meta', width: 1280, height: 720, total: 20_000, start: 5_000 });
    expect(post).toHaveBeenLastCalledWith({ eh: 'pause', at: 15_000 }, '*'); // shows the last 5 seconds first
    expect(frame.style.width).toBe('1280px');
    expect(frame.style.height).toBe('720px');
    await from({ eh: 'player-meta', width: 'calc(1px)', height: 1e9, total: -1, start: 0 }); // nonsense is ignored
    expect(frame.style.width).toBe('1280px');
    fireEvent.click(screen.getByRole('button', { name: 'Play' }));
    expect(post).toHaveBeenLastCalledWith({ eh: 'play', at: 15_000 }, '*');
    await from({ eh: 'player-time', now: 6_000, playing: true });
    fireEvent.click(screen.getByRole('button', { name: 'Pause' }));
    expect(post).toHaveBeenLastCalledWith({ eh: 'pause', at: 6_000 }, '*');
    expect(readMeta({ width: 800, height: 600, total: 1000, start: 5000 })).toEqual({ width: 800, height: 600, total: 1000, start: 1000 });
    expect(readMeta({ width: '800' })).toBeNull();
  });

  it('isFromFrame needs both: our frame as the sender and the sandbox origin', () => {
    const frame = document.createElement('iframe');
    document.body.append(frame);
    expect(isFromFrame(new MessageEvent('message', { origin: 'null', source: frame.contentWindow }), frame)).toBe(true);
    expect(isFromFrame(new MessageEvent('message', { origin: 'null', source: window }), frame)).toBe(false);
    expect(isFromFrame(new MessageEvent('message', { origin: 'null', source: frame.contentWindow }), null)).toBe(false);
    frame.remove();
  });

  it('says so when the player never answers (blocked or stuck), instead of an empty box', async () => {
    vi.useFakeTimers();
    try {
      api.fetchRecording.mockResolvedValue(new ArrayBuffer(4));
      render(<Recording ticket={fullTicket({ recording_key: 'yes' })} />);
      expect(screen.queryByRole('alert')).toBeNull();
      await act(async () => {
        vi.advanceTimersByTime(PLAYER_TIMEOUT_MS + 1);
      });
      expect(screen.getByRole('alert').textContent).toBe('This recording could not be played.');
      expect(document.querySelector('iframe')).toBeNull();
    } finally {
      vi.useRealTimers();
    }
  });

  it('no timeout message once the player has answered', async () => {
    vi.useFakeTimers();
    try {
      api.fetchRecording.mockResolvedValue(new ArrayBuffer(4));
      render(<Recording ticket={fullTicket({ recording_key: 'yes' })} />);
      const frame = document.querySelector('iframe')!;
      await act(async () => {
        window.dispatchEvent(new MessageEvent('message', { data: { eh: 'player-meta', width: 800, height: 600, total: 1000, start: 0 }, origin: 'null', source: frame.contentWindow }));
        vi.advanceTimersByTime(PLAYER_TIMEOUT_MS + 1);
      });
      expect(screen.queryByRole('alert')).toBeNull();
    } finally {
      vi.useRealTimers();
    }
  });

  it('Enlarge opens the same sandboxed player big; Escape closes it (not the ticket)', () => {
    api.fetchRecording.mockResolvedValue(new ArrayBuffer(8));
    const outer = vi.fn();
    render(
      <div onKeyDown={outer}>
        <Recording ticket={fullTicket({ recording_key: 'yes' })} />
      </div>,
    );
    const frame = document.querySelector('iframe')!;
    fireEvent.click(screen.getByRole('button', { name: 'Enlarge' }));
    const dialog = screen.getByRole('dialog', { name: 'Screen recording, enlarged' });
    // The same frame element (never a second copy), still sandboxed.
    expect(document.querySelectorAll('iframe')).toHaveLength(1);
    expect(document.querySelector('iframe')).toBe(frame);
    expect(frame.getAttribute('sandbox')).toBe('allow-scripts');
    expect(screen.queryByRole('button', { name: 'Enlarge' })).toBeNull();
    fireEvent.keyDown(dialog, { key: 'Escape' });
    expect(screen.queryByRole('dialog')).toBeNull();
    expect(outer).not.toHaveBeenCalled();
    expect(document.querySelector('iframe')).toBe(frame);
    expect(screen.getByRole('button', { name: 'Enlarge' })).toBeTruthy();
  });

  it('a click outside the big player closes it', () => {
    api.fetchRecording.mockResolvedValue(new ArrayBuffer(8));
    render(<Recording ticket={fullTicket({ recording_key: 'yes' })} />);
    fireEvent.click(screen.getByRole('button', { name: 'Enlarge' }));
    fireEvent.click(screen.getByRole('dialog'));
    expect(screen.queryByRole('dialog')).toBeNull();
  });

  describe('lazy and auto-play (0.10.0)', () => {
    let observers: { cb: IntersectionObserverCallback; el: Element | null }[] = [];
    class FakeIO {
      cb: IntersectionObserverCallback;
      constructor(cb: IntersectionObserverCallback) {
        this.cb = cb;
        observers.push({ cb, el: null });
      }
      observe(el: Element) {
        observers[observers.length - 1]!.el = el;
      }
      disconnect() {}
      unobserve() {}
      takeRecords() {
        return [];
      }
    }
    const scroll = (visible: boolean) =>
      act(async () => {
        for (const o of observers) o.cb([{ isIntersecting: visible, intersectionRatio: visible ? 1 : 0, target: o.el } as unknown as IntersectionObserverEntry], {} as IntersectionObserver);
        await Promise.resolve();
      });
    const reduced = (on: boolean) => vi.stubGlobal('matchMedia', (q: string) => ({ matches: on && q.includes('reduce'), media: q, addEventListener() {}, removeEventListener() {} }));

    afterEach(() => {
      vi.unstubAllGlobals();
      observers = [];
    });

    it('loads nothing until it scrolls into view, then plays once from 5 s before the end, and stops when scrolled away', async () => {
      vi.stubGlobal('IntersectionObserver', FakeIO);
      reduced(false);
      api.fetchRecording.mockResolvedValue(new ArrayBuffer(4));
      render(<Recording ticket={fullTicket({ recording_key: 'yes' })} />);
      expect(document.querySelector('iframe')).toBeNull();
      expect(api.fetchRecording).not.toHaveBeenCalled(); // not even the file
      await scroll(true);
      const frame = document.querySelector('iframe')!;
      expect(frame.getAttribute('sandbox')).toBe('allow-scripts');
      const post = vi.spyOn(frame.contentWindow!, 'postMessage');
      const from = (data: unknown) =>
        act(async () => {
          window.dispatchEvent(new MessageEvent('message', { data, origin: 'null', source: frame.contentWindow }));
          await Promise.resolve();
        });
      await from({ eh: 'player-meta', width: 800, height: 600, total: 15_000, start: 0 });
      expect(post).toHaveBeenLastCalledWith({ eh: 'play', at: 10_000 }, '*');
      await from({ eh: 'player-time', now: 12_000, playing: true });
      await scroll(false);
      expect(post).toHaveBeenLastCalledWith({ eh: 'pause', at: 12_000 }, '*');
      await from({ eh: 'player-time', now: 12_000, playing: false });
      // Back on screen: it goes on where it stopped.
      await scroll(true);
      expect(post).toHaveBeenLastCalledWith({ eh: 'play', at: 12_000 }, '*');
      // The end: it loops the last 5 seconds again.
      await from({ eh: 'player-time', now: 15_000, playing: false });
      expect(post).toHaveBeenLastCalledWith({ eh: 'play', at: 10_000 }, '*');
      // The tab is hidden: it stops; shown again: it goes on.
      await from({ eh: 'player-time', now: 11_000, playing: true });
      const hidden = vi.spyOn(document, 'hidden', 'get').mockReturnValue(true);
      document.dispatchEvent(new Event('visibilitychange'));
      expect(post).toHaveBeenLastCalledWith({ eh: 'pause', at: 11_000 }, '*');
      await from({ eh: 'player-time', now: 11_000, playing: false });
      hidden.mockReturnValue(false);
      document.dispatchEvent(new Event('visibilitychange'));
      expect(post).toHaveBeenLastCalledWith({ eh: 'play', at: 11_000 }, '*');
      hidden.mockRestore();
      // Once the person presses Pause, it stops looping.
      await from({ eh: 'player-time', now: 13_000, playing: true });
      fireEvent.click(screen.getByRole('button', { name: 'Pause' }));
      await from({ eh: 'player-time', now: 15_000, playing: false });
      expect(post).toHaveBeenLastCalledWith({ eh: 'pause', at: 13_000 }, '*');
    });

    it('no auto-play for people who asked for less motion', async () => {
      vi.stubGlobal('IntersectionObserver', FakeIO);
      reduced(true);
      api.fetchRecording.mockResolvedValue(new ArrayBuffer(4));
      render(<Recording ticket={fullTicket({ recording_key: 'yes' })} />);
      await scroll(true);
      const frame = document.querySelector('iframe')!;
      const post = vi.spyOn(frame.contentWindow!, 'postMessage');
      await act(async () => {
        window.dispatchEvent(new MessageEvent('message', { data: { eh: 'player-meta', width: 800, height: 600, total: 15_000, start: 0 }, origin: 'null', source: frame.contentWindow }));
        await Promise.resolve();
      });
      expect(post.mock.calls.map((c) => (c[0] as { eh: string }).eh)).toEqual(['pause']);
    });
  });

  it('says so when the recording cannot be loaded', async () => {
    api.fetchRecording.mockRejectedValue(new Error('This recording is no longer there.'));
    render(<Recording ticket={fullTicket({ recording_key: 'yes' })} />);
    expect(await screen.findByRole('alert')).toHaveProperty('textContent', 'This recording is no longer there.');
  });
});

// ---------------------------------------------------------------- the player's own checks

const el = (id: number, tagName: string, attributes: Record<string, unknown> = {}, childNodes: unknown[] = []) => ({ type: 2, id, tagName, attributes, childNodes });
const text = (id: number, textContent: string, isStyle = false) => ({ type: 3, id, textContent, ...(isStyle ? { isStyle } : {}) });

function recording(body: unknown[], extra: unknown[] = []) {
  return {
    v: 1,
    events: [
      { type: 4, data: { href: `${SITE}/shop/`, width: 800, height: 600 }, timestamp: 1 },
      { type: 2, data: { node: { type: 0, id: 1, childNodes: [el(2, 'html', {}, [el(3, 'head'), el(4, 'body', {}, body)])] }, initialOffset: { top: 0, left: 0 } }, timestamp: 2 },
      ...extra,
    ],
  };
}

describe('player: cleaning the recording before it is replayed', () => {
  it('removes everything that could run code or load other pages', () => {
    const events = cleanRecording(
      recording([
        el(10, 'script', {}, [text(11, 'alert(1)')]),
        el(12, 'iframe', { src: 'https://evil.test/' }),
        el(13, 'object', { data: 'https://evil.test/x.swf' }),
        el(14, 'embed', { src: 'https://evil.test/x' }),
        el(15, 'base', { href: 'https://evil.test/' }),
        el(16, 'meta', { 'http-equiv': 'refresh', content: '0;url=https://evil.test/' }),
        el(17, 'link', { rel: 'preconnect', href: 'https://evil.test' }),
        el(18, 'link', { rel: 'stylesheet', href: `${SITE}/style.css`, _cssText: '@import url(https://evil.test/a.css); body{background:url(https://evil.test/track.png)}' }),
        // How rrweb really stores a stylesheet it inlined: no rel, no href (dropping these made 0.8.0 replays unstyled).
        el(30, 'link', { id: 'theme-css', media: 'all', _cssText: 'h1{color:rgb(1, 2, 3)}' }),
        el(31, 'link', { rel: 'stylesheet', href: 'https://fonts.example.net/css' }), // not inlined (another site): left out
        el(19, 'img', { src: 'https://evil.test/pixel.gif', onerror: 'alert(1)', srcset: `https://evil.test/a.png 1x, ${SITE}/wp-content/b.png 2x` }),
        el(20, 'a', { href: 'javascript:alert(1)', onclick: 'alert(2)' }, [text(21, 'link')]),
        el(22, 'img', { src: `${SITE}/wp-content/uploads/logo.png` }),
        el(23, 'img', { src: 'data:image/png;base64,iVBOR' }),
        el(24, 'img', { src: 'data:text/html,<script>alert(1)</script>' }),
        el(25, 'div', { style: 'background:url("https://evil.test/x.png");color:red' }),
        el(26, 'style', {}, [text(27, 'p{background:url(https://evil.test/y.png)} q{background:url(/ok.png)}', true)]),
        el(28, 'form', { action: 'https://evil.test/steal' }),
        el(29, 'iframe', { srcdoc: '<script>alert(1)</script>' }),
      ]),
      [SITE],
    );
    const json = JSON.stringify(events);
    expect(json).not.toMatch(/evil\.test/);
    expect(json).not.toMatch(/alert\(/);
    expect(json).not.toMatch(/"on(error|click)"/);
    expect(json).not.toMatch(/"tagName":"(script|iframe|object|embed|base)"/);
    expect(json).not.toContain('@import');
    // What belongs to the site itself stays, so the replay looks like the page.
    expect(json).toContain(`${SITE}/wp-content/uploads/logo.png`);
    expect(json).toContain('data:image/png;base64,iVBOR');
    expect(json).toContain(`${SITE}/wp-content/b.png 2x`);
    expect(json).toContain('color:red');
    expect(json).toContain('h1{color:rgb(1, 2, 3)}'); // the inlined stylesheet is kept
    expect(json).toContain('"id":30');
    expect(json).not.toContain('"id":31');
    expect(json).not.toContain('fonts.example.net');
  });

  it('keeps only picture/font folders of the site, without query strings (no calls to other site addresses)', () => {
    const s = new Sanitizer([SITE], ['/wp-content/', '/wp-includes/']);
    expect(s.cleanUrl(`${SITE}/wp-content/uploads/a.png`)).toBe(`${SITE}/wp-content/uploads/a.png`);
    expect(s.cleanUrl(`${SITE}/wp-content/themes/t/logo.svg?ver=1.2#x`)).toBe(`${SITE}/wp-content/themes/t/logo.svg`);
    expect(s.cleanUrl(`${SITE}/wp-includes/images/w-logo.png`)).toBe(`${SITE}/wp-includes/images/w-logo.png`);
    for (const bad of [
      `${SITE}/wp-admin/admin.php?action=delete&id=1`,
      `${SITE}/?eh-login=abc`,
      `${SITE}/wp-json/eh-feedback/v1/tickets`,
      `${SITE}/shop/`,
      `${SITE}/wp-content/../wp-admin/options.php`,
      `${SITE}/wp-content/%2e%2e/wp-login.php`,
      `${SITE}/wp-contentx/a.png`,
      `https://user:pw@shop.test/wp-content/a.png`,
      'https://evil.test/wp-content/a.png',
      '/wp-content/a.png',
      'blob:https://shop.test/123',
    ]) {
      expect(s.cleanUrl(bad), bad).toBeNull();
    }
    expect(s.cleanUrl('#icon')).toBe('#icon');
    expect(s.cleanUrl('data:image/png;base64,AAAA')).toBe('data:image/png;base64,AAAA');
    expect(s.css(`a{background:url(${SITE}/wp-content/a.png?track=1)} b{background:url('${SITE}/wp-admin/x.php')}`)).toBe(
      `a{background:url("${SITE}/wp-content/a.png")} b{background:url("")}`,
    );
    expect(s.attr('img', 'src', `${SITE}/wp-admin/x.php`)).toBeUndefined();
    expect(s.attr('img', 'srcset', `${SITE}/wp-content/a.png?x=1 1x, ${SITE}/?eh-login=1 2x`)).toBe(`${SITE}/wp-content/a.png 1x`);
    expect(new Sanitizer([SITE], ['/../', 'no-slash', '/ok/']).cleanUrl(`${SITE}/ok/a.png`)).toBe(`${SITE}/ok/a.png`);
    expect(new Sanitizer([SITE], ['/../']).cleanUrl(`${SITE}/a.png`)).toBeNull();
    const doc = document.implementation.createHTMLDocument('p');
    doc.documentElement.dataset.paths = JSON.stringify(['/content/', '/wp-includes/']);
    expect(readList(doc, 'paths')).toEqual(['/content/', '/wp-includes/']);
  });

  it('W6: no plugin/theme .php files, no CSS names hidden behind escapes, no SVG attribute animations', () => {
    const s = new Sanitizer([SITE], ['/wp-content/', '/wp-includes/']);
    for (const bad of [
      `${SITE}/wp-content/plugins/some-plugin/action.php`,
      `${SITE}/wp-content/plugins/some-plugin/action.PHP`,
      `${SITE}/wp-content/plugins/some-plugin/action.ph%70`,
      `${SITE}/wp-content/plugins/x/run.php/extra`,
      `${SITE}/wp-content/themes/t/a.phtml`,
      `${SITE}/wp-content/uploads/%E0%A4%A.png`, // broken escape: refused, not guessed
    ]) {
      expect(s.cleanUrl(bad), bad).toBeNull();
    }
    expect(s.cleanUrl(`${SITE}/wp-content/uploads/php-logo.png`)).toBe(`${SITE}/wp-content/uploads/php-logo.png`);
    // Browsers read `\75 rl(` as `url(` and `@\69mport` as `@import`: those names are disabled.
    const css = s.css(
      `a{background:\\75 rl(https://evil.test/a.png)} b{background:u\\72l(${SITE}/wp-content/plugins/p/x.php?a=1)} ` +
        `@\\69mport "https://evil.test/x.css"; c{background:\\69mage-set("https://evil.test/i.png" 1x)} d{color:red}`,
    );
    expect(css).not.toMatch(/\\7|\\69|u\\72l/);
    expect(css).not.toMatch(/@\\69mport|@import/);
    expect(css).toContain('none(https://evil.test/a.png)'); // no longer an address the browser loads
    expect(css).toContain('d{color:red}');
    // Normal CSS is left alone (also escapes inside strings, like quotes in "content").
    expect(s.css('p::before{content:"\\201C"} q{transform:translate(1px,2px) rotate(3deg)}')).toBe(
      'p::before{content:"\\201C"} q{transform:translate(1px,2px) rotate(3deg)}',
    );
    // A very long hand-made name is handled quickly (no runaway regular expression).
    const started = Date.now();
    s.css(`a{b:${'\\61'.repeat(100_000)}}`);
    s.css(`a{b:${'a'.repeat(200_000)}}`);
    expect(Date.now() - started).toBeLessThan(2000);
    // <set>/<animate> could put an address back into an element after the cleaning: left out.
    const json = JSON.stringify(
      cleanRecording(
        recording([
          el(40, 'svg', {}, [el(41, 'a', {}, [el(42, 'set', { attributeName: 'href', to: `${SITE}/wp-admin/x.php` }), el(43, 'animate', { attributeName: 'href', values: 'https://evil.test/' })])]),
        ]),
        [SITE],
      ),
    );
    expect(json).not.toMatch(/"tagName":"(set|animate)"/);
    expect(json).not.toContain('evil.test');
    expect(json).toContain('"id":41');
  });

  it('cleans page changes and CSS changes too, and leaves out unknown kinds', () => {
    const s = new Sanitizer([SITE]);
    s.node(el(30, 'img', { src: `${SITE}/a.png` }));
    const change = s.event({
      type: 3,
      timestamp: 5,
      data: {
        source: 0,
        adds: [{ parentId: 4, nextId: null, node: el(31, 'script', {}, [text(32, 'alert(1)')]) }, { parentId: 4, nextId: null, node: el(33, 'img', { src: 'https://evil.test/p.gif' }) }],
        attributes: [{ id: 30, attributes: { src: 'https://evil.test/q.gif', onload: 'alert(1)', style: { background: 'url(https://evil.test/r.png)' } } }],
        texts: [{ id: 27, value: 'p{background:url(https://evil.test/s.png)}' }],
        removes: [],
      },
    });
    const json = JSON.stringify(change);
    expect(json).not.toMatch(/evil\.test|alert|onload/);
    expect((change!.data.adds as unknown[]).length).toBe(1); // the script was left out
    const rule = s.event({ type: 3, timestamp: 6, data: { source: 8, id: 9, adds: [{ rule: 'a{background:url(https://evil.test/t.png)}', index: 0 }] } });
    expect(JSON.stringify(rule)).not.toContain('evil.test');
    expect(s.event({ type: 3, timestamp: 7, data: { source: 9, id: 1 } })).toBeNull(); // canvas
    expect(s.event({ type: 3, timestamp: 7, data: { source: 10 } })).toBeNull(); // fonts
    expect(s.event({ type: 5, timestamp: 7, data: {} })).toBeNull(); // custom
    expect(s.event({ type: 4, timestamp: 1, data: { href: 'https://evil.test/' } })!.data.href).toBe('');
  });

  it('refuses files that are not a recording', () => {
    expect(() => cleanRecording(null, [SITE])).toThrow();
    expect(() => cleanRecording({ v: 2, events: [] }, [SITE])).toThrow();
    expect(() => cleanRecording({ v: 1, events: 'x' }, [SITE])).toThrow();
    expect(() => cleanRecording({ v: 1, events: [{ type: 4, data: {}, timestamp: 1 }] }, [SITE])).toThrow(); // no full copy
    expect(() => cleanRecording({ v: 1, events: new Array(50_001).fill({ type: 3, data: { source: 1 }, timestamp: 1 }) }, [SITE])).toThrow();
  });

  it('unpacks with a size cap (gzip bomb guard)', async () => {
    const small = gzipSync(Buffer.from('{"v":1}'));
    expect(await gunzip(small.buffer.slice(small.byteOffset, small.byteOffset + small.byteLength))).toBe('{"v":1}');
    const bomb = gzipSync(Buffer.alloc(2_000_000));
    await expect(gunzip(bomb.buffer.slice(bomb.byteOffset, bomb.byteOffset + bomb.byteLength), 1_000_000)).rejects.toThrow('too large');
  });

  it('reads the site addresses printed by the plugin, and only well-formed commands', () => {
    const doc = document.implementation.createHTMLDocument('p');
    doc.documentElement.dataset.origins = JSON.stringify([SITE]);
    expect(readOrigins(doc)).toEqual([SITE]);
    doc.documentElement.dataset.origins = 'oops';
    expect(readOrigins(doc)).toEqual([]);
    expect(readCommand({ eh: 'play', at: 500 }, 1000)).toEqual({ eh: 'play', at: 500 });
    expect(readCommand({ eh: 'pause', at: 5000 }, 1000)).toEqual({ eh: 'pause', at: 1000 });
    expect(readCommand({ eh: 'play', at: Infinity }, 1000)).toBeNull();
    expect(readCommand({ eh: 'eval', at: 1 }, 1000)).toBeNull();
    expect(readCommand(null, 1000)).toBeNull();
    // The replayed page can never be clicked or typed into.
    expect(REPLAY_RULES[0]).toContain('pointer-events: none');
  });
});
