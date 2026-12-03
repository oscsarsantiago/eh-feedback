import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import * as realApi from '../src/api';
import * as wpApi from '../src/api-wp';
import { setWpConfig } from '../src/config-wp';
import { COL_DONE, COL_NEW, PID, ROOT, T1, board, detail, fakeFetch, project, refuse, useConfig } from './wp-fixtures';

// Compile-time check: the WordPress data layer has every function of the hosted one with a
// compatible shape, so the build can swap one for the other without touching the screens.
export const sameShape: typeof realApi = wpApi;

beforeEach(() => useConfig());
afterEach(() => {
  vi.unstubAllGlobals();
  setWpConfig(null);
});

const db = null as never;

describe('api-wp has everything api has', () => {
  it('exports the same names', () => {
    const missing = Object.keys(realApi).filter((k) => !(k in wpApi));
    expect(missing).toEqual([]);
  });
});

describe('reading', () => {
  it('asks the plugin for the board with the nonce and the login cookie', async () => {
    const { fn, calls } = fakeFetch({ 'GET board': board });
    vi.stubGlobal('fetch', fn);
    const b = await wpApi.loadBoard(db, PID);
    expect(b.columns).toHaveLength(2);
    expect(b.tickets[0]?.id).toBe(T1);
    expect(b.tags).toEqual([]);
    expect(calls[0]).toMatchObject({ method: 'GET', path: 'board', headers: { 'X-WP-Nonce': 'nonce123' } });
    expect(fn.mock.calls[0]?.[1]).toMatchObject({ credentials: 'same-origin' });
    expect(String(fn.mock.calls[0]?.[0]).startsWith(ROOT)).toBe(true); // only this site
  });

  it('project, role and people', async () => {
    const people = [{ user_id: '7', display_name: 'Pat', role: 'member', email: null }];
    const { fn } = fakeFetch({ 'GET project': { project, role: 'member', me: { id: '7', name: 'Pat' } }, 'GET people': people });
    vi.stubGlobal('fetch', fn);
    const p = await wpApi.getProject(db, 'ignored');
    expect(p?.id).toBe(PID);
    expect(await wpApi.getMyRole(db, p!)).toBe('member');
    expect(await wpApi.listPeople(db, PID)).toEqual(people);
  });

  it('a missing or forbidden ticket is null (the same 404 for both)', async () => {
    vi.stubGlobal('fetch', fakeFetch({ [`GET tickets/${T1}`]: () => refuse(404, 'not_found') }).fn);
    expect(await wpApi.getTicket(db, T1)).toBeNull();
  });

  it('ticket, comments and history', async () => {
    const { fn, calls } = fakeFetch({
      [`GET tickets/${T1}`]: detail,
      [`GET tickets/${T1}/comments`]: [{ id: 'c1', ticket_id: T1, author_id: '7', body: 'hi', visibility: 'client', created_at: '2026-11-30T10:00:00Z' }],
      [`GET tickets/${T1}/activity`]: [],
    });
    vi.stubGlobal('fetch', fn);
    expect((await wpApi.getTicket(db, T1))?.link).toBe('https://example.com/?eh=1');
    expect(await wpApi.listComments(db, T1)).toHaveLength(1);
    expect(await wpApi.listActivity(db, T1)).toEqual([]);
    expect(calls.map((c) => c.path)).toEqual([`tickets/${T1}`, `tickets/${T1}/comments`, `tickets/${T1}/activity`]);
  });
});

