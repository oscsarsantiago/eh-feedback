// Privacy masking for screenshots (see docs/spike-screenshot.md). Two layers, both always on:
//  1. in the COPY of the page, before drawing: blank values, hide [data-feedback-private]
//  2. on the final picture: opaque grey boxes over the same elements
// The live page is never changed.

export const MASK_SELECTOR = [
  'input:not([type=button]):not([type=submit]):not([type=reset]):not([type=checkbox]):not([type=radio]):not([type=range]):not([type=color]):not([type=image])',
  'textarea',
  'select',
  '[contenteditable]:not([contenteditable=false])',
  '[data-feedback-private]',
].join(',');

export const MASK_COLOR = '#8a8f98';

export type Box = { x: number; y: number; w: number; h: number };

// Every sensitive element in the page, including inside OPEN shadow roots (web components): the
// screenshot library draws those too, so they must be masked too. Closed shadow roots cannot be
// read by anyone (and are not drawn), and our own widget is skipped.
function sensitiveElements(root: Document | ShadowRoot, ignore: Element, out: Element[]): Element[] {
  for (const el of root.querySelectorAll(MASK_SELECTOR)) {
    if (el !== ignore && !ignore.contains(el)) out.push(el);
  }
  for (const el of root.querySelectorAll('*')) {
    if (el.shadowRoot && el !== ignore && !ignore.contains(el)) sensitiveElements(el.shadowRoot, ignore, out);
  }
  return out;
}

// Boxes in viewport coordinates, for everything sensitive that is on screen.
export function collectMaskBoxes(doc: Document, ignore: Element): Box[] {
  const boxes: Box[] = [];
  for (const el of sensitiveElements(doc, ignore, [])) {
    const r = el.getBoundingClientRect();
    if (r.width > 0 && r.height > 0) boxes.push({ x: r.left, y: r.top, w: r.width, h: r.height });
  }
  return boxes;
}

// Layer 1: applied to each node of the COPY.
export function scrubClonedNode(n: Node): void {
  if (n.nodeType !== 1) return;
  const el = n as HTMLElement;
  if (el.matches('[data-feedback-private]')) el.style.setProperty('visibility', 'hidden', 'important');
  if (el.matches('input,textarea')) {
    try {
      (el as HTMLInputElement).value = '';
    } catch {
      /* some input types refuse a value */
    }
    el.setAttribute('value', '');
    el.setAttribute('placeholder', '');
    if (el.tagName === 'TEXTAREA') el.textContent = '';
  }
  if (el.tagName === 'SELECT') for (const o of Array.from((el as HTMLSelectElement).options)) o.textContent = '';
}

// Layer 2: paint boxes onto the finished picture. `scale` = picture pixels per viewport pixel.
export function paintMasks(canvas: HTMLCanvasElement, boxes: Box[], scale: number): void {
  const g = canvas.getContext('2d');
  if (!g) throw new Error('no 2d canvas');
  g.save();
  g.fillStyle = MASK_COLOR;
  for (const b of boxes) g.fillRect(Math.floor(b.x * scale) - 1, Math.floor(b.y * scale) - 1, Math.ceil(b.w * scale) + 2, Math.ceil(b.h * scale) + 2);
  g.restore();
}
