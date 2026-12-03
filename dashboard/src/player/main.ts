// assets/eh-player.js (WordPress plugin only, W4b): the screen-recording player.
//
// Where it runs: the plugin's /player page, shown on the ticket in a frame sandboxed WITHOUT
// "allow-same-origin" (the page also sandboxes itself with its Content-Security-Policy). So this
// page has its own empty origin: it can never read the site, its cookies or the WordPress nonce.
// Its policy lets only this one file run (no inline scripts, no event-handler attributes, no
// javascript: links) and forbids every request except pictures and fonts from the site itself.
//
// How it replays: rrweb normally rebuilds the page inside an extra frame of its own. A frame inside
// an empty-origin page is unreachable (the browser gives it yet another empty origin), so here
// rrweb rebuilds the recorded page into THIS page instead. The recorded page lands in a document
// that has no access to anything and may not run anything but our player (see DECISIONS.md W4b).
// The recording is cleaned first (sanitize.ts).
//
// The board shows the controls and talks to this page with messages:
//   page -> board: player-ready, player-meta {width,height,total,start}, player-time {now,playing}, player-error
//   board -> page: recording {bytes} (once), play {at}, pause {at}
import { Replayer } from 'rrweb';
import { cleanRecording, type RecEvent } from './sanitize';

/** Largest recording once unpacked (the plugin refuses bigger ones too). */
export const MAX_EXPANDED = 10 * 1024 * 1024;
/** The part shown first: the last 15 seconds before the feedback button was pressed. */
export const SHOW_LAST_MS = 15_000;

/** Styles added to the replayed page: no clicking or typing into it, and a visible mouse pointer. */
export const REPLAY_RULES = [
  'html { pointer-events: none !important; user-select: none !important; }',
  '.eh-mouse { position: fixed !important; z-index: 2147483647 !important; width: 18px; height: 18px; margin: -2px 0 0 -2px; border-radius: 50%; background: rgba(225, 29, 72, .75); border: 2px solid #fff; box-shadow: 0 0 0 1px rgba(0,0,0,.4); pointer-events: none !important; }',
  '.eh-mouse.active { background: rgba(37, 99, 235, .9); }',
];

/** Unpacks gzip bytes, stopping as soon as the result would pass `max` bytes (gzip bomb guard). */
export async function gunzip(bytes: ArrayBuffer, max = MAX_EXPANDED): Promise<string> {
  const reader = (new Response(bytes).body as ReadableStream<BufferSource>).pipeThrough(new DecompressionStream('gzip')).getReader();
  const parts: Uint8Array[] = [];
  let total = 0;
  for (;;) {
    const { done, value } = await reader.read();
    if (done) break;
    total += value.byteLength;
    if (total > max) {
      await reader.cancel().catch(() => undefined);
      throw new Error('too large');
    }
    parts.push(value);
  }
  const all = new Uint8Array(total);
  let at = 0;
  for (const p of parts) {
    all.set(p, at);
    at += p.byteLength;
  }
  return new TextDecoder('utf-8', { fatal: true }).decode(all);
}

/** A list printed by the plugin on this page (data-origins: the site's addresses; data-paths: its media folders). */
export function readList(doc: Document, key: 'origins' | 'paths'): string[] {
  try {
    const list = JSON.parse(doc.documentElement.dataset[key] ?? '[]') as unknown;
    return Array.isArray(list) ? list.filter((o): o is string => typeof o === 'string') : [];
  } catch {
    return [];
  }
}

export const readOrigins = (doc: Document): string[] => readList(doc, 'origins');

type ReplayerInternals = {
  wrapper: HTMLElement;
  mouse: HTMLElement;
  iframe: unknown;
  UNSAFE_replayCanvas: boolean;
  config: { mouseTail: boolean };
};

/**
 * Makes rrweb rebuild the recording into this page (see the top of the file) by replacing rrweb's
 * own "make a frame" step. rrweb is pinned to an exact version; a test checks this still works.
 */
export function replayInPlace(win: Window): void {
  const doc = win.document;
  const stage = {
    contentDocument: doc,
    contentWindow: win,
    style: {} as Record<string, string>,
    width: '',
    height: '',
    setAttribute(name: string, value: string) {
      if (name === 'width' || name === 'height') this[name] = value;
    },
    getAttribute: () => null,
    removeAttribute: () => undefined,
    getBoundingClientRect: () => ({ x: 0, y: 0, left: 0, top: 0, width: win.innerWidth, height: win.innerHeight }),
  };
  (Replayer.prototype as unknown as { setupDom(): void }).setupDom = function (this: ReplayerInternals) {
    this.wrapper = doc.createElement('div');
    this.mouse = doc.createElement('div');
    this.mouse.className = 'eh-mouse';
    this.config.mouseTail = false;
    this.iframe = stage;
    // Lets rrweb rebuild into a page that is not its own sandboxed frame. Here that page is this
    // sandboxed, script-locked, request-locked player page: see the top of the file.
    this.UNSAFE_replayCanvas = true;
  };
}