describe('changing', () => {
  it('sends moves, column changes and sign-off as the plugin expects', async () => {
    const ok = { ok: true };
    const { fn, calls } = fakeFetch({
      'POST ticket-moves': ok,
      'POST column-moves': ok,
      'POST columns/create': { id: COL_NEW, project_id: PID, group_id: null, name: 'Blocked', position: 5, is_done: false },
      [`POST columns/${COL_NEW}/update`]: ok,
      [`POST columns/${COL_NEW}/delete`]: ok,
      [`POST tickets/${T1}/signoff`]: ok,
      [`POST tickets/${T1}/update`]: ok,
      [`POST tickets/${T1}/comments/add`]: { id: 'c2' },
    });
    vi.stubGlobal('fetch', fn);
    await wpApi.saveTicketMoves(db, [{ id: T1, column_id: COL_DONE, position: 1000, extra: 'x' } as never]);
    await wpApi.saveColumnMoves(db, [{ id: COL_NEW, position: 2 }]);
    const col = await wpApi.createColumn(db, PID, 'Blocked', 5);
    await wpApi.renameColumn(db, COL_NEW, 'Waiting');
    await wpApi.setColumnDone(db, COL_NEW, true);
    await wpApi.deleteColumn(db, COL_NEW);
    await wpApi.signOff(db, T1, 'approved');
    await wpApi.postComment(db, T1, 'Hello', 'members', ['5']);
    expect(col.name).toBe('Blocked');
    const sent = Object.fromEntries(calls.map((c) => [`${c.method} ${c.path}`, c]));
    expect(sent['POST ticket-moves']?.body).toEqual({ moves: [{ id: T1, column_id: COL_DONE, position: 1000 }] }); // nothing extra leaves
    expect(sent['POST column-moves']?.body).toEqual({ moves: [{ id: COL_NEW, position: 2 }] });
    expect(sent['POST columns/create']?.body).toEqual({ name: 'Blocked', position: 5 });
    expect(sent[`POST columns/${COL_NEW}/update`]).toBeDefined();
    expect(sent[`POST tickets/${T1}/signoff`]?.body).toEqual({ decision: 'approved' });
    expect(sent[`POST tickets/${T1}/comments/add`]?.body).toEqual({ body: 'Hello', visibility: 'members', mentions: ['5'], format: 'text' });
    expect(calls.every((c) => c.headers['X-WP-Nonce'] === 'nonce123' && c.headers['Content-Type'] === 'application/json')).toBe(true);
  });

  it('updateTicket sends only the five editable fields', async () => {
    const { fn, calls } = fakeFetch({ [`POST tickets/${T1}/update`]: { ok: true } });
    vi.stubGlobal('fetch', fn);
    await wpApi.updateTicket(db, T1, { priority: 'high', assignee_id: null, title: 'x' } as never);
    expect(calls).toHaveLength(1);
    expect(calls[0]?.body).toEqual({ priority: 'high', assignee_id: null });
  });

  it('archiving and bringing back use their own route, and send nothing else', async () => {
    const ok = { ok: true };
    const { fn, calls } = fakeFetch({ [`POST tickets/${T1}/archive`]: ok, [`POST tickets/${T1}/update`]: ok });
    vi.stubGlobal('fetch', fn);
    await wpApi.updateTicket(db, T1, { archived_at: '2026-11-30T10:00:00Z' });
    await wpApi.updateTicket(db, T1, { archived_at: null });
    expect(calls.map((c) => `${c.method} ${c.path}`)).toEqual([`POST tickets/${T1}/archive`, `POST tickets/${T1}/archive`]);
    expect(calls.map((c) => c.body)).toEqual([{ archived: true }, { archived: false }]);
  });
});

describe('errors are plain sentences from our own list', () => {
  it('never shows the server wording', async () => {
    vi.stubGlobal('fetch', fakeFetch({ 'POST ticket-moves': () => refuse(403, 'no_permission', '<script>alert(1)</script>') }).fn);
    const err = await wpApi.saveTicketMoves(db, [{ id: T1, column_id: COL_NEW, position: 1 }]).catch((e: unknown) => e);
    expect(err).toBeInstanceOf(wpApi.ApiError);
    expect((err as Error).message).toBe('You are not allowed to do that.');
  });

  it('unknown codes get the call’s own fallback', async () => {
    vi.stubGlobal('fetch', fakeFetch({ 'GET board': () => refuse(500, 'database_error', 'SQL syntax near ...') }).fn);
    await expect(wpApi.loadBoard(db, PID)).rejects.toThrow('Could not load the board.');
  });

  it('a network failure says so', async () => {
    vi.stubGlobal('fetch', vi.fn().mockRejectedValue(new TypeError('offline')));
    await expect(wpApi.loadBoard(db, PID)).rejects.toThrow(/Could not reach the site/);
  });

  it('the Done-column and last-column rules have their own sentences', async () => {
    vi.stubGlobal(
      'fetch',
      fakeFetch({
        [`POST columns/${COL_NEW}/delete`]: () => refuse(409, 'column_not_empty'),
        [`POST tickets/${T1}/signoff`]: () => refuse(409, 'not_in_done_column'),
      }).fn,
    );
    await expect(wpApi.deleteColumn(db, COL_NEW)).rejects.toThrow('Move the tickets out of this column first.');
    await expect(wpApi.signOff(db, T1, 'reopened')).rejects.toThrow('Only tickets in a Done column');
  });
});

