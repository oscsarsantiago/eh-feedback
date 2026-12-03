// Rich text for ticket texts and comments (WordPress board, 0.9.0).
//
// Stored format: a tiny Markdown subset, as TEXT (body_format 'md'). Nothing here ever makes HTML
// from a string: the board shows it through React elements (components/RichText.tsx), and the
// editor is filled with DOM nodes made one by one (createElement + textContent). Old tickets and
// comments, and everything the widget sends, are plain text (body_format 'text') and stay so.
//
// What exists (and nothing else):
//   lines          one line per paragraph line; an empty line is kept
//   - item         bulleted list            1. item   numbered list
//   **bold**       _italic_                 `code`
//   ==highlight==  highlighted words (0.13.4)
//   [text](url)    link: only http, https and mailto addresses (anything else is shown as text)
//   ![name](eh-att:<id>)  a picture attached to this ticket or comment (0.13.0). Only this exact
//                  form exists: the address is never a web address, only the ID of an attachment,
//                  and the board shows it only when that ID is one of the files of the same
//                  ticket text or comment, loaded from the plugin's protected route.
//   \x             a literal character that would otherwise mean something (\* \_ \` \[ \] \\ ...)

export type Inline =
  | { t: 'text'; v: string }
  | { t: 'code'; v: string }
  | { t: 'b'; c: Inline[] }
  | { t: 'i'; c: Inline[] }
  | { t: 'mark'; c: Inline[] }
  | { t: 'link'; href: string; c: Inline[] }
  | { t: 'img'; id: string; alt: string };

export type Block = { t: 'p'; c: Inline[] } | { t: 'ul' | 'ol'; items: Inline[][] };

export type Format = 'text' | 'md';

const MAX_URL = 2000;

/**
 * A link address people may follow: absolute http(s) or mailto only. Returns the normalised
 * address or null. "javascript:", "data:", relative addresses and anything odd are refused.
 */
export function safeLink(raw: string): string | null {
  const url = raw.trim();
  // eslint-disable-next-line no-control-regex -- refusing control characters is the point
  if (!url || url.length > MAX_URL || /[\s\u0000-\u001f\u007f]/.test(url)) return null;
  let u: URL;
  try {
    u = new URL(url);
  } catch {
    return null;
  }
  if (u.protocol !== 'https:' && u.protocol !== 'http:' && u.protocol !== 'mailto:') return null;
  if (u.protocol !== 'mailto:' && !u.hostname) return null;
  return u.href;
}

// ---------------------------------------------------------------- reading (Markdown -> blocks)

const ESCAPABLE = new Set(['\\', '*', '_', '`', '[', ']', '(', ')', '-', '+', '.', '#', '!', '>', '~', '|', '=']);
const BULLET = /^ {0,3}[-+*] (.*)$/;
const NUMBER = /^ {0,3}\d{1,9}[.)] (.*)$/;

type Frame = { delim: '**' | '_' | '==' | null; nodes: Inline[] };

function pushText(nodes: Inline[], v: string) {
  if (!v) return;
  const last = nodes[nodes.length - 1];
  if (last && last.t === 'text') last.v += v;
  else nodes.push({ t: 'text', v });
}

function pushAll(nodes: Inline[], more: Inline[]) {
  for (const n of more) {
    if (n.t === 'text') pushText(nodes, n.v);
    else nodes.push(n);
  }
}

// [text](url): the text may hold escaped brackets; the address may hold escaped parentheses and
// one level of balanced ones (https://en.wikipedia.org/wiki/Foo_(bar)). Every alternative starts
// with a different character, so there is only one way to match: no runaway backtracking.
const LINK = /^\[((?:\\.|[^\]\\\n]){1,500})\]\(((?:\\.|\((?:\\.|[^()\\\s])*\)|[^()\\\s]){1,2000})\)/;
const unescape = (s: string) => s.replace(/\\(.)/g, (m: string, c: string) => (ESCAPABLE.has(c) ? c : m));

/** An attachment ID (a UUID, lowercase as the server makes them). */
export const ATTACHMENT_ID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/;

// ![name](eh-att:<uuid>): nothing else is a picture.
const IMAGE = /^!\[((?:\\.|[^\]\\\n]){0,200})\]\(eh-att:([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})\)/;

/**
 * One line of inline Markdown. Linear: delimiters are matched with a stack (no backtracking), and
 * whatever is left unmatched is just text.
 */
