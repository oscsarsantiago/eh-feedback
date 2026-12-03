// Content-change tickets: the person picks a piece of text on the page and rewrites it in OUR
// floating box. The page itself is never edited (see docs/spike-screenshot.md: editing the live
// page loses the edit on JavaScript-drawn text and changes the client's real site).
import { MASK_SELECTOR } from './mask';

export const MAX_EDIT_TEXT = 5000;

export type ContentEdit = { selector: string | null; before: string; after: string; dynamic: boolean };

/** The visible text of an element, with line breaks normalised and the ends trimmed. */
export function readText(el: Element): string {
  // innerText follows what is on screen; textContent is the fallback (and what test browsers have).
  const raw = (el as HTMLElement).innerText ?? el.textContent ?? '';
  return raw.replace(/\r\n?/g, '\n').trim();
}

export type EditCheck = { ok: true; text: string } | { ok: false; reason: string };

/**
 * Can this element be offered for a text change? Never form fields, never anything marked
 * private, never a box that merely contains them, and never our own widget.
 */
export function checkEditable(el: Element | null, host: Element): EditCheck {
  if (!el || el === host || host.contains(el)) return { ok: false, reason: 'Click on the text of the page itself.' };
  if (el.closest(MASK_SELECTOR) || el.querySelector(MASK_SELECTOR)) {
    return { ok: false, reason: "That is a form field or something marked private, so it can't be edited here. Try another piece of text." };
  }
  if (el.closest('script,style,noscript,template,iframe') || el === el.ownerDocument.body || el === el.ownerDocument.documentElement) {
    return { ok: false, reason: 'Please click directly on a piece of text.' };
  }
  const text = readText(el);
  if (!text) return { ok: false, reason: 'There is no text there. Click on some words.' };
  if (text.length > MAX_EDIT_TEXT) return { ok: false, reason: 'That is a lot of text. Click on a smaller piece, such as one paragraph.' };
  return { ok: true, text };
}

/**
 * Watches the chosen text while the person edits. Carousels, counters and React-style pages can
 * rewrite it underneath us; if that happens the ticket is flagged so the team knows "before"
 * may not match what the page shows now.
 */
export class ChangeWatcher {
  private readonly observer: MutationObserver;
  private changed = false;

  constructor(private readonly el: Element, private readonly before: string) {
    this.observer = new MutationObserver(() => this.check());
    this.observer.observe(el, { subtree: true, childList: true, characterData: true });
  }

  /** True if the text is not what it was when picked (or the element left the page). */
  check(): boolean {
    if (!this.changed && (!this.el.isConnected || readText(this.el) !== this.before)) this.changed = true;
    return this.changed;
  }

  stop(): void {
    this.observer.disconnect();
  }
}

/** The text from the box, as the Worker wants it (no control characters, same line breaks). */
export function cleanEditedText(s: string): string {
  // eslint-disable-next-line no-control-regex
  return s.replace(/\r\n?/g, '\n').replace(/[\u0000-\u0008\u000B\u000C\u000E-\u001F\u007F]/g, '').trim();
}
