// Helpers that turn stored data into text for the screen. Everything returned is plain text.
import { isWp } from './edition';
import { plainText } from './richtext';
import type { Ticket, TicketType } from './types';

/** "#142" in the WordPress build (a site has one board), "ACME-142" in the hosted one. */
export function ticketLabel(prefix: string, number: number): string {
  return isWp ? `#${number}` : `${prefix}-${number}`;
}

export function ticketTitle(t: Pick<Ticket, 'title' | 'body'> & { body_format?: Ticket['body_format'] }): string {
  const title = t.title?.trim();
  if (title) return title;
  const firstLine = plainText(t.body, t.body_format).trim().split('\n')[0] ?? '';
  if (!firstLine) return '(no text)';
  return firstLine.length > 80 ? `${firstLine.slice(0, 80)}…` : firstLine;
}

export function formatDate(iso: string): string {
  const d = new Date(iso);
  if (Number.isNaN(d.getTime())) return '';
  return d.toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' });
}

/** The console errors column is untrusted JSON: keep only strings and objects with a message. */
export function consoleErrorLines(value: unknown): string[] {
  if (!Array.isArray(value)) return [];
  const lines: string[] = [];
  for (const item of value.slice(0, 50)) {
    if (typeof item === 'string') lines.push(item);
    else if (item && typeof item === 'object') {
      const o = item as Record<string, unknown>;
      const msg = typeof o.message === 'string' ? o.message : typeof o.msg === 'string' ? o.msg : JSON.stringify(o);
      const src = typeof o.source === 'string' ? ` (${o.source}${typeof o.line === 'number' ? `:${o.line}` : ''})` : '';
      lines.push(`${msg}${src}`);
    }
  }
  return lines;
}

export type InfoRow = { label: string; value: string };

export function captureInfo(t: Ticket): InfoRow[] {
  const rows: InfoRow[] = [];
  const add = (label: string, value: string | null | undefined) => {
    if (value) rows.push({ label, value });
  };
  add('Page', t.page_url);
  add('Clicked element', t.element_selector);
  add('Browser', [t.browser, t.browser_version].filter(Boolean).join(' '));
  add('System', t.os);
  add('Device', t.device);
  if (t.viewport_w && t.viewport_h) add('Window size', `${t.viewport_w} × ${t.viewport_h}`);
  if (t.screen_w && t.screen_h) add('Screen size', `${t.screen_w} × ${t.screen_h}`);
  if (t.device_pixel_ratio) add('Pixel ratio', String(t.device_pixel_ratio));
  return rows;
}

/** Pin position as percentages of the screenshot (the screenshot is the visible window). */
export function pinPercent(t: Pick<Ticket, 'pin_x' | 'pin_y' | 'viewport_w' | 'viewport_h'>): { x: number; y: number } | null {
  if (t.pin_x == null || t.pin_y == null || !t.viewport_w || !t.viewport_h) return null;
  const clamp = (n: number) => Math.max(0, Math.min(100, n));
  return { x: clamp((t.pin_x / t.viewport_w) * 100), y: clamp((t.pin_y / t.viewport_h) * 100) };
}

/** Link only to http(s) pages; anything else (javascript:, data:) is shown as text, not a link. */
export function safeHref(url: string | null): string | null {
  if (!url) return null;
  try {
    const u = new URL(url);
    return u.protocol === 'https:' || u.protocol === 'http:' ? u.href : null;
  } catch {
    return null;
  }
}

export type AnswerRow = { label: string; value: string };

/**
 * The answers to the ticket type's questions, labelled in the type's own words and in its order.
 * The stored answers are untrusted JSON: only text is kept. Answers whose question was removed
 * from the type later are still shown, under their key.
 */
export function customFieldRows(custom: Ticket['custom_fields'], type: Pick<TicketType, 'fields'> | null | undefined): AnswerRow[] {
  if (!custom || typeof custom !== 'object' || Array.isArray(custom)) return [];
  const rows: AnswerRow[] = [];
  const seen = new Set<string>();
  const text = (v: unknown) => (typeof v === 'string' && v.trim() ? v : null);
  for (const f of Array.isArray(type?.fields) ? type.fields : []) {
    const v = text(custom[f.key]);
    seen.add(f.key);
    if (v) rows.push({ label: f.label, value: v });
  }
  for (const [key, raw] of Object.entries(custom)) {
    const v = text(raw);
    if (!seen.has(key) && v) rows.push({ label: key.replace(/_/g, ' '), value: v });
  }
  return rows;
}

/** A deadline ("2026-12-14", no time) as "Dec 14", with the year when it is not this year. */
export function formatDue(ymd: string): string {
  const d = new Date(`${ymd}T00:00:00`);
  if (Number.isNaN(d.getTime())) return ymd;
  const thisYear = d.getFullYear() === new Date().getFullYear();
  return d.toLocaleDateString(undefined, thisYear ? { month: 'short', day: 'numeric' } : { month: 'short', day: 'numeric', year: 'numeric' });
}