export function parseInline(src: string, allowLinks = true): Inline[] {
  const stack: Frame[] = [{ delim: null, nodes: [] }];
  const top = () => stack[stack.length - 1] as Frame;
  let i = 0;
  let text = '';
  const flush = () => {
    pushText(top().nodes, text);
    text = '';
  };
  const delimiter = (d: '**' | '_' | '==') => {
    flush();
    let j = stack.length - 1;
    while (j > 0 && stack[j]?.delim !== d) j--;
    if (j === 0) {
      stack.push({ delim: d, nodes: [] });
      return;
    }
    // Close frame j; anything opened after it and not closed is plain text.
    while (stack.length - 1 > j) {
      const f = stack.pop() as Frame;
      const into = top().nodes;
      pushText(into, f.delim ?? '');
      pushAll(into, f.nodes);
    }
    const f = stack.pop() as Frame;
    if (f.nodes.length > 0) top().nodes.push({ t: d === '**' ? 'b' : d === '==' ? 'mark' : 'i', c: f.nodes });
  };
  while (i < src.length) {
    const ch = src[i] as string;
    if (ch === '\\' && i + 1 < src.length && ESCAPABLE.has(src[i + 1] as string)) {
      text += src[i + 1];
      i += 2;
    } else if (ch === '`') {
      const end = src.indexOf('`', i + 1);
      if (end === -1) {
        text += ch;
        i += 1;
      } else {
        flush();
        if (end > i + 1) top().nodes.push({ t: 'code', v: src.slice(i + 1, end) });
        i = end + 1;
      }
    } else if (ch === '*' && src[i + 1] === '*') {
      delimiter('**');
      i += 2;
    } else if (ch === '_') {
      delimiter('_');
      i += 1;
    } else if (ch === '=' && src[i + 1] === '=') {
      delimiter('==');
      i += 2;
    } else if (ch === '!' && src[i + 1] === '[' && IMAGE.test(src.slice(i))) {
      const m = IMAGE.exec(src.slice(i)) as RegExpExecArray;
      flush();
      top().nodes.push({ t: 'img', id: m[2] as string, alt: unescape(m[1] as string) });
      i += m[0].length;
    } else if (ch === '[' && allowLinks) {
      const m = LINK.exec(src.slice(i));
      if (!m) {
        text += ch;
        i += 1;
        continue;
      }
      flush();
      const label = parseInline(m[1] as string, false);
      const href = safeLink(unescape(m[2] as string));
      if (href && label.length > 0) top().nodes.push({ t: 'link', href, c: label });
      else pushAll(top().nodes, label); // Not a safe address: the words stay, the link goes.
      i += m[0].length;
    } else {
      text += ch;
      i += 1;
    }
  }
  flush();
  while (stack.length > 1) {
    const f = stack.pop() as Frame;
    pushText(top().nodes, f.delim ?? '');
    pushAll(top().nodes, f.nodes);
  }
  return stack[0]?.nodes ?? [];
}

/** A whole text: lines, and runs of list lines as lists. */
export function parseMarkdown(src: string): Block[] {
  const blocks: Block[] = [];
  for (const line of src.replace(/\r\n?/g, '\n').split('\n')) {
    const bullet = BULLET.exec(line);
    const number = bullet ? null : NUMBER.exec(line);
    const kind = bullet ? 'ul' : number ? 'ol' : null;
    if (kind) {
      const item = parseInline(((bullet ?? number) as RegExpExecArray)[1] as string);
      const last = blocks[blocks.length - 1];
      if (last && last.t === kind) last.items.push(item);
      else blocks.push({ t: kind, items: [item] });
    } else {
      blocks.push({ t: 'p', c: parseInline(line) });
    }
  }
  return blocks;
}

/** Any stored text as blocks: plain text is one line per line, with no meaning given to any character. */
export function toBlocks(body: string, format: Format | undefined): Block[] {
  if (format === 'md') return parseMarkdown(body);
  return body.split(/\r\n?|\n/).map((line) => ({ t: 'p', c: line ? [{ t: 'text', v: line }] : [] }));
}

// ---------------------------------------------------------------- writing (blocks -> Markdown)

