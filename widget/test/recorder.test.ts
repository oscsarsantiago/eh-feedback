// W4b: the 15 s screen recording in the widget: rolling memory, privacy masking (with the real
// rrweb recorder), size caps, the file format the plugin expects, and how the recorder file is loaded.
import { record } from 'rrweb';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { buildPayload, type PayloadInput } from '../src/payload';
import { createRecorder } from '../src/recorder/entry';
import { BLOCK_SELECTOR, HOST_TAG, MASK, recordOptions } from '../src/recorder/options';
import { MAX_GZIP_BYTES, MAX_JSON_BYTES, pack } from '../src/recorder/pack';
import { MAX_EVENTS, RollingBuffer, SEGMENT_MS, WINDOW_MS, type RecEvent } from '../src/recorder/rolling';
import { loadRecorder, READY_EVENT, recordingWanted, rememberLink } from '../src/recorder-link';
import { HOST_TAG as UI_HOST_TAG } from '../src/ui';

const meta = (t: number): RecEvent => ({ type: 4, data: { href: 'https://shop.test/', width: 1000, height: 800 }, timestamp: t });
const full = (t: number): RecEvent => ({ type: 2, data: { node: { type: 0, childNodes: [], id: 1 }, initialOffset: { top: 0, left: 0 } }, timestamp: t });
const move = (t: number): RecEvent => ({ type: 3, data: { source: 1, positions: [{ x: 1, y: 2, id: 1, timeOffset: 0 }] }, timestamp: t });

async function unpack(blob: Blob): Promise<string> {
  const stream = (new Response(await blob.arrayBuffer()).body as ReadableStream<BufferSource>).pipeThrough(new DecompressionStream('gzip'));
  return new Response(stream).text();
}

afterEach(() => {
  document.body.replaceChildren();
  vi.useRealTimers();
});

describe('RollingBuffer: only the last ~15 seconds are kept', () => {
  it('drops whole segments that are older than needed for the last 15 s', () => {
    const b = new RollingBuffer();
    for (let start = 0; start <= 30_000; start += SEGMENT_MS) {
      b.add(meta(start));
      b.add(full(start));
      for (let t = start + 100; t < start + SEGMENT_MS; t += 1000) b.add(move(t));
    }
    const now = 30_000 + 1000;
    const kept = b.take(now);
    // Starts with a Meta + full copy (a replay needs one), at most 15 s + one segment back.
    expect(kept[0]?.type).toBe(4);
    expect(kept[1]?.type).toBe(2);
    expect(kept[0]!.timestamp).toBeLessThanOrEqual(now - WINDOW_MS);
    expect(kept[0]!.timestamp).toBeGreaterThan(now - WINDOW_MS - SEGMENT_MS);
    expect(kept.every((e) => e.timestamp >= kept[0]!.timestamp)).toBe(true);
    // Nothing from the first 15 s is still in memory.
    expect(kept.some((e) => e.timestamp < 15_000)).toBe(false);
  });

  it('ignores page changes that come before any full copy, and forgets everything on clear()', () => {
    const b = new RollingBuffer();
    b.add(move(1));
    expect(b.size).toBe(0);
    b.add(meta(2));
    b.add(full(3));
    expect(b.size).toBe(2);
    b.clear();
    expect(b.take(10)).toEqual([]);
  });

  it('never holds more than its event limit; asks for a fresh copy when one segment overflows', () => {
    const overflow = vi.fn();
    const b = new RollingBuffer(WINDOW_MS, 50, overflow);
    b.add(meta(0));
    b.add(full(0));
    for (let i = 1; i <= 60; i++) b.add(move(i));
    expect(b.size).toBeLessThanOrEqual(50);
    expect(overflow).toHaveBeenCalled();
    expect(MAX_EVENTS).toBeGreaterThan(1000);
  });
});

