// Step 9, the pure parts: filters (and what goes in the address bar), sorting, history wording,
// notification wording and @mention text handling. Hostile text is used on purpose: it must come
// out as text.
import { describe, expect, it } from 'vitest';
import { describeActivity, describeNotification } from '../src/activity';
import {
  activeFilterCount,
  dueState,
  filterTickets,
  filtersToSearch,
  NO_FILTERS,
  pageOptions,
  parseFilters,
  sortTickets,
  type FilterContext,
} from '../src/filters';
import { filterSuggestions, insertMention, mentionQuery, splitMentions, stillMentioned } from '../src/mentions';
import type { Activity, Column, Notification, TicketType } from '../src/types';
import { col, tix } from './fixtures';

const U1 = '11111111-1111-1111-1111-111111111111';
const U2 = '22222222-2222-2222-2222-222222222222';
const TAG = '33333333-3333-3333-3333-333333333333';

describe('filters in the address bar', () => {
  it('round-trips every filter', () => {
    const f = { ...NO_FILTERS, view: 'list' as const, mine: true, assignee: U1, reviewer: 'none', tag: TAG, priority: 'high' as const, type: 'bug', due: 'overdue' as const, page: '/pricing', archived: true };
    expect(parseFilters(filtersToSearch(f))).toEqual(f);
  });

  it('writes nothing when no filter is set', () => {
    expect(filtersToSearch(NO_FILTERS)).toBe('');
    expect(parseFilters('')).toEqual(NO_FILTERS);
  });

  it('never puts the search words or an email in the address', () => {
    const search = filtersToSearch({ ...NO_FILTERS, assignee: 'me' });
    expect(search).toBe('?assignee=me');
    // there is no field for free text at all
    expect(Object.keys(NO_FILTERS)).not.toContain('q');
    expect(Object.keys(NO_FILTERS)).not.toContain('search');
  });

  it('ignores malformed or hostile values', () => {
    const f = parseFilters(`?assignee=bob@example.com&reviewer=${encodeURIComponent('<script>')}&tag=not-an-id&priority=extreme&type=${encodeURIComponent('Bug; drop')}&due=tomorrow&page=http://evil.test&view=grid&mine=yes`);
    expect(f).toEqual(NO_FILTERS);
  });

  it('counts only the filters that narrow the tickets', () => {
    expect(activeFilterCount({ ...NO_FILTERS, view: 'list', archived: true })).toBe(0);
    expect(activeFilterCount({ ...NO_FILTERS, priority: 'high', tag: TAG })).toBe(2);
  });
});

describe('filtering tickets', () => {
  const columns: Column[] = [col('open', 0, 'New'), { ...col('done', 1, 'Done'), is_done: true }];
  const types: TicketType[] = [
    { id: 'ty-general', key: 'general', name: 'General', icon: null, fields: [] },
    { id: 'ty-bug', key: 'bug', name: 'Bug', icon: null, fields: [] },
  ];
  const ctx = (over: Partial<FilterContext> = {}): FilterContext => ({
    me: U1,
    today: '2026-11-29',
    columns,
    types,
    tagIds: new Map([['t2', new Set([TAG])]]),
    ...over,
  });
  const tickets = [
    { ...tix('t1', 'open', 1, 1), assignee_id: U1, priority: 'high' as const, due_date: '2026-11-01', page_url: 'https://acme.test/pricing?x=1' },
    { ...tix('t2', 'open', 2, 2), reviewer_id: U1, type_id: 'ty-bug', due_date: '2026-12-02', page_url: 'https://acme.test/about' },
    { ...tix('t3', 'done', 3, 3), assignee_id: U1, due_date: '2026-11-01' },
    { ...tix('t4', 'open', 4, 4), assignee_id: U2 },
  ];
  const ids = (f: Partial<typeof NO_FILTERS>, c = ctx()) => filterTickets(tickets, { ...NO_FILTERS, ...f }, c).map((t) => t.id);

  it('shows everything with no filters', () => expect(ids({})).toEqual(['t1', 't2', 't3', 't4']));
  it('assignee: a person, me, or nobody', () => {
    expect(ids({ assignee: U2 })).toEqual(['t4']);
    expect(ids({ assignee: 'me' })).toEqual(['t1', 't3']);
    expect(ids({ assignee: 'none' })).toEqual(['t2']);
  });
  it('"me" matches nothing when nobody is signed in', () => expect(ids({ assignee: 'me' }, ctx({ me: null }))).toEqual([]));
  it('reviewer', () => expect(ids({ reviewer: 'me' })).toEqual(['t2']));
  it('tag', () => expect(ids({ tag: TAG })).toEqual(['t2']));
  it('priority', () => expect(ids({ priority: 'high' })).toEqual(['t1']));
  it('type, by its key', () => expect(ids({ type: 'bug' })).toEqual(['t2']));
  it('page, by its path (the query string does not matter)', () => expect(ids({ page: '/pricing' })).toEqual(['t1']));
  it('deadline: overdue ignores finished tickets, soon means the next 7 days, none means no date', () => {
    expect(ids({ due: 'overdue' })).toEqual(['t1']);
    expect(ids({ due: 'soon' })).toEqual(['t2']);
    expect(ids({ due: 'none' })).toEqual(['t4']);
  });
  it('My work: assigned to me or waiting for my review, not in Done', () => expect(ids({ mine: true })).toEqual(['t1', 't2']));
  it('filters combine', () => expect(ids({ assignee: 'me', priority: 'high' })).toEqual(['t1']));

  it('due states', () => {
    expect(dueState('2026-11-28', '2026-11-29', false)).toBe('overdue');
    expect(dueState('2026-11-29', '2026-11-29', false)).toBe('soon');
    expect(dueState('2026-12-06', '2026-11-29', false)).toBe('soon');
    expect(dueState('2026-12-07', '2026-11-29', false)).toBeNull();
    expect(dueState('2026-11-01', '2026-11-29', true)).toBeNull();
    expect(dueState(null, '2026-11-29', false)).toBeNull();
  });

  it('lists the pages tickets came from, most used first, skipping bad addresses', () => {
    const rows = [{ page_url: 'https://a.test/x' }, { page_url: 'https://a.test/y' }, { page_url: 'https://b.test/x?q=1' }, { page_url: 'nonsense' }, { page_url: null }];
    expect(pageOptions(rows)).toEqual(['/x', '/y']);
  });
});