// "=" is escaped only where it could take part in "==": next to another "=", or at either end of
// a run of text (a run may sit right before or after a highlight). "a = b" is stored as it is.
const escapeText = (s: string) =>
  s
    .replace(/[\\*_`[\]]/g, (c) => `\\${c}`)
    .replace(/=/g, (c, at: number, all: string) => (at === 0 || at === all.length - 1 || all[at - 1] === '=' || all[at + 1] === '=' ? '\\=' : c));

function inlineMd(nodes: Inline[]): string {
  let out = '';
  for (const n of nodes) {
    if (n.t === 'text') out += escapeText(n.v);
    else if (n.t === 'code') out += n.v ? `\`${n.v.replace(/`/g, "'")}\`` : '';
    else if (n.t === 'img') out += ATTACHMENT_ID.test(n.id) ? `![${escapeText(n.alt.replace(/[\r\n]+/g, ' ').slice(0, 200))}](eh-att:${n.id})` : '';
    else {
      const inner = inlineMd(n.c);
      if (!inner) continue;
      if (n.t === 'b') out += `**${inner}**`;
      else if (n.t === 'i') out += `_${inner}_`;
      else if (n.t === 'mark') out += `==${inner}==`;
      else out += `[${inner}](${n.href.replace(/[()\\]/g, (c) => `\\${c}`)})`;
    }
  }
  return out;
}

/** A line that would read as a list item (or would start with spaces we drop) is protected. */
function lineMd(nodes: Inline[]): string {
  const s = inlineMd(nodes);
  const m = /^( {0,3})(\d{1,9})([.)]) /.exec(s);
  if (m) return `${m[1]}${m[2]}\\${m[3]}${s.slice(m[0].length - 1)}`;
  if (/^ {0,3}[-+] /.test(s)) return s.replace(/^( {0,3})([-+])/, '$1\\$2');
  return s;
}

export function toMarkdown(blocks: Block[]): string {
  const lines: string[] = [];
  for (const b of blocks) {
    if (b.t === 'p') lines.push(lineMd(b.c));
    else b.items.forEach((item, n) => lines.push(`${b.t === 'ul' ? '-' : `${n + 1}.`} ${inlineMd(item)}`));
  }
  // Blank lines at the start and end mean nothing.
  while (lines.length && !lines[0]?.trim()) lines.shift();
  while (lines.length && !lines[lines.length - 1]?.trim()) lines.pop();
  return lines.join('\n');
}

// ---------------------------------------------------------------- plain text (cards, previews, mentions)

export function inlineText(nodes: Inline[]): string {
  return nodes.map((n) => (n.t === 'text' || n.t === 'code' ? n.v : n.t === 'img' ? `[${n.alt || 'picture'}]` : inlineText(n.c))).join('');
}

/** The attachment IDs of the pictures in a stored text (in order, no repeats). */
export function imageIds(body: string, format: Format | undefined | null): string[] {
  if (format !== 'md') return [];
  const out: string[] = [];
  const walk = (nodes: Inline[]) => {
    for (const n of nodes) {
      if (n.t === 'img') {
        if (!out.includes(n.id)) out.push(n.id);
      } else if (n.t === 'b' || n.t === 'i' || n.t === 'link') walk(n.c);
    }
  };
  for (const b of parseMarkdown(body)) {
    if (b.t === 'p') walk(b.c);
    else b.items.forEach(walk);
  }
  return out;
}

/** The words of a stored text without any markup: for card titles, previews and @mention checks. */
export function plainText(body: string, format: Format | undefined): string {
  if (format !== 'md') return body;
  return parseMarkdown(body)
    .flatMap((b) => (b.t === 'p' ? [inlineText(b.c)] : b.items.map((item, n) => `${b.t === 'ul' ? '•' : `${n + 1}.`} ${inlineText(item)}`)))
    .join('\n');
}

// ---------------------------------------------------------------- the editor's DOM <-> blocks

/** A picture in the editor: the attachment ID is what counts; the address is only for showing it. */
export function pictureElement(doc: Document, id: string, alt: string, src: string | null): HTMLImageElement {
  const img = doc.createElement('img');
  img.setAttribute('data-eh-att', id);
  img.setAttribute('alt', alt);
  img.setAttribute('referrerpolicy', 'no-referrer');
  img.className = 'rt-img';
  if (src) img.setAttribute('src', src);
  return img;
}

type Marks = { b: boolean; i: boolean; mark: boolean; code: boolean; href: string | null };
type Run = { text: string; m: Marks; img?: { id: string; alt: string } };

const BLOCK_TAGS = new Set(['DIV', 'P', 'H1', 'H2', 'H3', 'H4', 'H5', 'H6', 'BLOCKQUOTE', 'PRE', 'SECTION', 'ARTICLE', 'HEADER', 'FOOTER', 'TABLE', 'TR', 'FIGURE']);
const SKIP_TAGS = new Set(['SCRIPT', 'STYLE', 'TEMPLATE', 'IMG', 'SVG', 'IFRAME', 'OBJECT', 'EMBED', 'VIDEO', 'AUDIO', 'CANVAS', 'NOSCRIPT', 'INPUT', 'TEXTAREA', 'SELECT', 'BUTTON']);

