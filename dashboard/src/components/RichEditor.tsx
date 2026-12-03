import { useEffect, useMemo, useRef, useState, type KeyboardEvent as ReactKeyboardEvent } from 'react';
import { attachmentUrl } from '../api';
import { filterSuggestions, mentionQuery } from '../mentions';
import { blocksToDom, domToBlocks, pictureElement, safeLink, toBlocks, toMarkdown, type Format } from '../richtext';
import type { Attachment, Mentionable } from '../types';
import { ACCEPT_FILES, ACCEPT_PICTURES } from './Attachments';

/**
 * Attaching files (WordPress edition, 0.13.0): `upload` sends one file and gives back the new
 * attachment (or null after showing why not). Pictures go into the text; other files are listed
 * by the parent. `known` are files already part of this text, so their pictures show while editing.
 */
export type EditorFiles = { ticketId: string; upload: (file: File) => Promise<Attachment | null>; known?: Attachment[] };

/** The selection of the editor's own tree (a Shadow DOM in WordPress keeps its own in Chrome). */
function selectionOf(el: HTMLElement): Selection | null {
  const root = el.getRootNode() as (Document | ShadowRoot) & { getSelection?: () => Selection | null };
  return typeof root.getSelection === 'function' ? root.getSelection() : document.getSelection();
}

function rangeInside(el: HTMLElement): Range | null {
  const sel = selectionOf(el);
  if (!sel || sel.rangeCount === 0) return null;
  const range = sel.getRangeAt(0);
  return el.contains(range.commonAncestorContainer) ? range : null;
}

function exec(command: string, value?: string) {
  // execCommand keeps the browser's own undo (Ctrl+Z) working; its output is cleaned when read.
  return document.execCommand(command, false, value);
}

type Props = {
  id: string;
  label: string;
  /** What is in the box at first (an edit): plain or rich text. */
  initialBody?: string;
  initialFormat?: Format;
  /** Called with the Markdown after every change. */
  onChange: (markdown: string) => void;
  placeholder?: string;
  autoFocus?: boolean;
  /** Typing "@" offers these people (only those who can read it: the server decides who they are). */
  mentions?: { people: Mentionable[]; onPick: (p: Mentionable) => void };
  /** Attaching files and pictures (left out: no buttons, and files cannot be pasted or dropped). */
  files?: EditorFiles;
};

type Query = { query: string; start: number };

/** A toolbar button. It keeps the focus (and the selection) in the box when clicked. */
function Tool({ label, text, onClick, className = '' }: { label: string; text: string; onClick: () => void; className?: string }) {
  return (
    <button type="button" className={`btn btn-small rt-tool ${className}`.trim()} aria-label={label} title={label} onMouseDown={(e) => e.preventDefault()} onClick={onClick}>
      {text}
    </button>
  );
}

/**
 * A small rich-text box: bold, italic, lists, links and code; nothing else. What it holds is read
 * back through domToBlocks(), which keeps only that meaning, so pasted or injected markup cannot
 * survive. Paste is always plain text; dropping things into it is refused.
 */