describe('an old page renews its nonce once', () => {
  it('gets a new one from admin-ajax and retries', async () => {
    let first = true;
    const { fn, calls } = fakeFetch({
      'GET board': () => {
        if (first) {
          first = false;
          return refuse(403, 'rest_cookie_invalid_nonce');
        }
        return board;
      },
      '/wp-admin/admin-ajax.php?action=rest-nonce': () => new Response('freshNonce99'),
    });
    vi.stubGlobal('fetch', fn);
    const b = await wpApi.loadBoard(db, PID);
    expect(b.tickets).toHaveLength(1);
    expect(calls.map((c) => c.path)).toEqual(['board', '/wp-admin/admin-ajax.php?action=rest-nonce', 'board']);
    expect(calls[2]?.headers['X-WP-Nonce']).toBe('freshNonce99');
  });

  it('gives up (and says the login expired) when no new nonce comes', async () => {
    const { fn } = fakeFetch({
      'GET board': () => refuse(403, 'rest_cookie_invalid_nonce'),
      '/wp-admin/admin-ajax.php?action=rest-nonce': () => new Response('0', { status: 400 }),
    });
    vi.stubGlobal('fetch', fn);
    await expect(wpApi.loadBoard(db, PID)).rejects.toThrow(/login has expired/);
  });
});

describe('the screenshot picture', () => {
  it('comes from the protected route, with the CURRENT nonce in the address', async () => {
    const url = await wpApi.fetchScreenshotUrl(ROOT.replace(/\/$/, ''), 'stale-nonce', 'aaaaaaaa-0000-4000-8000-000000000001');
    const u = new URL(url ?? '');
    expect(u.origin).toBe(window.location.origin);
    expect(u.pathname.endsWith('/tickets/aaaaaaaa-0000-4000-8000-000000000001/screenshot')).toBe(true);
    expect(u.searchParams.get('_wpnonce')).toBe('nonce123'); // not the one the screen passed
  });

  it('asking again within a minute (the first address failed) fetches a fresh nonce first', async () => {
    const { fn, calls } = fakeFetch({ '/wp-admin/admin-ajax.php?action=rest-nonce': () => new Response('overnightFix1') });
    vi.stubGlobal('fetch', fn);
    const ticket = 'aaaaaaaa-0000-4000-8000-000000000002';
    const first = new URL((await wpApi.fetchScreenshotUrl(ROOT.replace(/\/$/, ''), 'x', ticket)) ?? '');
    expect(first.searchParams.get('_wpnonce')).toBe('nonce123');
    expect(calls).toHaveLength(0);
    const second = new URL((await wpApi.fetchScreenshotUrl(ROOT.replace(/\/$/, ''), 'x', ticket)) ?? '');
    expect(second.searchParams.get('_wpnonce')).toBe('overnightFix1');
    expect(calls).toHaveLength(1);
  });

  it('refuses another site', async () => {
    await expect(wpApi.fetchScreenshotUrl('https://evil.example/wp-json/eh-feedback/v1', 'n', T1)).rejects.toThrow('Unexpected screenshot address.');
  });
});

describe('not in this version', () => {
  it('invites say so and make no request', async () => {
    const { fn } = fakeFetch({});
    vi.stubGlobal('fetch', fn);
    await expect(wpApi.createInvite('a', 'b', { email: 'a@b.c', project_id: PID })).rejects.toBeInstanceOf(wpApi.ApiError);
    await expect(wpApi.revokeInvite(db, 'x')).rejects.toBeInstanceOf(wpApi.ApiError);
    expect(await wpApi.listInvites(db, PID)).toEqual([]);
    expect(fn).not.toHaveBeenCalled();
  });
});

describe('W4: what the board loads with', () => {
  it('maps folded groups, tags, tag links and unread dots', async () => {
    const extra = {
      ...board,
      prefs: [{ group_id: 'g1', collapsed: true, seen_at: '2026-11-30T10:00:00Z' }],
      tags: [{ id: 't1', project_id: PID, name: 'Bug' }],
      ticket_tags: [{ ticket_id: T1, tag_id: 't1' }],
      unread: [T1],
    };
    vi.stubGlobal('fetch', fakeFetch({ 'GET board': extra }).fn);
    const b = await wpApi.loadBoard(db, PID);
    expect(b.prefs).toHaveLength(1);
    expect(b.tags.map((t) => t.name)).toEqual(['Bug']);
    expect(b.ticketTags).toEqual([{ ticket_id: T1, tag_id: 't1' }]);
    expect(b.unread).toEqual([T1]);
  });
});