/** Runs of text with the same marks -> nested inline nodes (link outside, then bold, italic, highlight, code). */
function runsToInline(runs: Run[]): Inline[] {
  const group = <K extends keyof Marks>(list: Run[], key: K): Run[][] => {
    const out: Run[][] = [];
    for (const r of list) {
      const last = out[out.length - 1];
      if (last && (last[0] as Run).m[key] === r.m[key]) last.push(r);
      else out.push([r]);
    }
    return out;
  };
  const leaf = (list: Run[]): Inline[] => {
    const out: Inline[] = [];
    for (const r of list) {
      if (r.img) out.push({ t: 'img', id: r.img.id, alt: r.img.alt });
      else if (r.m.code) {
        const last = out[out.length - 1];
        if (last && last.t === 'code') last.v += r.text;
        else out.push({ t: 'code', v: r.text });
      } else pushText(out, r.text);
    }
    return out;
  };
  const marked = (list: Run[]): Inline[] => group(list, 'mark').flatMap((g) => ((g[0] as Run).m.mark ? [{ t: 'mark', c: leaf(g) } as Inline] : leaf(g)));
  const italic = (list: Run[]): Inline[] => group(list, 'i').flatMap((g) => ((g[0] as Run).m.i ? [{ t: 'i', c: marked(g) } as Inline] : marked(g)));
  const bold = (list: Run[]): Inline[] => group(list, 'b').flatMap((g) => ((g[0] as Run).m.b ? [{ t: 'b', c: italic(g) } as Inline] : italic(g)));
  return group(runs, 'href').flatMap((g) => {
    const href = (g[0] as Run).m.href;
    return href ? [{ t: 'link', href, c: bold(g) } as Inline] : bold(g);
  });
}

const trimRuns = (runs: Run[]): Run[] => runs.filter((r) => r.text !== '' || r.img);

/** A line holds nothing: no words and no picture. */
const blankLine = (nodes: Inline[]) => inlineText(nodes).trim() === '' && !nodes.some((n) => n.t === 'img');

/**
 * Reads what is in the editor: only the meaning we support survives (lines, lists, bold, italic,
 * code, safe links). Everything else (styles, classes, images, scripts, unknown tags) is dropped
 * and only its words are kept.
 */