describe('pack: the file the plugin accepts', () => {
  it('is gzip of {"v":1,"events":[...]} with only type, data and timestamp', async () => {
    const out = await pack([meta(1), full(2), { ...move(3), extra: 'x' } as RecEvent, { type: 5, data: {}, timestamp: 4 }]);
    expect(out.blob).not.toBeNull();
    expect(out.blob!.type).toBe('application/gzip');
    const bytes = new Uint8Array(await out.blob!.arrayBuffer());
    expect([bytes[0], bytes[1]]).toEqual([0x1f, 0x8b]);
    const text = await unpack(out.blob!);
    expect(text.startsWith('{"v":1,"events":[{"type":4,')).toBe(true);
    const parsed = JSON.parse(text) as { events: Record<string, unknown>[] };
    expect(parsed.events).toHaveLength(3); // the custom event (type 5) is left out
    for (const e of parsed.events) expect(Object.keys(e).sort()).toEqual(['data', 'timestamp', 'type']);
  });

  it('drops a recording over the size cap (the ticket keeps just its screenshot)', async () => {
    const big = [meta(1), full(2), ...Array.from({ length: 200 }, (_, i) => ({ type: 3, data: { source: 0, texts: [{ id: i, value: Math.random().toString(36).repeat(20) }] }, timestamp: 3 + i }))];
    expect(await pack(big, 500)).toEqual({ blob: null, reason: 'too_large' });
    expect(await pack(big, MAX_GZIP_BYTES, 1000)).toEqual({ blob: null, reason: 'too_large' });
    expect(MAX_GZIP_BYTES).toBe(2 * 1024 * 1024);
    expect(MAX_JSON_BYTES).toBe(10 * 1024 * 1024);
  });

  it('refuses recordings that cannot be replayed', async () => {
    expect(await pack([])).toEqual({ blob: null, reason: 'empty' });
    expect(await pack([full(1), move(2)])).toEqual({ blob: null, reason: 'empty' }); // no Meta first
    expect(await pack([meta(1), move(2)])).toEqual({ blob: null, reason: 'empty' }); // no full copy
  });
});

describe('masking (real rrweb recorder)', () => {
  const SECRETS = ['typed-secret-1', 'hunter2-password', 'textarea-secret', 'Visa-ending-4242', 'private-area-text', 'draft-being-edited', 'widget-inside', 'team-only-board-note', 'typed-later-9'];

  function page(): void {
    document.body.innerHTML = `
      <h1>Visible heading</h1>
      <input id="name" value="typed-secret-1">
      <input type="password" value="hunter2-password">
      <textarea>textarea-secret</textarea>
      <select><option selected>Visa-ending-4242</option></select>
      <div data-feedback-private><p>private-area-text</p></div>
      <div contenteditable="true">draft-being-edited</div>
      <${HOST_TAG}><span>widget-inside</span></${HOST_TAG}>
      <div id="eh-feedback-root"><p>team-only-board-note</p></div>`;
  }

  it('records the page but never typed text, private areas, our widget or the board', async () => {
    page();
    const events: unknown[] = [];
    const stop = record({ ...recordOptions(), checkoutEveryNms: undefined, emit: (e: unknown) => events.push(e) });
    const input = document.getElementById('name') as HTMLInputElement;
    input.value = 'typed-later-9';
    input.dispatchEvent(new Event('input', { bubbles: true }));
    await new Promise((r) => setTimeout(r, 50));
    stop?.();
    const json = JSON.stringify(events);
    expect(json).toContain('Visible heading'); // it did record the page
    for (const s of SECRETS) expect(json, s).not.toContain(s);
    expect(json).toContain(MASK);
  });

  it('blocks private areas, our own widget and the board; same tag as the widget uses', () => {
    expect(UI_HOST_TAG).toBe(HOST_TAG);
    for (const sel of ['[data-feedback-private]', HOST_TAG, '#eh-feedback-root']) expect(BLOCK_SELECTOR).toContain(sel);
    const o = recordOptions();
    expect(o.maskAllInputs).toBe(true);
    expect(o.maskInputOptions.password).toBe(true);
    expect(o.recordCanvas).toBe(false);
    expect(o.inlineImages).toBe(false);
    expect(o.collectFonts).toBe(false);
    expect(o.recordCrossOriginIframes).toBe(false);
  });
});