export type Command = { eh: 'play' | 'pause'; at: number };

/** A play/pause message from the board, checked (only those two, a finite time inside the recording). */
export function readCommand(data: unknown, total: number): Command | null {
  const d = data as { eh?: unknown; at?: unknown } | null;
  if (!d || (d.eh !== 'play' && d.eh !== 'pause') || typeof d.at !== 'number' || !Number.isFinite(d.at)) return null;
  return { eh: d.eh, at: Math.min(Math.max(0, d.at), total) };
}

function play(win: Window, events: RecEvent[], tell: (msg: Record<string, unknown>) => void): void {
  replayInPlace(win);
  const replayer = new Replayer(events as never, {
    root: win.document.body ?? win.document.documentElement,
    showWarning: false,
    showDebug: false,
    mouseTail: false,
    triggerFocus: false,
    pauseAnimation: true,
    skipInactive: false,
    UNSAFE_replayCanvas: false,
    insertStyleRules: REPLAY_RULES,
  });
  const internals = replayer as unknown as ReplayerInternals;
  const total = replayer.getMetaData().totalTime;
  const start = Math.max(0, total - SHOW_LAST_MS);
  let playing = false;
  let timer: ReturnType<typeof setInterval> | undefined;

  const report = () => tell({ eh: 'player-time', now: Math.min(total, Math.max(0, replayer.getCurrentTime())), playing });
  const setPlaying = (on: boolean) => {
    playing = on;
    clearInterval(timer);
    if (on) timer = setInterval(report, 200);
    report();
  };
  const onCommand = (e: MessageEvent) => {
    if (e.source !== win.parent) return;
    const cmd = readCommand(e.data, total);
    if (!cmd) return;
    if (cmd.eh === 'play') replayer.play(cmd.at >= total ? start : cmd.at);
    else replayer.pause(cmd.at);
    setPlaying(cmd.eh === 'play');
  };
  const listen = () => {
    // Rebuilding the page (document.open) removes the page's listeners: add ours back each time.
    win.removeEventListener('message', onCommand);
    win.addEventListener('message', onCommand);
  };

  replayer.on('fullsnapshot-rebuilded', () => {
    // rrweb rebuilds with document.open() and never closes the document (harmless in its own
    // inner frame). Here it is the player page itself: left open, the page counts as "still
    // loading", so the browser keeps showing the old picture and can stall. Close it.
    win.document.close();
    listen();
    win.document.documentElement.appendChild(internals.mouse); // the pointer lives inside the replayed page
  });
  replayer.on('finish', () => setPlaying(false));
  listen();
  const meta = events.find((e) => e.type === 4)?.data as { width?: unknown; height?: unknown } | undefined;
  tell({ eh: 'player-meta', width: Number(meta?.width) || 1280, height: Number(meta?.height) || 800, total, start });
  replayer.pause(start); // First picture: 15 s before the button was pressed.
  setPlaying(false);
}

function message(doc: Document, text: string): void {
  const p = doc.createElement('p');
  p.setAttribute('style', 'font:14px system-ui,sans-serif;padding:24px;text-align:center;color:#374151');
  p.textContent = text;
  (doc.body ?? doc.documentElement).replaceChildren(p);
}

export function boot(win: Window = window): void {
  const doc = win.document;
  if (!doc.getElementById('eh-player')) return;
  // Refuse to run unless this page is sandboxed (own empty origin) and inside a frame.
  if (win.origin !== 'null' || win.parent === win) {
    message(doc, 'This player only works inside the feedback board.');
    return;
  }
  message(doc, 'Loading the recording…');
  const origins = readOrigins(doc);
  const paths = readList(doc, 'paths');
  // '*' because the board's page cannot be named from an empty origin. These messages carry only
  // the recording's size and the play position, never anything from the recording itself.
  const tell = (msg: Record<string, unknown>) => win.parent.postMessage(msg, '*');
  let used = false;
  const onRecording = (e: MessageEvent) => {
    // Only the board that holds this frame, only once, only the shape we expect.
    if (used || e.source !== win.parent) return;
    const data = e.data as { eh?: unknown; bytes?: unknown } | null;
    if (!data || data.eh !== 'recording' || !(data.bytes instanceof ArrayBuffer)) return;
    used = true;
    win.removeEventListener('message', onRecording);
    gunzip(data.bytes)
      .then((text) => play(win, cleanRecording(JSON.parse(text), origins, paths), tell))
      .catch((err: unknown) => {
        console.warn('[Eh? Feedback] recording not played:', err); // for whoever looks at the browser console
        message(doc, 'This recording could not be played.');
        tell({ eh: 'player-error' });
      });
  };
  win.addEventListener('message', onRecording);
  tell({ eh: 'player-ready' });
}

boot();
