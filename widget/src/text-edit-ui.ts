// The "click some text and rewrite it" experience for Content change tickets.
// Step 1: click the text (hover shows an outline). Step 2: a floating box over it, pre-filled.
// Nothing on the client's page is touched: the outline and the box live in our Shadow DOM.
import { ChangeWatcher, checkEditable, cleanEditedText, MAX_EDIT_TEXT, type ContentEdit } from './content-edit';
import { h } from './dom';
import { anchorPin, buildSelector, elementAt, type PinAnchor } from './selector';

export type TextEditResult = { edit: ContentEdit; pin: PinAnchor };

type Hooks = {
  host: HTMLElement;
  layer: HTMLElement;
  onDone: (r: TextEditResult) => void;
  onCancel: () => void;
};

/** Starts the picker inside `layer`. Returns a function that stops everything and removes it. */
export function runTextEdit({ host, layer, onDone, onCancel }: Hooks): () => void {
  const root = h('div');
  layer.append(root);
  let watcher: ChangeWatcher | null = null;
  const cleanups: (() => void)[] = [];

  const stop = () => {
    watcher?.stop();
    for (const c of cleanups.splice(0)) c();
    root.remove();
  };
  const cancel = () => {
    stop();
    onCancel();
  };
  const onKey = (e: KeyboardEvent) => {
    if (e.key === 'Escape') {
      e.stopPropagation();
      cancel();
    }
  };
  document.addEventListener('keydown', onKey, true);
  cleanups.push(() => document.removeEventListener('keydown', onKey, true));

  // ---- step 1: choose the text
  const outline = h('div', { class: 'outline', hidden: true });
  const overlay = h('div', { class: 'overlay' });
  const message = h('p', { role: 'status' }, 'Click the text you would like to change.');
  const cancelBtn = h('button', { class: 'btn plain', type: 'button' }, 'Cancel');
  cancelBtn.addEventListener('click', cancel);
  const banner = h('div', { class: 'banner', role: 'group', 'aria-label': 'Choose the text to change' }, message, h('div', { class: 'row' }, cancelBtn));
  root.append(overlay, outline, banner);

  const place = (el: Element) => {
    const r = el.getBoundingClientRect();
    outline.style.left = `${r.left - 3}px`;
    outline.style.top = `${r.top - 3}px`;
    outline.style.width = `${r.width + 6}px`;
    outline.style.height = `${r.height + 6}px`;
    outline.hidden = false;
    return r;
  };

  overlay.addEventListener('pointermove', (e) => {
    const el = elementAt(document, e.clientX, e.clientY, host);
    if (el && checkEditable(el, host).ok) place(el);
    else outline.hidden = true;
  });
  overlay.addEventListener('click', (e) => {
    const el = elementAt(document, e.clientX, e.clientY, host);
    const check = checkEditable(el, host);
    if (!el || !check.ok) {
      message.textContent = check.ok ? 'Click on the text of the page itself.' : check.reason;
      return;
    }
    openEditor(el, check.text, e.clientX, e.clientY);
  });

  // ---- step 2: rewrite it
  function openEditor(el: Element, before: string, x: number, y: number): void {
    overlay.remove();
    banner.remove();
    place(el);
    watcher = new ChangeWatcher(el, before);

    const box = h('textarea', { id: 'te', rows: '4', maxlength: String(MAX_EDIT_TEXT * 2) });
    box.value = before;
    const note = h('p', { class: 'hint', role: 'status' });
    const error = h('div', { class: 'error', role: 'alert', hidden: true });
    const use = h('button', { class: 'btn primary', type: 'button' }, 'Use this change');
    const back = h('button', { class: 'btn plain', type: 'button' }, 'Cancel');
    back.addEventListener('click', cancel);
    const editor = h(
      'div',
      { class: 'editbox', role: 'dialog', 'aria-label': 'Change this text' },
      h('label', { for: 'te' }, 'Change the text to what it should say'),
      box,
      note,
      error,
      h('div', { class: 'actions' }, back, use),
    );
    root.append(editor);

    const position = () => {
      const r = place(el);
      const width = Math.min(window.innerWidth - 16, Math.max(280, Math.min(r.width, 520)));
      const left = Math.max(8, Math.min(r.left, window.innerWidth - width - 8));
      const below = r.bottom + 8;
      editor.style.width = `${width}px`;
      editor.style.left = `${left}px`;
      editor.style.top = `${below + 220 > window.innerHeight ? Math.max(8, r.top - 228) : below}px`;
    };
    position();
    window.addEventListener('scroll', position, true);
    window.addEventListener('resize', position);
    cleanups.push(() => {
      window.removeEventListener('scroll', position, true);
      window.removeEventListener('resize', position);
    });

    // Tell the person if the page rewrites this text by itself while they type.
    const warn = new MutationObserver(() => {
      if (watcher?.check()) note.textContent = 'Heads up: this text changes by itself on the page. We will let the team know.';
    });
    warn.observe(el, { subtree: true, childList: true, characterData: true });
    cleanups.push(() => warn.disconnect());

    use.addEventListener('click', () => {
      const after = cleanEditedText(box.value);
      if (!after || after === before) {
        error.textContent = after ? 'The text is still the same. Change it, or press Cancel.' : 'Please write what the text should say.';
        error.hidden = false;
        box.focus();
        return;
      }
      // The page may have changed since it was picked: say so rather than guess.
      const result: TextEditResult = {
        edit: { selector: buildSelector(el) || null, before, after, dynamic: watcher?.check() ?? false },
        pin: anchorPin(el, x, y),
      };
      stop();
      onDone(result);
    });
    box.focus();
    box.select();
  }

  cancelBtn.focus();
  return stop;
}