describe('sorting the list', () => {
  const a = { ...tix('a', 'c', 1, 1), title: 'banana', priority: 'low' as const, due_date: '2026-12-05', created_at: '2026-01-03T00:00:00Z' };
  const b = { ...tix('b', 'c', 2, 2), title: 'Apple', priority: 'urgent' as const, due_date: null, created_at: '2026-01-01T00:00:00Z' };
  const c = { ...tix('c', 'c', 3, 3), title: 'cherry', priority: 'high' as const, due_date: '2026-12-01', created_at: '2026-01-02T00:00:00Z' };
  const title = (t: { title: string | null }) => t.title ?? '';
  const order = (key: Parameters<typeof sortTickets>[1]['key'], dir: 'asc' | 'desc') => sortTickets([a, b, c], { key, dir }, title).map((t) => t.id);

  it('by number, title (ignoring capitals), priority and created', () => {
    expect(order('number', 'desc')).toEqual(['c', 'b', 'a']);
    expect(order('title', 'asc')).toEqual(['b', 'a', 'c']);
    expect(order('priority', 'desc')).toEqual(['b', 'c', 'a']);
    expect(order('created', 'asc')).toEqual(['b', 'c', 'a']);
  });
  it('by deadline, tickets without one always last', () => {
    expect(order('due', 'asc')).toEqual(['c', 'a', 'b']);
    expect(order('due', 'desc')).toEqual(['a', 'c', 'b']);
  });
  it('does not change the list it was given', () => {
    const list = [a, b, c];
    sortTickets(list, { key: 'title', dir: 'asc' }, title);
    expect(list.map((t) => t.id)).toEqual(['a', 'b', 'c']);
  });
});

describe('history in plain language', () => {
  const columns = [col('c1', 0, 'New'), col('c2', 1, 'Done')];
  const ctx = { columns, names: { [U1]: 'Sam', [U2]: '<img src=x onerror=alert(1)>' }, myId: null };
  const act = (over: Partial<Activity>): Activity => ({ id: 1, ticket_id: 't', actor_id: U1, action: 'column_id', from_value: null, to_value: null, at: '2026-11-29T10:00:00Z', ...over });

  it('says who did what', () => {
    expect(describeActivity(act({ to_value: 'c2' }), ctx)).toBe('Sam moved this to Done');
    expect(describeActivity(act({ action: 'priority', to_value: 'urgent' }), ctx)).toBe('Sam set the priority to Urgent');
    expect(describeActivity(act({ action: 'next_action', to_value: 'reply' }), ctx)).toBe('Sam set the next step to “Reply”');
    expect(describeActivity(act({ action: 'next_action', to_value: '' }), ctx)).toBe('Sam cleared the next step');
    expect(describeActivity(act({ action: 'assignee_id', to_value: U2 }), ctx)).toBe('Sam assigned this to <img src=x onerror=alert(1)>');
    expect(describeActivity(act({ action: 'assignee_id', to_value: null }), ctx)).toBe('Sam took the assignee off');
    expect(describeActivity(act({ action: 'due_date', to_value: '2026-12-01' }), ctx)).toBe('Sam set the deadline to 2026-12-01');
    expect(describeActivity(act({ action: 'visibility', to_value: 'members' }), ctx)).toBe('Sam set who can see it to “Internal”');
    expect(describeActivity(act({ action: 'signoff', to_value: 'approved' }), ctx)).toBe('Sam approved this');
    expect(describeActivity(act({ action: 'tag_added', to_value: 'Launch' }), ctx)).toBe('Sam added the tag “Launch”');
    expect(describeActivity(act({ action: 'tag_removed', from_value: 'Launch' }), ctx)).toBe('Sam removed the tag “Launch”');
    expect(describeActivity(act({ action: 'body' }), ctx)).toBe('Sam edited the text');
  });
  it('knows you, the system and the website', () => {
    expect(describeActivity(act({ to_value: 'c2' }), { ...ctx, myId: U1 })).toBe('You moved this to Done');
    expect(describeActivity(act({ actor_id: null, action: 'created' }), ctx)).toBe('Feedback came in from the website');
    expect(describeActivity(act({ actor_id: null, action: 'archived_at', to_value: '2026-11-29T00:00:00Z' }), ctx)).toBe('Archived automatically');
  });
  it('never fails on unknown people, columns or actions', () => {
    expect(describeActivity(act({ actor_id: 'ffffffff-ffff-ffff-ffff-ffffffffffff', to_value: 'gone' }), ctx)).toBe('Someone moved this to another column');
    expect(describeActivity(act({ action: 'weird_thing_id' }), ctx)).toBe('Sam changed weird thing');
  });
  it('shows hostile names as they are (text), not interpreted', () => {
    expect(describeActivity(act({ actor_id: U2, to_value: 'c1' }), ctx)).toBe('<img src=x onerror=alert(1)> moved this to New');
  });
});