describe('createRecorder', () => {
  it('records until frozen, packs the kept part, and starts again only when asked', async () => {
    const stops: number[] = [];
    let emit: ((e: unknown) => void) | undefined;
    const fake = Object.assign(
      (opts: { emit: (e: unknown) => void }) => {
        emit = opts.emit;
        return () => stops.push(1);
      },
      { takeFullSnapshot: vi.fn() },
    ) as unknown as typeof record;
    const rec = createRecorder(fake, () => 10_000);
    rec.start();
    rec.start(); // already running: no second recorder
    emit!(meta(9_000));
    emit!(full(9_000));
    emit!(move(9_500));
    const blob = await rec.freeze();
    expect(stops).toHaveLength(1);
    expect(blob?.type).toBe('application/gzip');
    expect(JSON.parse(await unpack(blob!)).events).toHaveLength(3);
    expect(await rec.freeze()).toBeNull(); // nothing new since
    rec.start();
    expect(stops).toHaveLength(1);
  });
});

describe('loadRecorder', () => {
  const api = { start: () => undefined, freeze: async () => null };

  it('gets the controls from its own script element (no global names)', async () => {
    const p = loadRecorder('https://shop.test/rec.js');
    const s = document.head.querySelector<HTMLScriptElement>('script[src="https://shop.test/rec.js"]');
    expect(s).not.toBeNull();
    s!.dispatchEvent(new CustomEvent(READY_EVENT, { detail: api }));
    expect(await p).toBe(api);
    s!.remove();
  });

  it('gives null for a file that is not ours or does not load', async () => {
    const p1 = loadRecorder('https://shop.test/a.js');
    const s1 = document.head.querySelector<HTMLScriptElement>('script[src="https://shop.test/a.js"]')!;
    s1.dispatchEvent(new CustomEvent(READY_EVENT, { detail: { start: 1 } }));
    expect(await p1).toBeNull();
    const p2 = loadRecorder('https://shop.test/b.js');
    document.head.querySelector('script[src="https://shop.test/b.js"]')!.dispatchEvent(new Event('error'));
    expect(await p2).toBeNull();
    vi.useFakeTimers();
    const p3 = loadRecorder('https://shop.test/c.js', document, 1000);
    vi.advanceTimersByTime(1001);
    expect(await p3).toBeNull();
  });
});

describe('when to record (owner setting)', () => {
  it('default "link": only after a ?feedback=1 link or with its cookie', () => {
    expect(recordingWanted('link', '', '')).toBe(false);
    expect(recordingWanted('link', '?page=2', 'other=1')).toBe(false);
    expect(recordingWanted('link', '?feedback=1', '')).toBe(true);
    expect(recordingWanted('link', '?a=b&feedback=1', '')).toBe(true);
    expect(recordingWanted('link', '?feedback=10', '')).toBe(false);
    expect(recordingWanted('link', '', 'x=1; eh_feedback=1')).toBe(true);
    expect(recordingWanted('link', '', 'eh_feedback=0')).toBe(false);
    expect(recordingWanted('link', '', 'not_eh_feedback=1')).toBe(false);
    expect(recordingWanted('everyone', '', '')).toBe(true);
  });

  it('remembers a ?feedback=1 link for an hour, and nothing else', () => {
    const set: string[] = [];
    const doc = { set cookie(v: string) { set.push(v); } } as unknown as Document;
    rememberLink(doc, { search: '?x=1', protocol: 'https:' } as Location);
    expect(set).toEqual([]);
    rememberLink(doc, { search: '?feedback=1', protocol: 'https:' } as Location);
    expect(set).toEqual(['eh_feedback=1; max-age=3600; path=/; SameSite=Lax; Secure']);
  });
});

describe('payload', () => {
  const base: PayloadInput = {
    comment: 'Broken',
    guest: null,
    pageHref: 'https://shop.test/',
    pin: null,
    info: { browser: 'Chrome', browser_version: '1', os: 'Windows', device: 'desktop', screen_w: 1, screen_h: 1, viewport_w: 1, viewport_h: 1, device_pixel_ratio: 1 },
    consoleErrors: [],
    screenshot: { status: 'skipped', reason: null },
  };
  it('announces the recording (type + size) only when there is one', () => {
    expect(buildPayload(base).recording).toBeUndefined();
    expect(buildPayload({ ...base, recordingSize: 0 }).recording).toBeUndefined();
    expect(buildPayload({ ...base, recordingSize: 1234 }).recording).toEqual({ content_type: 'application/gzip', size: 1234 });
  });
});
