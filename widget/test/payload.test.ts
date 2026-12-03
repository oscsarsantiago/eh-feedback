import { describe, expect, it } from 'vitest';
import { buildPayload, cleanText, makeTitle, pageUrlForTicket, type PayloadInput } from '../src/payload';

const base: PayloadInput = {
  comment: '  The logo is blurry on my phone.  ',
  guest: { name: ' Sam ', email: 'sam@example.com' },
  turnstileToken: 'tok',
  pageHref: 'https://site.test/about?x=1#access_token=SECRET',
  pin: { element_selector: '#logo', element_offset_x: 4, element_offset_y: 5, pin_x: 104, pin_y: 205 },
  info: { browser: 'Chrome', browser_version: '142.0', os: 'Windows 10/11', device: 'desktop', screen_w: 1920, screen_h: 1080, viewport_w: 1265, viewport_h: 800, device_pixel_ratio: 1 },
  consoleErrors: [{ message: 'oops' }],
  screenshot: { status: 'ok', reason: null, type: 'image/webp', size: 12345 },
};

// Same lists as worker/src/validate.ts: the Worker rejects anything else.
const ALLOWED_TOP = ['type', 'title', 'body', 'custom_fields', 'guest', 'turnstile_token', 'capture', 'screenshot'];
const ALLOWED_CAPTURE = [
  'page_url', 'element_selector', 'pin_x', 'pin_y', 'element_offset_x', 'element_offset_y', 'viewport_w', 'viewport_h', 'screen_w', 'screen_h',
  'device_pixel_ratio', 'browser', 'browser_version', 'os', 'device', 'console_errors', 'capture_status', 'capture_reason', 'content_before', 'content_after', 'content_dynamic',
];

describe('buildPayload', () => {
  it('matches what the Worker accepts and drops the URL fragment', () => {
    const p = buildPayload(base);
    expect(Object.keys(p).every((k) => ALLOWED_TOP.includes(k))).toBe(true);
    expect(Object.keys(p.capture).every((k) => ALLOWED_CAPTURE.includes(k))).toBe(true);
    expect(p).toMatchObject({
      type: 'general',
      title: 'The logo is blurry on my phone.',
      body: 'The logo is blurry on my phone.',
      guest: { name: 'Sam', email: 'sam@example.com' },
      turnstile_token: 'tok',
      screenshot: { content_type: 'image/webp', size: 12345 },
    });
    expect(p.capture.page_url).toBe('https://site.test/about?x=1');
    expect(p.capture).toMatchObject({ element_selector: '#logo', pin_x: 104, pin_y: 205, element_offset_x: 4, capture_status: 'ok', capture_reason: null });
  });

  it('has no screenshot when capture failed, and says why', () => {
    const p = buildPayload({ ...base, screenshot: { status: 'timed_out', reason: 'no screenshot within 8 s' } });
    expect(p.screenshot).toBeUndefined();
    expect(p.capture).toMatchObject({ capture_status: 'timed_out', capture_reason: 'no screenshot within 8 s' });
  });

  it('never announces a screenshot unless the capture is ok', () => {
    const p = buildPayload({ ...base, screenshot: { status: 'failed', reason: 'x', type: 'image/webp', size: 5 } });
    expect(p.screenshot).toBeUndefined();
  });

  it('works without a pin (whole-page comment)', () => {
    const p = buildPayload({ ...base, pin: null });
    expect(p.capture).toMatchObject({ element_selector: null, pin_x: null, pin_y: null });
  });
});

describe('text helpers', () => {
  it('removes control characters the Worker would reject, keeps newlines and tabs', () => {
    expect(cleanText('a\u0000b\r\nc\td\u0007', 100)).toBe('ab\nc\td');
  });
  it('limits length', () => {
    expect(cleanText('x'.repeat(30000), 20000).length).toBe(20000);
  });
  it('makes a short one-line title', () => {
    expect(makeTitle('\n\nFirst line\nsecond')).toBe('First line');
    const long = makeTitle('word '.repeat(40))!;
    expect(long.length).toBeLessThanOrEqual(81);
    expect(long.endsWith('…')).toBe(true);
    expect(makeTitle('   ')).toBeNull();
  });
  it('keeps the page address but not the fragment', () => {
    expect(pageUrlForTicket('https://a.test/p#frag')).toBe('https://a.test/p');
  });
});