export function domToBlocks(root: Node): Block[] {
  const blocks: Block[] = [];
  let line: Run[] = [];
  const endLine = (force: boolean) => {
    const runs = trimRuns(line);
    if (runs.length > 0 || force) blocks.push({ t: 'p', c: runsToInline(runs) });
    line = [];
  };

  const inlineWalk = (node: Node, m: Marks, out: Run[], onBreak: () => void) => {
    if (node.nodeType === 3) {
      out.push({ text: (node.nodeValue ?? '').replace(/\u00a0/g, ' ').replace(/[\r\n\t]+/g, ' '), m });
      return;
    }
    if (node.nodeType !== 1) return;
    const el = node as Element;
    const tag = el.tagName.toUpperCase();
    if (tag === 'IMG') {
      // Only a picture this board put there (an attachment ID); its address is never read.
      const id = el.getAttribute('data-eh-att') ?? '';
      if (ATTACHMENT_ID.test(id)) out.push({ text: '', m: { ...m, href: null, code: false }, img: { id, alt: (el.getAttribute('alt') ?? '').slice(0, 200) } });
      return;
    }
    if (SKIP_TAGS.has(tag)) return;
    if (tag === 'BR') {
      onBreak();
      return;
    }
    let next = m;
    if (tag === 'B' || tag === 'STRONG') next = { ...m, b: true };
    else if (tag === 'I' || tag === 'EM') next = { ...m, i: true };
    else if (tag === 'MARK') next = { ...m, mark: true };
    else if (tag === 'CODE' || tag === 'KBD' || tag === 'SAMP' || tag === 'TT') next = { ...m, code: true };
    else if (tag === 'A') {
      const href = safeLink(el.getAttribute('href') ?? '');
      if (href && !m.href) next = { ...m, href };
    } else if (tag === 'SPAN') {
      const style = (el as HTMLElement).style;
      const weight = style?.fontWeight ?? '';
      if (weight === 'bold' || Number(weight) >= 600) next = { ...next, b: true };
      if (style?.fontStyle === 'italic') next = { ...next, i: true };
      const bg = (style?.backgroundColor ?? '').replace(/\s/g, '');
      if (bg && !['transparent', 'initial', 'inherit', 'unset'].includes(bg) && !/^rgba\(.*,0\)$/.test(bg)) next = { ...next, mark: true };
    }
    el.childNodes.forEach((c) => inlineWalk(c, next, out, onBreak));
  };

  const plain: Marks = { b: false, i: false, mark: false, code: false, href: null };

  const listWalk = (el: Element, kind: 'ul' | 'ol', items: Inline[][]) => {
    el.childNodes.forEach((child) => {
      if (child.nodeType !== 1) return;
      const c = child as Element;
      const tag = c.tagName.toUpperCase();
      if (tag === 'UL' || tag === 'OL') {
        listWalk(c, kind, items); // A list inside a list: its items join the outer one.
        return;
      }
      if (tag !== 'LI') return;
      let runs: Run[] = [];
      const finish = () => {
        const r = trimRuns(runs);
        if (r.length > 0) items.push(runsToInline(r));
        runs = [];
      };
      c.childNodes.forEach((n) => {
        if (n.nodeType === 1 && ['UL', 'OL'].includes((n as Element).tagName.toUpperCase())) {
          finish();
          listWalk(n as Element, kind, items);
        } else inlineWalk(n, plain, runs, () => runs.push({ text: ' ', m: plain }));
      });
      finish();
    });
  };

  const blockWalk = (node: Node) => {
    node.childNodes.forEach((child) => {
      if (child.nodeType === 1) {
        const el = child as Element;
        const tag = el.tagName.toUpperCase();
        if (SKIP_TAGS.has(tag) && tag !== 'IMG') return; // A picture of ours is read by inlineWalk.
        if (tag === 'UL' || tag === 'OL') {
          if (trimRuns(line).length) endLine(false);
          const kind = tag === 'UL' ? 'ul' : 'ol';
          const items: Inline[][] = [];
          listWalk(el, kind, items);
          if (items.length) blocks.push({ t: kind, items });
          return;
        }
        if (BLOCK_TAGS.has(tag) || tag === 'LI') {
          if (trimRuns(line).length) endLine(false);
          blockWalk(el);
          if (trimRuns(line).length) endLine(false);
          return;
        }
        if (tag === 'BR') {
          endLine(true);
          return;
        }
      }
      inlineWalk(child, plain, line, () => endLine(true));
    });
  };
  blockWalk(root);
  if (trimRuns(line).length) endLine(false);
  // Trim empty lines at both ends.
  while (blocks.length && blocks[0]?.t === 'p' && blankLine((blocks[0] as { c: Inline[] }).c)) blocks.shift();
  while (blocks.length) {
    const last = blocks[blocks.length - 1] as Block;
    if (last.t === 'p' && blankLine(last.c)) blocks.pop();
    else break;
  }
  return blocks;
}

/**
 * Builds the editor's content from blocks, element by element (never from an HTML string).
 * `imageSrc` gives a picture's address (the protected route); without one it shows its name.
 */
export function blocksToDom(doc: Document, blocks: Block[], imageSrc?: (id: string) => string | null): DocumentFragment {
  const frag = doc.createDocumentFragment();
  const inline = (parent: Node, nodes: Inline[]) => {
    for (const n of nodes) {
      if (n.t === 'text') parent.appendChild(doc.createTextNode(n.v));
      else if (n.t === 'img') {
        if (!ATTACHMENT_ID.test(n.id)) continue;
        parent.appendChild(pictureElement(doc, n.id, n.alt, imageSrc?.(n.id) ?? null));
      }
      else if (n.t === 'code') {
        const el = doc.createElement('code');
        el.textContent = n.v;
        parent.appendChild(el);
      } else {
        const el = doc.createElement(n.t === 'b' ? 'b' : n.t === 'i' ? 'i' : n.t === 'mark' ? 'mark' : 'a');
        if (n.t === 'link') {
          const href = safeLink(n.href);
          if (!href) {
            inline(parent, n.c);
            continue;
          }
          el.setAttribute('href', href);
        }
        inline(el, n.c);
        parent.appendChild(el);
      }
    }
  };
  for (const b of blocks) {
    if (b.t === 'p') {
      const div = doc.createElement('div');
      if (b.c.length) inline(div, b.c);
      else div.appendChild(doc.createElement('br'));
      frag.appendChild(div);
    } else {
      const list = doc.createElement(b.t);
      for (const item of b.items) {
        const li = doc.createElement('li');
        inline(li, item);
        list.appendChild(li);
      }
      frag.appendChild(list);
    }
  }
  return frag;
}
