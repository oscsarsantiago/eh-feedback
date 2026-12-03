import { describe, expect, it } from 'vitest';
import { buildCsp, buildHeadersFile } from '../csp';
import { captureInfo, consoleErrorLines, pinPercent, safeHref, ticketTitle } from '../src/format';
import { parseRoute } from '../src/router';
import { fullTicket } from './fixtures';

describe('format helpers', () => {
  it('uses the title, else the first line of the body, shortened', () => {
    expect(ticketTitle({ title: ' Hi ', body: 'x' })).toBe('Hi');
    expect(ticketTitle({ title: null, body: 'first\nsecond' })).toBe('first');
    expect(ticketTitle({ title: null, body: 'a'.repeat(100) })).toBe(`${'a'.repeat(80)}…`);
    expect(ticketTitle({ title: null, body: '  ' })).toBe('(no text)');
  });

  it('only links to http(s) pages', () => {
    expect(safeHref('https://example.com/a?b=1')).toBe('https://example.com/a?b=1');
    expect(safeHref('javascript:alert(1)')).toBeNull();
    expect(safeHref('data:text/html,<script>1</script>')).toBeNull();
    expect(safeHref('not a url')).toBeNull();
    expect(safeHref(null)).toBeNull();
  });

  it('turns unknown console error data into safe lines', () => {
    expect(consoleErrorLines('nope')).toEqual([]);
    expect(consoleErrorLines(['boom', { message: 'bad', source: 'a.js', line: 3 }, 5, null])).toEqual(['boom', 'bad (a.js:3)']);
  });

  it('places the pin as a percentage of the screenshot', () => {
    expect(pinPercent({ pin_x: 100, pin_y: 50, viewport_w: 400, viewport_h: 200 })).toEqual({ x: 25, y: 25 });
    expect(pinPercent({ pin_x: 9999, pin_y: -5, viewport_w: 400, viewport_h: 200 })).toEqual({ x: 100, y: 0 });
    expect(pinPercent({ pin_x: null, pin_y: null, viewport_w: 400, viewport_h: 200 })).toBeNull();
    expect(pinPercent({ pin_x: 1, pin_y: 1, viewport_w: 0, viewport_h: 0 })).toBeNull();
  });

  it('lists captured details and skips the empty ones', () => {
    const labels = captureInfo(fullTicket({ device: null, os: null })).map((r) => r.label);
    expect(labels).toEqual(['Page', 'Clicked element', 'Browser', 'Window size', 'Screen size', 'Pixel ratio']);
  });
});

describe('routes', () => {
  const id = '11111111-1111-1111-1111-111111111111';
  it('parses the three kinds of page', () => {
    expect(parseRoute('/')).toEqual({ name: 'home' });
    expect(parseRoute(`/p/${id}`)).toEqual({ name: 'board', projectId: id, ticketId: null });
    expect(parseRoute(`/p/${id}/t/${id}`)).toEqual({ name: 'board', projectId: id, ticketId: id });
    expect(parseRoute('/p/nope')).toEqual({ name: 'notfound' });
    expect(parseRoute('/other')).toEqual({ name: 'notfound' });
  });
});

describe('Content Security Policy', () => {
  const csp = buildCsp('https://abc.supabase.co', 'https://api.example.com/v1');

  it('allows nothing by default and no inline or eval scripts', () => {
    expect(csp).toContain("default-src 'none'");
    expect(csp).toContain("script-src 'self'");
    expect(csp).not.toMatch(/unsafe-inline|unsafe-eval/);
  });

  it('lists only our two servers for data and the API for pictures', () => {
    expect(csp).toContain("connect-src 'self' https://abc.supabase.co https://api.example.com");
    expect(csp).toContain("img-src 'self' data: https://api.example.com");
  });

  it('blocks framing, plugins and base-tag tricks', () => {
    expect(csp).toContain("frame-ancestors 'none'");
    expect(csp).toContain("object-src 'none'");
    expect(csp).toContain("base-uri 'none'");
  });

  it('writes a _headers file for every page', () => {
    const file = buildHeadersFile('https://abc.supabase.co', 'https://api.example.com');
    expect(file.startsWith('/*\n  Content-Security-Policy: ')).toBe(true);
    expect(file).toContain('X-Content-Type-Options: nosniff');
    expect(file).toContain('Strict-Transport-Security: max-age=31536000');
    expect(file).toContain("frame-ancestors 'none'");
  });

  it('survives a missing address instead of widening the policy', () => {
    expect(buildCsp('', '')).toContain("connect-src 'self'");
    expect(buildCsp('', '')).not.toContain('*');
  });
});
