// Takes a screenshot of the VISIBLE part of the page. Rules come from docs/spike-screenshot.md:
// 8 s overall / 3 s per file, never two captures at once, scroll blocked meanwhile, sensitive fields masked,
// our own widget, <script>, <noscript> and hidden parts left out, sticky/fixed elements kept where they are on screen.
import { createContext, domToCanvas } from 'modern-screenshot';
import { fontCss } from './fonts';
import { collectMaskBoxes, paintMasks, scrubClonedNode } from './mask';
import type { CaptureStatus } from './payload';

export type CaptureResult = { status: CaptureStatus; reason: string | null; blob: Blob | null };

export const OVERALL_TIMEOUT_MS = 8000;
const PER_FILE_TIMEOUT_MS = 3000;
// Before copying, the library waits for every image on the page to finish loading. Images set to load only when
// scrolled to never do, so it waited the full 3 s on many real sites. The copy downloads each picture itself anyway,
// so a short wait is enough.
const LOAD_WAIT_MS = 400;
const FOLD_ATTR = 'data-eh-fold';
const FOLDABLE = new Set(['block', 'flex', 'grid', 'flow-root', 'list-item']);
const MAX_BYTES = 2 * 1024 * 1024; // Worker limit
const PIN_ATTR = 'data-eh-pin';

let running = false; // a capture that outlives its time limit keeps running: never pile a second one on top

// Fixed and sticky elements are drawn at the wrong place in a copy of a scrolled page. Note where each one is on
// screen right now (a temporary attribute, removed again afterwards) so the copy can put it back there.
function tagPinned(host: Element): () => void {
  const tagged: Element[] = [];
  for (const el of Array.from(document.body?.querySelectorAll('*') ?? [])) {
    if (host.contains(el)) continue;
    const position = getComputedStyle(el).position;
    if (position !== 'fixed' && position !== 'sticky') continue;
    const r = el.getBoundingClientRect();
    if (!r.width || !r.height) continue;
    if (position === 'sticky') {
      // Sticky keeps its place in the layout: measure where it would sit un-stuck, then store the shift.
      const prev = (el as HTMLElement).style.getPropertyValue('position');
      const prio = (el as HTMLElement).style.getPropertyPriority('position');
      (el as HTMLElement).style.setProperty('position', 'static', 'important');
      const n = el.getBoundingClientRect();
      (el as HTMLElement).style.setProperty('position', prev, prio);
      el.setAttribute(PIN_ATTR, ['s', Math.round(r.left - n.left), Math.round(r.top - n.top)].join(','));
    } else {
      el.setAttribute(PIN_ATTR, ['f', ...[r.left + scrollX, r.top + scrollY, r.width, r.height].map(Math.round)].join(','));
    }
    tagged.push(el);
  }
  return () => tagged.forEach((el) => el.removeAttribute(PIN_ATTR));
}

// Parts of the page entirely BELOW the visible screen can't appear in the picture, but copying them was most of the
// freeze on long pages. Each one keeps its exact size in the copy (so nothing above moves) and loses its contents.
// Only below: anything that shifts as a result is further down, out of the picture. Blocks holding a fixed/sticky
// element (tagged by tagPinned) stay whole, since that element is on screen. Call after tagPinned.
export function foldBelowScreen(host: Element, viewportHeight: number): () => void {
  const folded: Element[] = [];
  const walk = (parent: Element) => {
    for (const el of Array.from(parent.children)) {
      if (el === host) continue;
      const r = el.getBoundingClientRect();
      if (
        r.top > viewportHeight &&
        el instanceof HTMLElement &&
        !el.hasAttribute(PIN_ATTR) &&
        !el.querySelector(`[${PIN_ATTR}]`) &&
        FOLDABLE.has(getComputedStyle(el).display)
      ) {
        el.setAttribute(FOLD_ATTR, [Math.round(r.width), Math.round(r.height)].join(','));
        folded.push(el);
      } else walk(el);
    }
  };
  if (document.body) walk(document.body);
  return () => folded.forEach((el) => el.removeAttribute(FOLD_ATTR));
}

function placeClonedNode(n: Node): void {
  if (n.nodeType !== 1) return;
  const el = n as HTMLElement;
  const fold = el.getAttribute(FOLD_ATTR);
  if (fold) {
    el.removeAttribute(FOLD_ATTR);
    const [w, h] = fold.split(',');
    Object.assign(el.style, { width: `${w}px`, height: `${h}px`, minHeight: '0', maxHeight: 'none', boxSizing: 'border-box', overflow: 'hidden', flex: '0 0 auto' });
  }
  const v = el.getAttribute(PIN_ATTR);
  if (!v) return;
  el.removeAttribute(PIN_ATTR);
  const [kind, x, y, w, h] = v.split(',');
  if (kind === 's') {
    Object.assign(el.style, { position: 'relative', left: `${x}px`, top: `${y}px`, right: 'auto', bottom: 'auto' });
  } else {
    Object.assign(el.style, { position: 'absolute', left: `${x}px`, top: `${y}px`, width: `${w}px`, height: `${h}px`, margin: '0', right: 'auto', bottom: 'auto', boxSizing: 'border-box' });
  }
}