describe('W4: groups, tags, search', () => {
  it('groups: create, rename, reorder, delete, put a column in one, fold', async () => {
    const ok = { ok: true };
    const G = '55555555-5555-4555-8555-555555555551';
    const { fn, calls } = fakeFetch({
      'POST groups/create': { id: G, project_id: PID, name: 'Review', position: 3, collapsed_default: false },
      [`POST groups/${G}/update`]: ok,
      [`POST groups/${G}/delete`]: ok,
      [`POST groups/${G}/pref`]: ok,
      'POST group-moves': ok,
      [`POST columns/${COL_NEW}/group`]: ok,
    });
    vi.stubGlobal('fetch', fn);
    const g = await wpApi.createGroup(db, PID, 'Review', 3);
    await wpApi.renameGroup(db, G, 'Checking');
    await wpApi.saveGroupMoves(db, [{ id: G, position: 1, extra: 'x' } as never]);
    await wpApi.setColumnGroup(db, COL_NEW, G);
    await wpApi.setColumnGroup(db, COL_NEW, null);
    await wpApi.saveGroupPref(db, '7', g, { group_id: G, collapsed: true, seen_at: '2026-11-30T10:00:00Z' });
    await wpApi.deleteGroup(db, G);
    expect(calls.map((c) => [`${c.method} ${c.path}`, c.body])).toEqual([
      ['POST groups/create', { name: 'Review', position: 3 }],
      [`POST groups/${G}/update`, { name: 'Checking' }],
      ['POST group-moves', { moves: [{ id: G, position: 1 }] }],
      [`POST columns/${COL_NEW}/group`, { group_id: G }],
      [`POST columns/${COL_NEW}/group`, { group_id: null }],
      [`POST groups/${G}/pref`, { collapsed: true }],
      [`POST groups/${G}/delete`, {}],
    ]);
  });

  it('tags: create, rename, delete, attach, detach', async () => {
    const ok = { ok: true };
    const { fn, calls } = fakeFetch({
      'POST tags/create': { id: 't1', project_id: PID, name: 'Bug' },
      'POST tags/t1/update': ok,
      'POST tags/t1/delete': ok,
      [`POST tickets/${T1}/tags/add`]: ok,
      [`POST tickets/${T1}/tags/remove`]: ok,
    });
    vi.stubGlobal('fetch', fn);
    expect((await wpApi.createTag(db, PID, 'Bug')).name).toBe('Bug');
    await wpApi.renameTag(db, 't1', 'Defect');
    await wpApi.addTicketTag(db, PID, T1, 't1');
    await wpApi.removeTicketTag(db, T1, 't1');
    await wpApi.deleteTag(db, 't1');
    expect(calls.map((c) => c.body)).toEqual([{ name: 'Bug' }, { name: 'Defect' }, { tag_id: 't1' }, { tag_id: 't1' }, {}]);
  });

  it('a duplicate tag name and a refused mention get their own sentences', async () => {
    vi.stubGlobal('fetch', fakeFetch({ 'POST tags/create': () => refuse(409, 'tag_exists'), [`POST tickets/${T1}/comments/add`]: () => refuse(400, 'invalid_mention') }).fn);
    await expect(wpApi.createTag(db, PID, 'Bug')).rejects.toThrow('already a tag');
    await expect(wpApi.postComment(db, T1, 'hi', 'members', ['9'])).rejects.toThrow('cannot read this comment');
  });

  it('search sends the words (encoded) and gives back the cards; blank asks nothing', async () => {
    const { fn, calls } = fakeFetch({ 'GET search': [{ id: T1 }], 'GET archived': [{ id: T1 }] });
    vi.stubGlobal('fetch', fn);
    expect(await wpApi.searchTickets(db, PID, '   ')).toEqual([]);
    expect(calls).toHaveLength(0);
    expect(await wpApi.searchTickets(db, PID, ' logo & 100% ')).toHaveLength(1);
    expect(String(fn.mock.calls[0]?.[0])).toContain('search?q=logo%20%26%20100%25');
    expect(await wpApi.listArchivedTickets(db, PID)).toHaveLength(1);
  });

  it('opening a ticket marks it seen, and a failure never matters', async () => {
    vi.stubGlobal('fetch', fakeFetch({}).fn);
    await expect(wpApi.markTicketSeen(db, '7', T1)).resolves.toBeUndefined();
    const { fn, calls } = fakeFetch({ [`POST tickets/${T1}/seen`]: { ok: true } });
    vi.stubGlobal('fetch', fn);
    await wpApi.markTicketSeen(db, '7', T1);
    expect(calls[0]?.path).toBe(`tickets/${T1}/seen`);
  });

  it('auto-archive reports the count and ignores a refusal', async () => {
    vi.stubGlobal('fetch', fakeFetch({ 'POST archive-done': { archived: 3 } }).fn);
    expect(await wpApi.archiveDoneTickets(db, PID)).toBe(3);
    vi.stubGlobal('fetch', fakeFetch({ 'POST archive-done': () => refuse(403, 'no_permission') }).fn);
    expect(await wpApi.archiveDoneTickets(db, PID)).toBe(0);
  });

  it('deleting a ticket asks the server to (screenshot included)', async () => {
    const { fn, calls } = fakeFetch({ [`POST tickets/${T1}/delete`]: { ok: true } });
    vi.stubGlobal('fetch', fn);
    await wpApi.deleteTicket(db, T1);
    expect(calls[0]).toMatchObject({ method: 'POST', path: `tickets/${T1}/delete` });
    vi.stubGlobal('fetch', fakeFetch({ [`POST tickets/${T1}/delete`]: () => refuse(403, 'no_permission') }).fn);
    await expect(wpApi.deleteTicket(db, T1)).rejects.toThrow('not allowed');
  });
});

