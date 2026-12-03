import { fireEvent, waitFor } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { setWpConfig } from '../src/config-wp';
import { PID, T1, board, detail, fakeFetch, project, refuse, summary, useConfig } from './wp-fixtures';

// The real screens, wired to the WordPress data layer the same way vite.config.ts does for the
// plugin build (api, auth, config and supabase swapped), in the plugin's Shadow DOM.
vi.mock('../src/api', async () => await import('../src/api-wp'));
vi.mock('../src/auth', async () => await import('../src/auth-wp'));
vi.mock('../src/supabase', async () => await import('../src/supabase-wp'));
vi.mock('../src/config', async () => await import('../src/config-wp'));
vi.mock('../src/edition', async (orig) => ({ ...(await orig<typeof import('../src/edition')>()), isWp: true }));

import { mountDashboard } from '../src/mount-wp';

const people = [
  { user_id: '7', display_name: 'Pat', role: 'member', email: null },
  { user_id: '9', display_name: 'Casey Client', role: 'client', email: null },
];

function routes(role: 'member' | 'client', extra: Record<string, unknown> = {}) {
  return {
    'GET project': { project, role, me: { id: '7', name: 'Pat' } },
    'GET board': board,
    'GET people': people,
    [`GET tickets/${T1}`]: detail,
    [`GET tickets/${T1}/comments`]: [],
    [`GET tickets/${T1}/activity`]: [],
    ...extra,
  };
}

let host: HTMLElement;
let root: ReturnType<typeof mountDashboard> | null = null;

function show(): ShadowRoot {
  return host.shadowRoot as ShadowRoot;
}

function mount() {
  root = mountDashboard(host);
}

beforeEach(() => {
  useConfig();
  window.location.hash = '';
  document.body.replaceChildren();
  host = document.createElement('div');
  host.id = 'eh-feedback-root';
  document.body.appendChild(host);
});

afterEach(() => {
  root?.unmount();
  root = null;
  vi.unstubAllGlobals();
  setWpConfig(null);
  window.location.hash = '';
});

