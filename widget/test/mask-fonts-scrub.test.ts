import { beforeEach, describe, expect, it, vi } from 'vitest';
import { collectMaskBoxes, MASK_SELECTOR, scrubClonedNode } from '../src/mask';
import { fontCss, sameSiteFontUrl } from '../src/fonts';
import { scrubText, scrubUrl } from '../src/scrub';

beforeEach(() => {
  document.body.innerHTML = '';
});

describe('masking', () => {
  it('matches every field that can hold private text', () => {
    document.body.innerHTML = `<input type="password"><input type="email"><input name="card"><textarea></textarea><select></select>
      <div contenteditable="true"></div><div data-feedback-private>secret</div>
      <button>ok</button><input type="checkbox"><input type="submit"><div contenteditable="false"></div>`;
    expect(document.querySelectorAll(MASK_SELECTOR).length).toBe(7);
  });

  it('collects boxes for visible sensitive elements only, never our own widget', () => {
    document.body.innerHTML = '<input id="a"><input id="b"><div id="w"><input id="c"></div>';
    const rect = (w: number) => () => ({ left: 10, top: 20, width: w, height: 30, right: 0, bottom: 0, x: 0, y: 0, toJSON: () => ({}) });
    document.getElementById('a')!.getBoundingClientRect = rect(100);
    document.getElementById('b')!.getBoundingClientRect = rect(0); // hidden
    document.getElementById('c')!.getBoundingClientRect = rect(100);
    expect(collectMaskBoxes(document, document.getElementById('w')!)).toEqual([{ x: 10, y: 20, w: 100, h: 30 }]);
  });

  it('also masks fields inside open shadow roots (web components), nested too', () => {
    document.body.innerHTML = '<div id="host"></div><div id="w"></div>';
    const rect = () => ({ left: 1, top: 2, width: 50, height: 10, right: 0, bottom: 0, x: 0, y: 0, toJSON: () => ({}) });
    const outer = document.getElementById('host')!.attachShadow({ mode: 'open' });
    outer.innerHTML = '<input id="pw" type="password"><span id="inner-host"></span>';
    outer.getElementById('pw')!.getBoundingClientRect = rect;
    const inner = outer.getElementById('inner-host')!.attachShadow({ mode: 'open' });
    inner.innerHTML = '<div data-feedback-private>secret</div>';
    (inner.firstElementChild as HTMLElement).getBoundingClientRect = rect;
    // Our own widget's shadow root is never masked.
    const own = document.getElementById('w')!.attachShadow({ mode: 'open' });
    own.innerHTML = '<input id="ours">';
    own.getElementById('ours')!.getBoundingClientRect = rect;
    expect(collectMaskBoxes(document, document.getElementById('w')!)).toHaveLength(2);
  });

  it('blanks values in the COPY, hides private elements, leaves the live page alone', () => {
    document.body.innerHTML = '<input id="live" value="hunter2"><div id="p" data-feedback-private>secret</div><select><option>Visa 4111</option></select>';
    const copy = document.body.cloneNode(true) as HTMLElement;
    copy.querySelectorAll('*').forEach(scrubClonedNode);
    expect((copy.querySelector('input') as HTMLInputElement).value).toBe('');
    expect(copy.querySelector('input')!.getAttribute('value')).toBe('');
    expect((copy.querySelector('#p') as HTMLElement).style.visibility).toBe('hidden');
    expect(copy.querySelector('option')!.textContent).toBe('');
    expect((document.getElementById('live') as HTMLInputElement).value).toBe('hunter2');
  });
});

describe('fontCss', () => {
  it('only takes font files from this site', () => {
    const face = (src: string) => `@font-face { font-family: X; src: ${src} format('woff2'); }`;
    const base = 'https://shop.test/wp-content/themes/t/style.css';
    expect(sameSiteFontUrl(face('url(fonts/x.woff2)'), base, 'https://shop.test')).toBe('https://shop.test/wp-content/themes/t/fonts/x.woff2');
    expect(sameSiteFontUrl(face('url("https://fonts.gstatic.com/x.woff2")'), base, 'https://shop.test')).toBeNull();
    expect(sameSiteFontUrl(face('url(//cdn.test/x.woff2)'), base, 'https://shop.test')).toBeNull();
    expect(sameSiteFontUrl(face('url(data:font/woff2;base64,AA)'), base, 'https://shop.test')).toBeNull();
  });
  it('never downloads anything (no outside connections, wordpress.org guideline 7)', async () => {
    const spy = vi.spyOn(globalThis, 'fetch').mockRejectedValue(new Error('no network in this test'));
    const link = document.createElement('link');
    link.rel = 'stylesheet';
    link.href = 'https://fonts.example.test/css?family=Space+Grotesk';
    document.head.append(link);
    expect(typeof (await fontCss())).toBe('string');
    expect(spy).not.toHaveBeenCalled();
    link.remove();
    spy.mockRestore();
  });
});

describe('scrub', () => {
  it('removes tokens, keys, emails and card numbers', () => {
    const fakeStripeKey = ['sk', 'live', 'ABCDEFGH12345'].join('_'); // built at run time: not a real key
    const s = scrubText(`Bearer abcdefghij1234 key=${fakeStripeKey} me@x.com card 4111 1111 1111 1111 jwt eyJhbGciOiJI.eyJzdWIiOiIx.abcdefghijk`);
    for (const secret of ['abcdefghij1234', fakeStripeKey, 'me@x.com', '4111 1111 1111 1111', 'eyJhbGciOiJI']) expect(s).not.toContain(secret);
  });
  it('leaves ordinary messages alone', () => {
    expect(scrubText('TypeError: undefined is not a function')).toBe('TypeError: undefined is not a function');
  });
  it('cleans URLs', () => {
    const u = scrubUrl('https://me:pw@x.test/a?token=abc&page=2#access_token=zzz');
    expect(u).not.toContain('pw@');
    expect(u).not.toContain('abc');
    expect(u).not.toContain('zzz');
    expect(u).toContain('page=2');
  });
});