describe('W4: mentions and notifications', () => {
  it('mentionable people and mentions: lists, or nothing when the call fails', async () => {
    const { fn, calls } = fakeFetch({
      [`GET tickets/${T1}/mentionable`]: [{ user_id: '8', display_name: 'Sam', role: 'member' }],
      'GET mentions': [{ comment_id: 'c1', user_id: '8' }],
    });
    vi.stubGlobal('fetch', fn);
    expect(await wpApi.listMentionable(db, T1, 'members')).toHaveLength(1);
    expect(String(fn.mock.calls[0]?.[0])).toContain('mentionable?visibility=members');
    expect(await wpApi.listMentions(db, ['c1', 'c2'])).toHaveLength(1);
    expect(String(fn.mock.calls[1]?.[0])).toContain('mentions?ids=c1,c2');
    expect(await wpApi.listMentions(db, [])).toEqual([]);
    expect(calls).toHaveLength(2);
    vi.stubGlobal('fetch', fakeFetch({}).fn);
    expect(await wpApi.listMentionable(db, T1, 'client')).toEqual([]);
    expect(await wpApi.listMentions(db, ['c1'])).toEqual([]);
  });

  it('the bell: list, count, mark one or all read', async () => {
    const ok = { ok: true };
    const { fn, calls } = fakeFetch({ 'GET notifications': [{ id: 'n1', kind: 'assigned' }], 'GET notifications/count': { count: 4 }, 'POST notifications/read': ok });
    vi.stubGlobal('fetch', fn);
    expect(await wpApi.listNotifications(db)).toHaveLength(1);
    expect(await wpApi.countUnreadNotifications(db)).toBe(4);
    await wpApi.markNotificationsRead(db, 'n1');
    await wpApi.markNotificationsRead(db);
    expect(calls.slice(2).map((c) => c.body)).toEqual([{ id: 'n1' }, {}]);
  });
});

// Sites without pretty permalinks: the REST root is `/index.php?rest_route=/eh-feedback/v1/`,
// so a path's own query must join with "&" (two "?" made WordPress answer 404; found by wp-e2e).
describe('plain-permalink sites', () => {
  it('joins the query with & when the root already has one', async () => {
    const root = `${window.location.origin}/index.php?rest_route=/eh-feedback/v1/`;
    setWpConfig({ root, nonce: 'nonce123', user: { id: '7', name: 'Pat' }, login: '', ajax: '' });
    const seen: string[] = [];
    vi.stubGlobal('fetch', vi.fn(async (input: RequestInfo | URL) => {
      seen.push(String(input));
      return new Response('[]', { status: 200, headers: { 'Content-Type': 'application/json' } });
    }));
    await wpApi.listMentionable(db, T1, 'members');
    expect(seen[0]).toBe(`${root}tickets/${T1}/mentionable&visibility=members`);
    const url = new URL(seen[0] ?? '');
    expect(url.searchParams.get('rest_route')).toBe(`/eh-feedback/v1/tickets/${T1}/mentionable`);
    expect(url.searchParams.get('visibility')).toBe('members');
  });
  it('keeps "?" on pretty-permalink sites', async () => {
    const seen: string[] = [];
    vi.stubGlobal('fetch', vi.fn(async (input: RequestInfo | URL) => {
      seen.push(String(input));
      return new Response('[]', { status: 200, headers: { 'Content-Type': 'application/json' } });
    }));
    await wpApi.listMentionable(db, T1, 'client');
    expect(seen[0]).toBe(`${ROOT}tickets/${T1}/mentionable?visibility=client`);
  });
});
