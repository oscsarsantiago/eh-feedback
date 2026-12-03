// Describe the clicked element so the dashboard can find it again later.
// The result is a CSS selector, plus where inside that element the person clicked.

const MAX_SELECTOR = 2000;

// CSS.escape is missing in some old browsers and in test environments.
export function cssEscape(value: string): string {
  if (typeof CSS !== 'undefined' && typeof CSS.escape === 'function') return CSS.escape(value);
  const escaped = value.replace(/[^a-zA-Z0-9_-]/g, (c) => '\\' + c);
  return /^[0-9]/.test(escaped) ? '\\3' + escaped.charAt(0) + ' ' + escaped.slice(1) : escaped;
}

// Ids made by frameworks change on every page load (":r1:", "ember123", long digit runs): don't trust them.
export function isStableId(id: string): boolean {
  return id.length > 0 && id.length <= 80 && !/\d{4,}/.test(id) && !/:/.test(id) && !/^(ember|react|radix|headlessui)/i.test(id);
}

function pointsAt(doc: Document, selector: string, el: Element): boolean {
  try {
    const found = doc.querySelectorAll(selector);
    return found.length === 1 && found[0] === el;
  } catch {
    return false;
  }
}

export function buildSelector(el: Element): string {
  const doc = el.ownerDocument;
  const parts: string[] = [];
  let node: Element | null = el;
  while (node && node !== doc.documentElement) {
    if (node.id && isStableId(node.id)) {
      const idSel = `#${cssEscape(node.id)}`;
      if (pointsAt(doc, idSel, node)) {
        parts.unshift(idSel);
        break;
      }
    }
    const tag = node.tagName.toLowerCase();
    if (tag === 'body') {
      parts.unshift('body');
      break;
    }
    const parent: Element | null = node.parentElement;
    if (!parent) break; // inside a shadow root or detached: stop at what we have
    const current: Element = node;
    const same = Array.from(parent.children).filter((c) => c.tagName === current.tagName);
    parts.unshift(same.length > 1 ? `${tag}:nth-of-type(${same.indexOf(current) + 1})` : tag);
    node = parent;
  }
  // Drop leading steps from a very long path (the end of the path matters most).
  while (parts.length > 1 && parts.join(' > ').length > MAX_SELECTOR) parts.shift();
  return parts.join(' > ').slice(0, MAX_SELECTOR);
}

export type PinAnchor = {
  element_selector: string | null;
  element_offset_x: number | null;
  element_offset_y: number | null;
  pin_x: number;
  pin_y: number;
};

const round1 = (n: number) => Math.round(n * 10) / 10;

// x/y are viewport coordinates (what a click event reports as clientX/clientY).
export function anchorPin(el: Element | null, x: number, y: number): PinAnchor {
  if (!el) return { element_selector: null, element_offset_x: null, element_offset_y: null, pin_x: round1(x), pin_y: round1(y) };
  const r = el.getBoundingClientRect();
  return {
    element_selector: buildSelector(el) || null,
    element_offset_x: round1(x - r.left),
    element_offset_y: round1(y - r.top),
    pin_x: round1(x),
    pin_y: round1(y),
  };
}

// The topmost real page element under a point, skipping our own widget.
export function elementAt(doc: Document, x: number, y: number, ignore: Element): Element | null {
  for (const el of doc.elementsFromPoint(x, y)) {
    if (el === ignore || ignore.contains(el)) continue;
    return el;
  }
  return null;
}