describe('notification wording', () => {
  const n = (kind: string, over: Partial<Notification> = {}): Notification => ({
    id: 'n1',
    kind,
    created_at: '2026-11-29T10:00:00Z',
    read_at: null,
    actor_id: U1,
    ticket_id: 't1',
    ticket: { number: 142, title: 'x', body: '', project_id: 'p1', project: { ticket_prefix: 'ACME', name: 'Acme' } },
    ...over,
  });
  const names = { [U1]: 'Sam' };
  it('covers every kind', () => {
    expect(describeNotification(n('assigned'), names)).toBe('Sam assigned ACME-142 to you');
    expect(describeNotification(n('review_requested'), names)).toBe('Sam asked you to review ACME-142');
    expect(describeNotification(n('mentioned'), names)).toBe('Sam mentioned you on ACME-142');
    expect(describeNotification(n('approved'), names)).toBe('Sam approved ACME-142');
    expect(describeNotification(n('reopened'), names)).toBe('Sam reopened ACME-142');
    expect(describeNotification(n('new_client_ticket', { actor_id: null }), names)).toBe('New feedback: ACME-142');
  });
  it('copes with a ticket that cannot be read any more', () => {
    expect(describeNotification(n('assigned', { ticket: null }), names)).toBe('Sam assigned a ticket to you');
    expect(describeNotification(n('something_new'), names)).toBe('Update on ACME-142');
  });
});

describe('@mentions', () => {
  it('marks the names of people who were really mentioned, as plain pieces', () => {
    expect(splitMentions('hi @Mia Member and @Sam, ok?', ['Mia Member', 'Sam'])).toEqual([
      { text: 'hi ', mention: false },
      { text: '@Mia Member', mention: true },
      { text: ' and ', mention: false },
      { text: '@Sam', mention: true },
      { text: ', ok?', mention: false },
    ]);
  });
  it('leaves an @name nobody was mentioned by as ordinary text', () => {
    expect(splitMentions('hi @Sam', [])).toEqual([{ text: 'hi @Sam', mention: false }]);
  });
  it('prefers the longer name', () => {
    expect(splitMentions('@Ann Lee', ['Ann', 'Ann Lee'])).toEqual([{ text: '@Ann Lee', mention: true }]);
  });
  it('keeps hostile text as text and loses nothing', () => {
    const body = '<script>alert(1)</script> @<b>x</b> done';
    const pieces = splitMentions(body, ['<b>x</b>']);
    expect(pieces.map((p) => p.text).join('')).toBe(body);
    expect(pieces.some((p) => p.mention)).toBe(true);
  });
  it('notices someone typing a mention', () => {
    expect(mentionQuery('hello @Mi')).toEqual({ query: 'Mi', start: 6 });
    expect(mentionQuery('@')).toEqual({ query: '', start: 0 });
    expect(mentionQuery('mail me at a@b.com')).toBeNull(); // an email address is not a mention
    expect(mentionQuery('hello @Mia and')).toBeNull();
  });
  it('offers matching people and inserts the full name', () => {
    const people = [
      { user_id: U1, display_name: 'Mia Member' },
      { user_id: U2, display_name: 'Sam Smith' },
    ];
    expect(filterSuggestions(people, 'mi').map((p) => p.user_id)).toEqual([U1]);
    expect(filterSuggestions(people, '').length).toBe(2);
    expect(insertMention('hello @Mi', 9, 6, 'Mia Member')).toEqual({ text: 'hello @Mia Member ', cursor: 18 });
  });
  it('only mentions people whose @name is still in the text', () => {
    const picked = [
      { user_id: U1, display_name: 'Mia' },
      { user_id: U2, display_name: 'Sam' },
    ];
    expect(stillMentioned('thanks @Mia', picked)).toEqual([U1]);
  });
});
