// A small ring buffer of recent JavaScript errors on the page, so a ticket can say what broke.
// It only listens: the page's own console behaves exactly as before.
import { scrubText, scrubUrl } from './scrub';

export type ConsoleEntry = { message: string; source?: string; line?: number; col?: number; at?: string };

const MAX_MESSAGE = 500;

export class ConsoleBuffer {
  private items: ConsoleEntry[] = [];
  private readonly max: number;
  constructor(max = 50) {
    this.max = max;
  }

  add(entry: ConsoleEntry): void {
    this.items.push({ ...entry, message: entry.message.slice(0, MAX_MESSAGE) });
    if (this.items.length > this.max) this.items.splice(0, this.items.length - this.max);
  }

  snapshot(): ConsoleEntry[] {
    return this.items.map((e) => ({ ...e }));
  }
}

// Newest entries, scrubbed, at most `maxEntries` and `maxBytes` of JSON. Old ones are dropped first.
export function trimForSend(entries: ConsoleEntry[], maxEntries = 20, maxBytes = 16 * 1024): ConsoleEntry[] {
  const out: ConsoleEntry[] = entries.slice(-maxEntries).map((e) => {
    const clean: ConsoleEntry = { message: scrubText(e.message).slice(0, MAX_MESSAGE) };
    if (e.source) clean.source = scrubUrl(e.source).slice(0, 2048);
    if (Number.isInteger(e.line) && (e.line as number) >= 0) clean.line = e.line as number;
    if (Number.isInteger(e.col) && (e.col as number) >= 0) clean.col = e.col as number;
    if (e.at) clean.at = e.at;
    return clean;
  });
  while (out.length > 0 && JSON.stringify(out).length > maxBytes) out.shift();
  return out;
}

function describe(value: unknown): string {
  if (value instanceof Error) return `${value.name}: ${value.message}`;
  if (typeof value === 'string') return value;
  try {
    return JSON.stringify(value) ?? String(value);
  } catch {
    return String(value);
  }
}

// Starts listening. Returns a function that stops everything and restores console.error.
export function installConsoleCapture(win: Window & typeof globalThis, buffer: ConsoleBuffer): () => void {
  const now = () => new Date().toISOString();

  const onError = (e: ErrorEvent) => {
    if (!e.message) return; // image/script load failures are not JavaScript errors
    buffer.add({ message: e.message, source: e.filename || undefined, line: e.lineno, col: e.colno, at: now() });
  };
  const onRejection = (e: PromiseRejectionEvent) => {
    buffer.add({ message: `Unhandled promise rejection: ${describe(e.reason)}`, at: now() });
  };
  win.addEventListener('error', onError);
  win.addEventListener('unhandledrejection', onRejection);

  const original = win.console.error;
  const wrapped = function (this: Console, ...args: unknown[]) {
    try {
      buffer.add({ message: args.map(describe).join(' '), at: now() });
    } catch {
      /* never break the page's own logging */
    }
    return original.apply(this, args);
  };
  win.console.error = wrapped;

  return () => {
    win.removeEventListener('error', onError);
    win.removeEventListener('unhandledrejection', onRejection);
    if (win.console.error === wrapped) win.console.error = original;
  };
}