// While a capture runs, the page must not scroll (masks and fixed elements would land in the wrong place).
function blockScrolling(host: Element): () => void {
  const stop = (e: Event) => {
    if (e.composedPath().includes(host)) return; // scrolling inside our own form is fine
    if (e.cancelable) e.preventDefault();
  };
  const keys = (e: KeyboardEvent) => {
    if (['PageDown', 'PageUp', 'Home', 'End', ' ', 'ArrowDown', 'ArrowUp'].includes(e.key)) {
      const t = e.target as Element | null;
      if (t && /^(input|textarea|select|button)$/i.test(t.tagName)) return;
      stop(e);
    }
  };
  const opts = { passive: false, capture: true } as const;
  window.addEventListener('wheel', stop, opts);
  window.addEventListener('touchmove', stop, opts);
  window.addEventListener('keydown', keys, true);
  return () => {
    window.removeEventListener('wheel', stop, opts);
    window.removeEventListener('touchmove', stop, opts);
    window.removeEventListener('keydown', keys, true);
  };
}

// Parts of the page that are switched off (display: none: closed menus, pop-ups, cookie panels) never show in the
// picture, but the copier would still copy them and download every image inside. Skipping them made a real
// WordPress home page skip 88 of its 99 images. A hidden block that holds SVG stays in: sites often keep their
// icons there and draw them elsewhere with <use>.
export function keepInCopy(n: Node, host: Element): boolean {
  if (n === host || n.nodeName === 'SCRIPT' || n.nodeName === 'NOSCRIPT') return false;
  const parent = n.parentNode;
  if (parent instanceof Element && parent.hasAttribute(FOLD_ATTR)) return false; // contents of a folded block
  if (!(n instanceof HTMLElement)) return true;
  const view = n.ownerDocument.defaultView;
  if (!view || view.getComputedStyle(n).display !== 'none') return true;
  return n.querySelector('svg') !== null;
}

function toBlob(canvas: HTMLCanvasElement, type: string, quality: number): Promise<Blob | null> {
  return new Promise((resolve) => canvas.toBlob(resolve, type, quality));
}

// WebP where the browser can make it (Safari can't: it silently returns PNG), JPEG otherwise.
async function encode(canvas: HTMLCanvasElement): Promise<Blob | null> {
  for (const quality of [0.7, 0.45]) {
    let blob = await toBlob(canvas, 'image/webp', quality);
    if (!blob || blob.type !== 'image/webp') blob = await toBlob(canvas, 'image/jpeg', quality);
    if (blob && (blob.type === 'image/webp' || blob.type === 'image/jpeg') && blob.size <= MAX_BYTES) return blob;
  }
  return null;
}

function pageBackground(): string {
  for (const el of [document.body, document.documentElement]) {
    const c = el ? getComputedStyle(el).backgroundColor : '';
    if (c && c !== 'transparent' && !/rgba\(.*,\s*0\)$/.test(c)) return c;
  }
  return '#ffffff';
}

async function draw(host: Element): Promise<CaptureResult> {
  const startX = scrollX;
  const startY = scrollY;
  const vw = document.documentElement.clientWidth;
  const vh = innerHeight;

  // Everything that depends on the page's exact state is read at the same moment, right before capturing.
  const boxes = collectMaskBoxes(document, host);
  const untagPinned = tagPinned(host);
  const unfold = foldBelowScreen(host, vh);
  const untag = () => {
    untagPinned();
    unfold();
  };
  const fonts = await Promise.race([fontCss(), new Promise<string>((r) => setTimeout(() => r(''), PER_FILE_TIMEOUT_MS))]);

  let canvas: HTMLCanvasElement;
  try {
    const context = await createContext(document.documentElement, {
      autoDestruct: true,
      timeout: LOAD_WAIT_MS, // only for the wait-until-loaded step, see LOAD_WAIT_MS
      scale: 1,
      width: vw,
      height: vh,
      style: { transform: `translate(${-startX}px, ${-startY}px)` },
      backgroundColor: pageBackground(),
      // Always set: with no list the library would fetch fonts (and @imports) from any site itself.
      font: fonts ? { cssText: fonts } : false,
      filter: (n) => keepInCopy(n, host),
      onCloneEachNode: (n) => {
        scrubClonedNode(n);
        placeClonedNode(n);
      },
    });
    context.timeout = PER_FILE_TIMEOUT_MS; // from here on: the limit per downloaded file
    canvas = await domToCanvas(context);
  } finally {
    untag();
  }

  if (scrollX !== startX || scrollY !== startY) return { status: 'failed', reason: 'page scrolled during capture', blob: null };
  paintMasks(canvas, boxes, canvas.width / vw);
  const blob = await encode(canvas);
  return blob ? { status: 'ok', reason: null, blob } : { status: 'failed', reason: 'screenshot too large', blob: null };
}

export function startCapture(host: Element): Promise<CaptureResult> {
  if (running) return Promise.resolve({ status: 'skipped', reason: 'previous capture still running', blob: null });
  running = true;
  const unblock = blockScrolling(host);
  let timer: ReturnType<typeof setTimeout> | undefined;

  const work = draw(host).catch(
    (e: unknown): CaptureResult => ({ status: 'failed', reason: e instanceof Error ? e.message.slice(0, 200) : 'capture error', blob: null }),
  );
  void work.finally(() => {
    running = false; // only now: a timed-out capture may still be busy in the background
    unblock();
  });
  const timeout = new Promise<CaptureResult>((resolve) => {
    timer = setTimeout(() => resolve({ status: 'timed_out', reason: `no screenshot within ${OVERALL_TIMEOUT_MS / 1000} s`, blob: null }), OVERALL_TIMEOUT_MS);
  });
  return Promise.race([work, timeout]).finally(() => {
    clearTimeout(timer);
    unblock(); // after a timeout the person may scroll again
  });
}
