import { beforeEach, describe, expect, it, vi } from 'vitest';
import { ChangeWatcher, checkEditable, cleanEditedText, MAX_EDIT_TEXT, readText } from '../src/content-edit';
import { collectAnswers, fetchConfig, fieldLabel, GENERAL, kindChoices, parseConfig } from '../src/form-types';
import { buildPayload, type PayloadInput } from '../src/payload';

const host = document.createElement('eh-feedback-widget');

beforeEach(() => {
  document.body.innerHTML = '';
  document.body.append(host);
});

function page(html: string): void {
  document.body.insertAdjacentHTML('afterbegin', html);
}

describe('which text may be edited', () => {
  it('accepts ordinary text and returns it trimmed', () => {
    page('<h1 id="t">  Welcome to\nour shop </h1>');
    const r = checkEditable(document.getElementById('t'), host);
    expect(r).toEqual({ ok: true, text: 'Welcome to\nour shop' });
  });

  it('refuses form fields, private boxes and anything that contains or sits inside them', () => {
    page(`
      <input id="i" value="secret">
      <textarea id="ta">secret</textarea>
      <div id="priv" data-feedback-private>Card 4242</div>
      <p id="inside-priv" data-feedback-private><span id="deep">deep text</span></p>
      <div id="edit" contenteditable="true">Editable</div>
      <label id="wrap">Name <input value="x"></label>
      <select id="s"><option>One</option></select>`);
    for (const id of ['i', 'ta', 'priv', 'deep', 'edit', 'wrap', 's']) {
      const r = checkEditable(document.getElementById(id), host);
      expect(r.ok, id).toBe(false);
    }
  });

  it('refuses our own widget, empty or huge text, the whole page, and scripts', () => {
    page('<p id="empty">   </p><p id="huge"></p><script id="sc">var a = 1;</script>');
    document.getElementById('huge')!.textContent = 'x'.repeat(MAX_EDIT_TEXT + 1);
    host.textContent = 'widget text';
    expect(checkEditable(host, host).ok).toBe(false);
    expect(checkEditable(document.getElementById('empty'), host).ok).toBe(false);
    expect(checkEditable(document.getElementById('huge'), host).ok).toBe(false);
    expect(checkEditable(document.body, host).ok).toBe(false);
    expect(checkEditable(document.documentElement, host).ok).toBe(false);
    expect(checkEditable(document.getElementById('sc'), host).ok).toBe(false);
    expect(checkEditable(null, host).ok).toBe(false);
  });

  it('never changes the page', () => {
    page('<p id="p">Hello <b>there</b></p>');
    const before = document.body.innerHTML;
    const el = document.getElementById('p')!;
    checkEditable(el, host);
    const w = new ChangeWatcher(el, readText(el));
    w.check();
    w.stop();
    expect(document.body.innerHTML).toBe(before);
  });
});

describe('text that changes underneath', () => {
  it('stays "not dynamic" while the page leaves the text alone', () => {
    page('<p id="p">Stable</p>');
    const el = document.getElementById('p')!;
    const w = new ChangeWatcher(el, 'Stable');
    expect(w.check()).toBe(false);
    w.stop();
  });

  it('notices a script rewriting the text (a slider, a counter, a JavaScript-drawn page)', async () => {
    page('<p id="p">Slide one</p>');
    const el = document.getElementById('p')!;
    const w = new ChangeWatcher(el, 'Slide one');
    el.textContent = 'Slide two';
    await Promise.resolve(); // let the page's change be reported
    expect(w.check()).toBe(true);
    el.textContent = 'Slide one'; // changing back later does not undo the flag
    expect(w.check()).toBe(true);
    w.stop();
  });

  it('notices the element being removed from the page', () => {
    page('<p id="p">Gone soon</p>');
    const el = document.getElementById('p')!;
    const w = new ChangeWatcher(el, 'Gone soon');
    el.remove();
    expect(w.check()).toBe(true);
    w.stop();
  });

  it('cleans the typed text for the Worker', () => {
    expect(cleanEditedText('  New\r\ntext\u0000\u0007 ')).toBe('New\ntext');
  });
});