export function RichEditor({ id, label, initialBody = '', initialFormat = 'text', onChange, placeholder, autoFocus, mentions, files }: Props) {
  const box = useRef<HTMLDivElement>(null);
  const pictureInput = useRef<HTMLInputElement>(null);
  const fileInput = useRef<HTMLInputElement>(null);
  const saved = useRef<Range | null>(null);
  const queryNode = useRef<Text | null>(null); // The text where an @mention is being typed.
  const [query, setQuery] = useState<Query | null>(null);
  const [linkError, setLinkError] = useState<string | null>(null);
  const people = mentions?.people;
  const suggestions = useMemo(() => (query && people ? filterSuggestions(people, query.query) : []), [people, query]);

  // Fill the box once, element by element.
  const first = useRef({ body: initialBody, format: initialFormat, autoFocus, files });
  useEffect(() => {
    const el = box.current;
    if (!el) return;
    const f = first.current.files;
    // Only pictures that are files of this text get an address (the protected route).
    const src = (picId: string) => (f && f.known?.some((a) => a.id === picId && a.image) ? attachmentUrl(f.ticketId, picId) || null : null);
    el.replaceChildren(blocksToDom(el.ownerDocument, toBlocks(first.current.body, first.current.format), src));
    if (first.current.autoFocus) {
      el.focus();
      const sel = selectionOf(el);
      if (sel) {
        const r = el.ownerDocument.createRange();
        r.selectNodeContents(el);
        r.collapse(false);
        sel.removeAllRanges();
        sel.addRange(r);
      }
    }
  }, []);

  const emit = () => {
    const el = box.current;
    if (el) onChange(toMarkdown(domToBlocks(el)));
  };

  const remember = () => {
    const el = box.current;
    if (!el) return;
    const r = rangeInside(el);
    if (r) saved.current = r.cloneRange();
    // Is a mention being typed?
    if (!people) return;
    const sel = selectionOf(el);
    const node = sel?.anchorNode;
    if (sel && sel.isCollapsed && node && node.nodeType === 3 && el.contains(node)) {
      const q = mentionQuery((node as Text).data.slice(0, sel.anchorOffset).replace(/\u00a0/g, ' '));
      queryNode.current = q ? (node as Text) : null;
      setQuery(q);
    } else setQuery(null);
  };

  /** Puts the focus and the remembered selection back (a toolbar button or a prompt took them). */
  const restore = (): Range | null => {
    const el = box.current;
    if (!el) return null;
    el.focus();
    const sel = selectionOf(el);
    const r = saved.current;
    if (sel && r && el.contains(r.commonAncestorContainer)) {
      sel.removeAllRanges();
      sel.addRange(r);
      return r;
    }
    return rangeInside(el);
  };

  const run = (command: string) => {
    restore();
    exec(command);
    emit();
    remember();
  };

  const toggleCode = () => {
    const el = box.current;
    const range = restore();
    if (!el || !range) return;
    let n: Node | null = range.commonAncestorContainer;
    while (n && n !== el && !(n.nodeType === 1 && (n as Element).tagName === 'CODE')) n = n.parentNode;
    if (n && n !== el) {
      (n as Element).replaceWith(el.ownerDocument.createTextNode(n.textContent ?? ''));
    } else {
      const text = range.toString();
      if (!text || /\n/.test(text)) return;
      const code = el.ownerDocument.createElement('code');
      code.textContent = text;
      range.deleteContents();
      range.insertNode(code);
      const after = el.ownerDocument.createRange();
      after.setStartAfter(code);
      after.collapse(true);
      const sel = selectionOf(el);
      sel?.removeAllRanges();
      sel?.addRange(after);
    }
    emit();
    remember();
  };

  /**
   * Highlight (0.13.4): wraps each selected piece of text in <mark>, one text piece at a time, so a
   * selection over several lines or list items stays tidy. If everything selected is already
   * highlighted (or the cursor is inside a highlight), the highlight is taken off instead.
   */
  const toggleHighlight = () => {
    const el = box.current;
    const range = restore();
    if (!el || !range) return;
    const doc = el.ownerDocument;
    const markOf = (start: Node | null): Element | null => {
      for (let n = start; n && n !== el; n = n.parentNode) if (n.nodeType === 1 && (n as Element).tagName === 'MARK') return n as Element;
      return null;
    };
    const common = range.commonAncestorContainer;
    const root = common.nodeType === 3 ? (common.parentNode ?? el) : common;
    const texts: Text[] = [];
    if (common.nodeType === 3) texts.push(common as Text);
    else {
      const walker = doc.createTreeWalker(root, NodeFilter.SHOW_TEXT);
      for (let n = walker.nextNode(); n; n = walker.nextNode()) if ((n as Text).data && range.intersectsNode(n)) texts.push(n as Text);
    }
    if (range.collapsed || texts.every((t) => markOf(t))) {
      const marks = new Set<Element>();
      const atCursor = markOf(range.startContainer);
      if (atCursor) marks.add(atCursor);
      for (const t of texts) {
        const m = markOf(t);
        if (m) marks.add(m);
      }
      for (const m of marks) {
        const parent = m.parentNode;
        if (!parent) continue;
        while (m.firstChild) parent.insertBefore(m.firstChild, m);
        parent.removeChild(m);
      }
    } else {
      const { startContainer, startOffset, endContainer, endOffset } = range;
      let last: Element | null = null;
      for (const t of texts) {
        if (markOf(t)) continue;
        const from = t === startContainer ? startOffset : 0;
        const to = t === endContainer ? endOffset : t.data.length;
        if (from >= to) continue;
        if (to < t.data.length) t.splitText(to);
        const piece = from > 0 ? t.splitText(from) : t;
        const mark = doc.createElement('mark');
        piece.parentNode?.insertBefore(mark, piece);
        mark.appendChild(piece);
        last = mark;
      }
      if (last) {
        const after = doc.createRange();
        after.setStartAfter(last);
        after.collapse(true);
        const sel = selectionOf(el);
        sel?.removeAllRanges();
        sel?.addRange(after);
      }
    }
    emit();
    remember();
  };

  const addLink = () => {
    const el = box.current;
    if (!el) return;
    const typed = window.prompt('Link address (starting with https://, http:// or mailto:)', 'https://');
    if (typed === null) return;
    const href = safeLink(typed);
    if (!href) {
      setLinkError('That address cannot be a link: use one starting with https://, http:// or mailto:');
      return;
    }
    setLinkError(null);
    const range = restore();
    if (!range) return;
    if (range.collapsed) {
      const a = el.ownerDocument.createElement('a');
      a.setAttribute('href', href);
      a.textContent = href;
      range.insertNode(a);
      const after = el.ownerDocument.createRange();
      after.setStartAfter(a);
      after.collapse(true);
      const sel = selectionOf(el);
      sel?.removeAllRanges();
      sel?.addRange(after);
    } else exec('createLink', href);
    emit();
    remember();
  };

  /** Puts a just-uploaded picture where the cursor was (or at the end). */
  const insertPicture = (att: Attachment) => {
    const el = box.current;
    if (!el || !files) return;
    const img = pictureElement(el.ownerDocument, att.id, att.name, attachmentUrl(files.ticketId, att.id) || null);
    const range = restore();
    if (range) {
      range.deleteContents();
      range.insertNode(img);
      const after = el.ownerDocument.createRange();
      after.setStartAfter(img);
      after.collapse(true);
      const sel = selectionOf(el);
      sel?.removeAllRanges();
      sel?.addRange(after);
    } else el.appendChild(img);
    emit();
    remember();
  };

  /** Uploads files one by one; pictures go into the text, other files are listed by the parent. */
  const attach = async (list: FileList | File[] | null, asPictures: boolean) => {
    if (!files || !list) return;
    for (const file of Array.from(list).slice(0, 10)) {
      const att = await files.upload(file);
      if (att && att.image && asPictures) insertPicture(att);
    }
  };

  const pick = (p: Mentionable) => {
    const el = box.current;
    const q = query;
    const node = queryNode.current;
    if (!el || !q || !node || !el.contains(node)) return;
    const typedEnd = q.start + 1 + q.query.length;
    const inserted = `@${p.display_name}\u00a0`;
    node.data = node.data.slice(0, q.start) + inserted + node.data.slice(typedEnd);
    el.focus();
    const sel = selectionOf(el);
    const r = el.ownerDocument.createRange();
    r.setStart(node, Math.min(node.data.length, q.start + inserted.length));
    r.collapse(true);
    sel?.removeAllRanges();
    sel?.addRange(r);
    mentions?.onPick(p);
    setQuery(null);
    emit();
  };

  return (
    <div className="rt-editor">
      <span id={`${id}-label`} className="rt-label">
        {label}
      </span>
      <div className="rt-toolbar" role="toolbar" aria-label={`Formatting for ${label.toLowerCase()}`}>
        <Tool label="Bold" text="B" className="rt-b" onClick={() => run('bold')} />
        <Tool label="Italic" text="I" className="rt-i" onClick={() => run('italic')} />
        <Tool label="Highlight" text="H" className="rt-mark" onClick={toggleHighlight} />
        <Tool label="Bulleted list" text="• List" onClick={() => run('insertUnorderedList')} />
        <Tool label="Numbered list" text="1. List" onClick={() => run('insertOrderedList')} />
        <Tool label="Link" text="Link" onClick={addLink} />
        <Tool label="Code" text="</>" className="rt-code" onClick={toggleCode} />
        {files && (
          <>
            <Tool label="Add a picture" text="Picture" onClick={() => pictureInput.current?.click()} />
            <Tool label="Attach a file" text="File" onClick={() => fileInput.current?.click()} />
          </>
        )}
      </div>
      {files && (
        <>
          <input
            ref={pictureInput}
            type="file"
            accept={ACCEPT_PICTURES}
            multiple
            hidden
            aria-label="Choose a picture"
            onChange={(e) => {
              void attach(e.target.files ? Array.from(e.target.files) : null, true);
              e.target.value = '';
            }}
          />
          <input
            ref={fileInput}
            type="file"
            accept={ACCEPT_FILES}
            multiple
            hidden
            aria-label="Choose a file"
            onChange={(e) => {
              void attach(e.target.files ? Array.from(e.target.files) : null, false);
              e.target.value = '';
            }}
          />
        </>
      )}
      <div
        id={id}
        ref={box}
        className="rt-box"
        contentEditable
        suppressContentEditableWarning
        role="textbox"
        aria-multiline="true"
        aria-labelledby={`${id}-label`}
        data-placeholder={placeholder}
        spellCheck
        onInput={() => {
          emit();
          remember();
        }}
        onKeyUp={remember}
        onMouseUp={remember}
        onBlur={remember}
        onPaste={(e) => {
          // Only the words come in: no styles, images or hidden markup from other pages. A pasted
          // picture FILE (a screenshot) is uploaded and shown from our own protected route.
          e.preventDefault();
          const pasted = Array.from(e.clipboardData.files ?? []);
          if (files && pasted.length > 0) {
            remember();
            void attach(pasted, true);
            return;
          }
          const text = e.clipboardData.getData('text/plain');
          if (text) exec('insertText', text);
          emit();
        }}
        onDragOver={(e) => {
          if (files && Array.from(e.dataTransfer.types).includes('Files')) e.preventDefault();
        }}
        onDrop={(e) => {
          // Dropped markup is refused; dropped files are uploaded (pictures go into the text).
          e.preventDefault();
          const dropped = Array.from(e.dataTransfer.files ?? []);
          if (files && dropped.length > 0) void attach(dropped, true);
        }}
        onKeyDown={(e: ReactKeyboardEvent) => {
          if (e.key === 'Escape' && query) {
            e.stopPropagation(); // Close the suggestions, not the ticket.
            e.nativeEvent.stopImmediatePropagation();
            setQuery(null);
          }
        }}
      />
      {suggestions.length > 0 && (
        <div className="suggest" role="group" aria-label="People you can mention">
          {suggestions.map((p) => (
            <button key={p.user_id} type="button" className="btn btn-small" onMouseDown={(e) => e.preventDefault()} onClick={() => pick(p)}>
              {p.display_name}
              {p.role === 'client' ? ' (client)' : ''}
            </button>
          ))}
        </div>
      )}
      {linkError && (
        <p className="state-error small" role="alert">
          {linkError}
        </p>
      )}
    </div>
  );
}