describe('the board inside WordPress', () => {
  it('draws inside a Shadow DOM with its own styles, so the theme cannot reach it', async () => {
    vi.stubGlobal('fetch', fakeFetch(routes('member')).fn);
    mount();
    await waitFor(() => expect(show().textContent).toContain('Button is broken'));
    expect(host.textContent).not.toContain('Button is broken'); // nothing leaks into the page itself
    const styled = show().adoptedStyleSheets?.length > 0 || show().querySelector('style') !== null;
    expect(styled).toBe(true);
  });

  it('a team member gets the board without the hosted-only parts', async () => {
    vi.stubGlobal('fetch', fakeFetch(routes('member')).fn);
    mount();
    await waitFor(() => expect(show().textContent).toContain('Test site'));
    const text = show().textContent ?? '';
    for (const gone of ['Add the feedback button to a website', 'All projects', 'Clients and settings']) {
      expect(text, gone).not.toContain(gone);
    }
    expect(show().querySelector('.column-add')).not.toBeNull(); // "Add a column" stays
    // The user's text is shown as text, never as HTML.
    expect(show().querySelector('.board b')).toBeNull();
  });

  it('search and groups are there, the bell is hidden for now; clients cannot add groups', async () => {
    vi.stubGlobal('fetch', fakeFetch(routes('member')).fn);
    mount();
    await waitFor(() => expect(show().textContent).toContain('Test site'));
    expect(show().textContent).toContain('Add column or group');
    expect(show().querySelector('input[type="search"]')).not.toBeNull();
    expect(show().querySelector('.bell')).toBeNull();
    root?.unmount();
    root = null;
    document.body.replaceChildren();
    host = document.createElement('div');
    host.id = 'eh-feedback-root';
    document.body.appendChild(host);
    vi.stubGlobal('fetch', fakeFetch(routes('client')).fn);
    mount();
    await waitFor(() => expect(show().textContent).toContain('Button is broken'));
    expect(show().textContent).not.toContain('Add column or group');
    expect(show().querySelector('input[type="search"]')).not.toBeNull();
  });

  it('a client sees the board but none of the team controls', async () => {
    vi.stubGlobal('fetch', fakeFetch(routes('client')).fn);
    mount();
    await waitFor(() => expect(show().textContent).toContain('Button is broken'));
    expect(show().textContent).toContain('You can see the feedback you sent.');
    expect(show().querySelector('.column-add')).toBeNull();
  });

  it('opens a ticket from the address (#/p/<project>/t/<ticket>), with the picture from the protected route', async () => {
    window.location.hash = `#/p/${PID}/t/${T1}`;
    vi.stubGlobal('fetch', fakeFetch(routes('member')).fn);
    mount();
    await waitFor(() => expect(show().querySelector('[aria-label="Ticket details"]')).not.toBeNull());
    await waitFor(() => expect(show().querySelector('img')).not.toBeNull());
    const src = show().querySelector('img')?.getAttribute('src') ?? '';
    expect(src).toContain(`/tickets/${T1}/screenshot`);
    expect(src).toContain('_wpnonce=nonce123');
    expect(src.startsWith(window.location.origin)).toBe(true);
    // Guest contact is shown to the team (the server only sends it to them).
    expect(show().textContent).toContain('Gina Guest');
  });

  it('a guest’s ticket says it came from the guest, not from "a signed-in user" (0.13.8)', async () => {
    window.location.hash = `#/p/${PID}/t/${T1}`;
    vi.stubGlobal('fetch', fakeFetch(routes('member', { [`GET tickets/${T1}`]: { ...detail, reporter_id: null } })).fn);
    mount();
    await waitFor(() => expect(show().textContent).toContain('Reported byGina Guest (guest)'));
    expect(show().textContent).not.toContain('signed-in user');
  });

  it('"Copy link" copies the site’s own short link', async () => {
    window.location.hash = `#/p/${PID}/t/${T1}`;
    const writeText = vi.fn().mockResolvedValue(undefined);
    vi.stubGlobal('navigator', { ...navigator, clipboard: { writeText } });
    vi.stubGlobal('fetch', fakeFetch(routes('member')).fn);
    mount();
    const button = await waitFor(() => {
      const b = show().querySelector('button[aria-label="Copy link"]') ?? undefined;
      expect(b).toBeDefined();
      return b as HTMLButtonElement;
    });
    button.click();
    await waitFor(() => expect(writeText).toHaveBeenCalledWith('https://example.com/?eh=1'));
    expect(show().textContent).toContain('#1');
    expect(show().textContent).not.toContain('EH-1');
  });

  it('#/t/<number> opens that ticket, and opening a card puts its number in the address', async () => {
    window.location.hash = '#/t/1';
    const { fn, calls } = fakeFetch(routes('member', { 'GET tickets/number/1': { id: T1, project_id: PID } }));
    vi.stubGlobal('fetch', fn);
    mount();
    await waitFor(() => expect(show().querySelector('[aria-label="Ticket details"]')).not.toBeNull());
    expect(calls.some((c) => c.path === 'tickets/number/1')).toBe(true);
    // Close it, then open the card again: the address is the number, not the long ID.
    window.location.hash = '#/';
    window.dispatchEvent(new HashChangeEvent('hashchange'));
    const card = await waitFor(() => {
      const c = show().querySelector<HTMLElement>(`[data-ticket-open="${T1}"]`);
      expect(c).not.toBeNull();
      return c as HTMLElement;
    });
    card.click();
    await waitFor(() => expect(window.location.hash).toBe('#/t/1'));
  });

  it('#/t/<number> that does not exist or is not yours says "not found"', async () => {
    window.location.hash = '#/t/99';
    vi.stubGlobal('fetch', fakeFetch(routes('client', { 'GET tickets/number/99': refuse(404, 'not_found') })).fn);
    mount();
    await waitFor(() => expect(show().textContent).toContain('Ticket #99 not found'));
  });

  it('"Copy link" still works on a plain http:// site (no navigator.clipboard there)', async () => {
    window.location.hash = `#/p/${PID}/t/${T1}`;
    vi.stubGlobal('navigator', { ...navigator, clipboard: undefined });
    const copied: string[] = [];
    const execCommand = vi.fn(() => {
      copied.push((document.querySelector('textarea[readonly]') as HTMLTextAreaElement).value);
      return true;
    });
    Object.defineProperty(document, 'execCommand', { value: execCommand, configurable: true });
    vi.stubGlobal('fetch', fakeFetch(routes('member')).fn);
    mount();
    const button = await waitFor(() => {
      const b = show().querySelector('button[aria-label="Copy link"]');
      expect(b).not.toBeNull();
      return b as HTMLButtonElement;
    });
    button.click();
    await waitFor(() => expect(copied).toEqual(['https://example.com/?eh=1']));
    await waitFor(() => expect(show().querySelector('button[aria-label="Link copied"]')).not.toBeNull());
    delete (document as { execCommand?: unknown }).execCommand;
  });

  it('a ticket in a "No action needed" column (e.g. Resources) shows no Next step', async () => {
    window.location.hash = `#/p/${PID}/t/${T1}`;
    const resources = { ...board, columns: board.columns.map((c, i) => (i === 0 ? { ...c, name: 'Resources', no_action: true } : c)) };
    vi.stubGlobal('fetch', fakeFetch(routes('member', { 'GET board': resources })).fn);
    mount();
    await waitFor(() => expect(show().querySelector('[aria-label="Ticket details"]')).not.toBeNull());
    await waitFor(() => expect(show().textContent).toContain('PriorityLowNormal'));
    expect(show().querySelector('[aria-label="Next step"]')).toBeNull();
    expect(show().textContent).toContain('no action'); // the column says so on the board
  });

  it('draws "No action needed" columns in their own Notes frame after Done (0.15.1)', async () => {
    const staged = {
      ...board,
      columns: [
        { ...board.columns[0]!, stage: 'new' },
        { ...board.columns[1]!, stage: 'done' },
        { id: 'c0lres00-0000-4000-8000-000000000000', project_id: PID, group_id: null, name: 'Resources', position: 2, is_done: false, no_action: true, stage: 'notes' },
      ],
    };
    vi.stubGlobal('fetch', fakeFetch(routes('member', { 'GET board': staged })).fn);
    mount();
    await waitFor(() => expect(show().querySelector('[aria-label="Notes"]')).not.toBeNull());
    const frame = show().querySelector('[aria-label="Notes"]')!;
    expect(frame.textContent).toContain('Resources');
    expect(frame.querySelector('section[aria-label^="Done"]')).toBeNull();
    expect(frame.querySelector('section[aria-label^="Resources"]')).not.toBeNull();
    // It is the last part of the board, after Done.
    const parts = Array.from(show().querySelectorAll('.board > section')).map((el) => el.getAttribute('aria-label') ?? '');
    expect(parts.indexOf('Notes')).toBeGreaterThan(parts.findIndex((l) => l.startsWith('Done')));

    // Its ⋯ menu says where it goes, has no "Mark as Done" (the board has its Done stage), and closes on a click outside.
    const menu = frame.querySelector('details.menu') as HTMLDetailsElement;
    menu.open = true;
    const labels = Array.from(menu.querySelectorAll('button')).map((b) => b.textContent);
    expect(labels).toContain('Move to In progress');
    expect(labels.some((l) => /Done column/.test(l ?? ''))).toBe(false);
    fireEvent.pointerDown(show().querySelector('.board')!);
    expect(menu.open).toBe(false);
    menu.open = true;
    fireEvent.pointerDown(menu.querySelector('summary')!);
    expect(menu.open).toBe(true); // a click inside keeps it open
    fireEvent.keyDown(menu, { key: 'Escape' });
    expect(menu.open).toBe(false);
  });

  it('a client does not get contact details or team settings on a ticket', async () => {
    window.location.hash = `#/p/${PID}/t/${T1}`;
    vi.stubGlobal('fetch', fakeFetch(routes('client', { [`GET tickets/${T1}`]: { ...detail, contact: null } })).fn);
    mount();
    await waitFor(() => expect(show().querySelector('[aria-label="Ticket details"]')).not.toBeNull());
    await waitFor(() => expect(show().textContent).toContain('PriorityNormal'));
    expect(show().textContent).not.toContain('Gina Guest');
    expect(show().querySelector('.tk-meta select, .tk-meta input')).toBeNull(); // the pills are plain text for clients
    expect(show().querySelector('button[aria-label="Delete ticket"]')).toBeNull();
    expect(show().querySelector('[aria-label="Next step"] select')).toBeNull();
  });

  it('offers Edit only where the server allows it, and saves the text as rich text', async () => {
    window.location.hash = `#/p/${PID}/t/${T1}`;
    const comment = (id: string, body: string, can_edit: boolean) => ({ id, ticket_id: T1, author_id: '9', body, body_format: 'text', visibility: 'client', edited_at: null, can_edit, created_at: '2026-11-30T10:00:00Z' });
    const { fn, calls } = fakeFetch(
      routes('client', {
        [`GET tickets/${T1}`]: { ...detail, contact: null, can_edit_text: true },
        [`GET tickets/${T1}/comments`]: [comment('c1', 'Mine <img src=x onerror=alert(1)>', true), comment('c2', 'Not mine', false)],
        [`POST tickets/${T1}/text`]: { ...detail, contact: null, can_edit_text: true, body: 'New **text**', body_format: 'md', edited_at: '2026-12-01T09:00:00Z' },
      }),
    );
    vi.stubGlobal('fetch', fn);
    mount();
    const edit = await waitFor(() => {
      const b = show().querySelector('button[aria-label="Edit the request"]');
      expect(b).not.toBeNull();
      return b as HTMLButtonElement;
    });
    await waitFor(() => expect(show().textContent).toContain('Not mine'));
    // One "Edit" on the comments: only on the person's own comment. Stored text is shown as text.
    expect(show().querySelectorAll('.comment button.btn-link[aria-label^="Edit"]')).toHaveLength(1);
    expect(show().querySelector('.comments img')).toBeNull();
    expect(show().textContent).toContain('Mine <img src=x onerror=alert(1)>');

    edit.click();
    const box = await waitFor(() => {
      const b = show().querySelector('#edit-ticket-text');
      expect(b).not.toBeNull();
      return b as HTMLElement;
    });
    expect(box.getAttribute('contenteditable')).toBe('true');
    expect(box.textContent).toContain('It <b>does not</b> work'); // the old text, as words
    expect(box.querySelector('b')).toBeNull();
    // What a browser makes when someone types and presses Bold.
    box.replaceChildren(document.createTextNode('New '), Object.assign(document.createElement('b'), { textContent: 'text' }));
    fireEvent.input(box);
    [...show().querySelectorAll('button')].find((b) => b.textContent === 'Save')!.click();
    await waitFor(() => expect(calls.some((c) => c.method === 'POST' && c.path === `tickets/${T1}/text`)).toBe(true));
    expect(calls.find((c) => c.path === `tickets/${T1}/text`)?.body).toEqual({ body: 'New **text**', format: 'md' });
    await waitFor(() => expect(show().querySelector('.tk-request strong')?.textContent).toBe('text'));
    expect(show().textContent).toContain('Edited');
  });

  it('no Edit on the text when the server says no', async () => {
    window.location.hash = `#/p/${PID}/t/${T1}`;
    vi.stubGlobal('fetch', fakeFetch(routes('client', { [`GET tickets/${T1}`]: { ...detail, contact: null, can_edit_text: false } })).fn);
    mount();
    await waitFor(() => expect(show().textContent).toContain('Request'));
    expect(show().querySelector('button[aria-label="Edit the request"]')).toBeNull();
  });

  it('a client whose review it is says "Looks good": the step goes to the server', async () => {
    window.location.hash = `#/p/${PID}/t/${T1}`;
    const waiting = { ...summary, assignee_id: 'me', next_action: 'review' };
    const { fn, calls } = fakeFetch(
      routes('client', {
        'GET board': { ...board, tickets: [waiting] },
        [`GET tickets/${T1}`]: { ...detail, ...waiting, contact: null, step_actions: ['done', 'changes'] },
        [`POST tickets/${T1}/review`]: { ...detail, ...waiting, assignee_id: null, contact: null, step_actions: [] },
      }),
    );
    vi.stubGlobal('fetch', fn);
    mount();
    const good = await waitFor(() => {
      const b = [...show().querySelectorAll('button')].find((x) => x.textContent === 'Looks good ✓');
      expect(b).toBeDefined();
      return b as HTMLButtonElement;
    });
    expect([...show().querySelectorAll('button')].some((x) => x.textContent === 'Approve')).toBe(false);
    good.click();
    await waitFor(() => expect(calls.some((c) => c.method === 'POST' && c.path === `tickets/${T1}/review`)).toBe(true));
    expect(calls.find((c) => c.path === `tickets/${T1}/review`)?.body).toEqual({ decision: 'done' });
  });

  it('the team changes the kind and the page on the ticket (0.13.3)', async () => {
    window.location.hash = `#/p/${PID}/t/${T1}`;
    const twoKinds = { ...board, types: [...board.types, { id: 'ty-bug', key: 'bug', name: 'Bug', icon: null, fields: [] }] };
    const { fn, calls } = fakeFetch(routes('member', { 'GET board': twoKinds, [`POST tickets/${T1}/update`]: { ok: true } }));
    vi.stubGlobal('fetch', fn);
    mount();
    const kind = await waitFor(() => {
      const el = show().querySelector('select[aria-label="Kind"]');
      expect(el).not.toBeNull();
      return el as HTMLSelectElement;
    });
    fireEvent.change(kind, { target: { value: 'bug' } });
    await waitFor(() => expect(calls.some((c) => c.method === 'POST' && c.path === `tickets/${T1}/update`)).toBe(true));
    expect(calls.find((c) => c.path === `tickets/${T1}/update`)?.body).toEqual({ type: 'bug' });

    const change = [...show().querySelectorAll('button')].find((x) => x.textContent === 'Change page' || x.textContent === 'Add page') as HTMLButtonElement;
    change.click();
    const input = await waitFor(() => {
      const el = show().querySelector('input[aria-label="Page address"]');
      expect(el).not.toBeNull();
      return el as HTMLInputElement;
    });
    fireEvent.change(input, { target: { value: '/shop' } });
    fireEvent.submit(input.form as HTMLFormElement);
    await waitFor(() => expect(calls.filter((c) => c.path === `tickets/${T1}/update`)).toHaveLength(2));
    expect(calls.filter((c) => c.path === `tickets/${T1}/update`)[1]?.body).toEqual({ page_url: `${window.location.origin}/shop` });
  });

  it('shows a plain message and a login link when the login has expired', async () => {
    vi.stubGlobal('fetch', fakeFetch({ 'GET project': () => refuse(401, 'login_required') }).fn);
    mount();
    await waitFor(() => expect(show().textContent).toContain('Please log in again.'));
    expect(show().querySelector('a')?.getAttribute('href')).toBe(`${window.location.origin}/wp-login.php`);
  });

  it('says so when the board shows only the first tickets', async () => {
    vi.stubGlobal('fetch', fakeFetch(routes('member', { 'GET board': { ...board, total: 1500, truncated: true } })).fn);
    mount();
    await waitFor(() => expect(show().textContent).toContain('Showing 1 of 1500 tickets'));
  });

  it('says so when the page did not get its settings', async () => {
    setWpConfig(null);
    vi.stubGlobal('fetch', fakeFetch({}).fn);
    mount();
    await waitFor(() => expect(show().textContent).toContain('did not get its settings'));
  });
});