describe('ticket types in the form', () => {
  it('reads the Worker answer and puts General first', () => {
    const types = parseConfig({
      types: [
        { key: 'bug', name: 'Bug', icon: '🐞', fields: [{ key: 'steps', label: 'Steps', hint: 'One by one', max: 100 }, { label: 'no key' }, { key: 'x' }] },
        { key: 'general', name: 'General', icon: '💬', fields: [] },
        { key: 'evil', name: 'Unknown type', fields: [] },
        { key: 'bug', name: 'Duplicate', fields: [] },
      ],
    });
    expect(types.map((t) => t.key)).toEqual(['general', 'bug']);
    expect(types[1]!.fields).toEqual([{ key: 'steps', label: 'Steps', hint: 'One by one', max: 100 }]);
  });

  it('falls back to a plain General comment when the answer is missing or odd', () => {
    for (const bad of [null, undefined, {}, { types: 'x' }, { types: [] }, { types: [{ key: 7 }] }]) {
      expect(parseConfig(bad)).toEqual([GENERAL]);
    }
  });

  it('never throws when the Worker cannot be reached', async () => {
    const down = vi.fn().mockRejectedValue(new Error('offline'));
    expect(await fetchConfig('https://api.test', 'pk_x', down as unknown as typeof fetch)).toEqual([GENERAL]);
    const notOk = vi.fn().mockResolvedValue(new Response('{}', { status: 403 }));
    expect(await fetchConfig('https://api.test', 'pk_x', notOk as unknown as typeof fetch)).toEqual([GENERAL]);
    const ok = vi.fn().mockResolvedValue(Response.json({ types: [{ key: 'question', name: 'Question/idea', fields: [] }] }));
    const types = await fetchConfig('https://api.test', 'pk_x', ok as unknown as typeof fetch);
    expect(types.map((t) => t.key)).toEqual(['general', 'question']);
    expect(ok.mock.calls[0]![0]).toBe('https://api.test/v1/projects/pk_x/config');
    expect(ok.mock.calls[0]![1]).toMatchObject({ credentials: 'omit' });
  });

  it('sends only the answers that belong to the type and are not blank', () => {
    const bug = { key: 'bug', name: 'Bug', icon: null, fields: [{ key: 'a', label: 'A', hint: null, max: 5 }, { key: 'b', label: 'B', hint: null, max: 50 }] };
    expect(collectAnswers(bug, { a: '  123456789 ', b: '   ', other: 'not mine' })).toEqual({ a: '12345' });
  });
});

describe('payload for types and content changes', () => {
  const base: PayloadInput = {
    comment: '',
    guest: { name: 'Sam', email: 'sam@example.com' },
    turnstileToken: 'tok',
    pageHref: 'https://site.test/',
    pin: null,
    info: { browser: null, browser_version: null, os: null, device: null, screen_w: 1, screen_h: 1, viewport_w: 1, viewport_h: 1, device_pixel_ratio: 1 },
    consoleErrors: [],
    screenshot: { status: 'skipped', reason: null },
  };

  it('carries the type, its answers and a title from the first answer', () => {
    const p = buildPayload({ ...base, type: 'bug', answers: { what_happened: 'The menu will not open' } });
    expect(p).toMatchObject({ type: 'bug', body: '', title: 'The menu will not open', custom_fields: { what_happened: 'The menu will not open' } });
    expect(p.capture).not.toHaveProperty('content_before');
  });

  it('carries before, after and the selector for a content change', () => {
    const p = buildPayload({ ...base, type: 'content_change', edit: { selector: 'main > h1', before: 'Welcome', after: 'Welcome back', dynamic: true } });
    expect(p.title).toBe('Change text: Welcome');
    expect(p.capture).toMatchObject({ element_selector: 'main > h1', content_before: 'Welcome', content_after: 'Welcome back', content_dynamic: true });
  });

  it('is a General comment by default', () => {
    const p = buildPayload({ ...base, comment: 'Hi' });
    expect(p).toMatchObject({ type: 'general', custom_fields: {} });
  });
});

describe('"What kind of feedback?" buttons', () => {
  const t = (key: string, name: string) => ({ key, name, icon: null, fields: [] });

  it('puts the specific kinds first in plain words, "Something else" (General) last', () => {
    const list = kindChoices([t('general', 'General'), t('bug', 'Bug'), t('content_change', 'Content change'), t('design_tweak', 'Design tweak'), t('question', 'Question/idea')]);
    expect(list.map((k) => k.label)).toEqual(['Something is broken', 'Change the words', 'Change how it looks', 'Question or idea', 'Something else']);
    expect(list.map((k) => k.type.key)).toEqual(['bug', 'content_change', 'design_tweak', 'question', 'general']);
  });

  it('asks the Bug questions in plainer words, but keeps wording a project changed', () => {
    expect(fieldLabel({ key: 'what_happened', label: 'What happened?', hint: null, max: 10 })).toBe('What’s wrong?');
    expect(fieldLabel({ key: 'expected', label: 'What did you expect?', hint: null, max: 10 })).toBe('What should it be instead?');
    expect(fieldLabel({ key: 'expected', label: 'Our own question', hint: null, max: 10 })).toBe('Our own question');
  });
});
