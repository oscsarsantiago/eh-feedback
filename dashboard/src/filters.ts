// Filters and sorting for the board and the list. Pure functions: easy to test.
//
// The filters live in the address bar so a filtered view can be shared as a link. Only structural
// choices go there (an assignee's opaque id, a priority, a tag id ...). The free-text search is
// NOT in the address: people type names and emails into it, and addresses end up in browser
// history and server logs.
import type { Column, TicketSummary, TicketType } from './types';

export type Due = 'overdue' | 'soon' | 'none';
/** How tickets are stacked inside each board column. 'manual' = the order people dragged them into. */
export type BoardSort = 'manual' | 'priority' | 'due' | 'assignee' | 'newest' | 'oldest';
export const BOARD_SORTS: { value: BoardSort; label: string }[] = [
  { value: 'manual', label: 'My order' },
  { value: 'priority', label: 'Priority' },
  { value: 'due', label: 'Deadline' },
  { value: 'assignee', label: 'Who does it' },
  { value: 'newest', label: 'Newest first' },
  { value: 'oldest', label: 'Oldest first' },
];
export type Priority = TicketSummary['priority'];

export type Filters = {
  /** 'archive' (0.11.0): only the archived tickets, with Unarchive for the team. */
  view: 'board' | 'list' | 'archive';
  /** "My work": assigned to me or waiting for my review, in columns that are not Done. */
  mine: boolean;
  /** 'me', 'none' (nobody) or a person's id. */
  assignee: string | null;
  reviewer: string | null;
  tag: string | null;
  priority: Priority | null;
  /** The ticket type's key (stable, unlike its id). */
  type: string | null;
  due: Due | null;
  /** A page of the website, as its path (e.g. /pricing). */
  page: string | null;
  /** Include archived tickets (list view only). */
  archived: boolean;
  /** The browser's name as captured (e.g. "Safari"). */
  browser: string | null;
  /** How each board column is stacked (not a filter: it hides nothing). */
  sort: BoardSort;
};

export const NO_FILTERS: Filters = {
  view: 'board',
  mine: false,
  assignee: null,
  reviewer: null,
  tag: null,
  priority: null,
  type: null,
  due: null,
  page: null,
  archived: false,
  browser: null,
  sort: 'manual',
};

const PRIORITIES: Priority[] = ['low', 'normal', 'high', 'urgent'];
const DUES: Due[] = ['overdue', 'soon', 'none'];
const ID = /^[0-9a-fA-F-]{36}$/;
const KEY = /^[a-z][a-z0-9_]{0,31}$/;

/** A WordPress user ID (a plain number): the WordPress edition's people are not UUIDs. */
const WP_USER = /^[1-9][0-9]{0,19}$/;
const person = (v: string | null) => (v && (v === 'me' || v === 'none' || ID.test(v) || WP_USER.test(v)) ? v : null);

/** Reads the address bar. Anything unknown or malformed is ignored, never trusted. */
export function parseFilters(search: string): Filters {
  const p = new URLSearchParams(search);
  const priority = p.get('priority');
  const due = p.get('due');
  const tag = p.get('tag');
  const type = p.get('type');
  const page = p.get('page');
  const browser = p.get('browser');
  const view = p.get('view');
  const sort = p.get('sort');
  return {
    view: view === 'list' || view === 'archive' ? view : 'board',
    mine: p.get('mine') === '1',
    assignee: person(p.get('assignee')),
    reviewer: person(p.get('reviewer')),
    tag: tag && ID.test(tag) ? tag : null,
    priority: PRIORITIES.includes(priority as Priority) ? (priority as Priority) : null,
    type: type && KEY.test(type) ? type : null,
    due: DUES.includes(due as Due) ? (due as Due) : null,
    page: page && page.startsWith('/') && page.length <= 300 ? page : null,
    archived: p.get('archived') === '1',
    browser: browser && /^[\w .()-]{1,40}$/.test(browser) ? browser : null,
    sort: BOARD_SORTS.some((s) => s.value === sort) ? (sort as BoardSort) : 'manual',
  };
}

/** The address-bar text for these filters ('' when nothing is set). */
export function filtersToSearch(f: Filters): string {
  const p = new URLSearchParams();
  if (f.view !== 'board') p.set('view', f.view);
  if (f.mine) p.set('mine', '1');
  if (f.assignee) p.set('assignee', f.assignee);
  if (f.reviewer) p.set('reviewer', f.reviewer);
  if (f.tag) p.set('tag', f.tag);
  if (f.priority) p.set('priority', f.priority);
  if (f.type) p.set('type', f.type);
  if (f.due) p.set('due', f.due);
  if (f.page) p.set('page', f.page);
  if (f.archived) p.set('archived', '1');
  if (f.browser) p.set('browser', f.browser);
  if (f.sort !== 'manual') p.set('sort', f.sort);
  const s = p.toString();
  return s ? `?${s}` : '';
}

/** Filters that narrow the tickets (the view toggle and "include archived" do not). */
export function activeFilterCount(f: Filters): number {
  return [f.mine, f.assignee, f.reviewer, f.tag, f.priority, f.type, f.due, f.page, f.browser].filter(Boolean).length;
}

/** The path part of a ticket's page address, or null when it is missing or not an address. */
export function pagePath(url: string | null): string | null {
  if (!url) return null;
  try {
    return new URL(url).pathname || '/';
  } catch {
    return null;
  }
}

/** Distinct pages the tickets came from, most used first. */
export function pageOptions(tickets: Pick<TicketSummary, 'page_url'>[]): string[] {
  const counts = new Map<string, number>();
  for (const t of tickets) {
    const p = pagePath(t.page_url);
    if (p) counts.set(p, (counts.get(p) ?? 0) + 1);
  }
  return [...counts.entries()].sort((a, b) => b[1] - a[1] || a[0].localeCompare(b[0])).map(([p]) => p);
}

/** Pages with feedback and how many tickets each has (the sidebar list), most first. */
export function pageCounts(tickets: Pick<TicketSummary, 'page_url'>[]): { path: string; count: number }[] {
  const counts = new Map<string, number>();
  for (const t of tickets) {
    const p = pagePath(t.page_url);
    if (p) counts.set(p, (counts.get(p) ?? 0) + 1);
  }
  return [...counts.entries()].sort((a, b) => b[1] - a[1] || a[0].localeCompare(b[0])).map(([path, count]) => ({ path, count }));
}

/** The browsers the tickets came from (for the "+ Browser" filter), most used first. */
export function browserOptions(tickets: Pick<TicketSummary, 'browser'>[]): string[] {
  const counts = new Map<string, number>();
  for (const t of tickets) if (t.browser) counts.set(t.browser, (counts.get(t.browser) ?? 0) + 1);
  return [...counts.entries()].sort((a, b) => b[1] - a[1] || a[0].localeCompare(b[0])).map(([b]) => b);
}

/** The board's headline numbers: open, overdue, awaiting sign-off ("done this week" comes from the server). */
export function boardStats(tickets: TicketSummary[], columns: Column[], today: string): { open: number; overdue: number; awaiting: number } {
  const done = new Set(columns.filter((c) => c.is_done).map((c) => c.id));
  let open = 0;
  let overdue = 0;
  let awaiting = 0;
  for (const t of tickets) {
    const isDone = done.has(t.column_id);
    if (!isDone) open++;
    if (dueState(t.due_date, today, isDone) === 'overdue') overdue++;
    if (isDone && t.signoff === 'pending') awaiting++;
  }
  return { open, overdue, awaiting };
}

/** Today as YYYY-MM-DD in the person's own time zone (deadlines are plain dates). */
export function todayString(now: Date = new Date()): string {
  const m = String(now.getMonth() + 1).padStart(2, '0');
  const d = String(now.getDate()).padStart(2, '0');
  return `${now.getFullYear()}-${m}-${d}`;
}

function addDays(day: string, n: number): string {
  const [y, m, d] = day.split('-').map(Number) as [number, number, number];
  return todayString(new Date(y, m - 1, d + n));
}

/** Due soon = within the next 7 days (today included). */
export const DUE_SOON_DAYS = 7;

export type DueState = 'overdue' | 'soon' | null;

export function dueState(due: string | null, today: string, isDone: boolean): DueState {
  if (!due || isDone) return null;
  if (due < today) return 'overdue';
  if (due <= addDays(today, DUE_SOON_DAYS)) return 'soon';
  return null;
}

export type FilterContext = {
  me: string | null;
  today: string;
  columns: Column[];
  types: TicketType[];
  /** tag ids per ticket */
  tagIds: Map<string, Set<string>>;
};

function personMatches(want: string, value: string | null, me: string | null): boolean {
  if (want === 'none') return value === null;
  if (want === 'me') return me !== null && value === me;
  return value === want;
}

export function filterTickets(tickets: TicketSummary[], f: Filters, ctx: FilterContext): TicketSummary[] {
  const done = new Set(ctx.columns.filter((c) => c.is_done).map((c) => c.id));
  const typeKey = new Map(ctx.types.map((t) => [t.id, t.key]));
  return tickets.filter((t) => {
    const isDone = done.has(t.column_id);
    if (f.mine) {
      const mineNow = ctx.me !== null && (t.assignee_id === ctx.me || t.reviewer_id === ctx.me);
      if (!mineNow || isDone) return false;
    }
    if (f.assignee && !personMatches(f.assignee, t.assignee_id, ctx.me)) return false;
    if (f.reviewer && !personMatches(f.reviewer, t.reviewer_id, ctx.me)) return false;
    if (f.tag && !ctx.tagIds.get(t.id)?.has(f.tag)) return false;
    if (f.priority && t.priority !== f.priority) return false;
    if (f.type && typeKey.get(t.type_id) !== f.type) return false;
    if (f.due) {
      const s = dueState(t.due_date, ctx.today, isDone);
      if (f.due === 'none' ? t.due_date !== null : s !== f.due) return false;
    }
    if (f.page && pagePath(t.page_url) !== f.page) return false;
    if (f.browser && (t.browser ?? '') !== f.browser) return false;
    return true;
  });
}

// ---------------------------------------------------------------- sorting (board columns)

/**
 * One board column's tickets in the chosen order. Ties keep the column's own (dragged) order,
 * so the sort is stable and nothing jumps around for no reason.
 * - priority: urgent, high, normal, low
 * - due: soonest deadline first; no deadline last
 * - assignee: by the person's name; unassigned last
 * - newest / oldest: by when the feedback came in
 */
export function sortColumn(tickets: TicketSummary[], sort: BoardSort, nameOf: (userId: string) => string): TicketSummary[] {
  if (sort === 'manual') return tickets;
  const index = new Map(tickets.map((t, i) => [t.id, i]));
  const tie = (a: TicketSummary, b: TicketSummary) => (index.get(a.id) ?? 0) - (index.get(b.id) ?? 0);
  const cmp = (a: TicketSummary, b: TicketSummary): number => {
    switch (sort) {
      case 'priority':
        return PRIORITY_RANK[b.priority] - PRIORITY_RANK[a.priority];
      case 'due':
        if (a.due_date === b.due_date) return 0;
        if (a.due_date === null) return 1;
        if (b.due_date === null) return -1;
        return a.due_date.localeCompare(b.due_date);
      case 'assignee':
        if (a.assignee_id === b.assignee_id) return 0;
        if (a.assignee_id === null) return 1;
        if (b.assignee_id === null) return -1;
        return nameOf(a.assignee_id).localeCompare(nameOf(b.assignee_id), undefined, { sensitivity: 'base' });
      case 'newest':
        return b.created_at.localeCompare(a.created_at);
      case 'oldest':
        return a.created_at.localeCompare(b.created_at);
    }
  };
  return [...tickets].sort((a, b) => cmp(a, b) || tie(a, b));
}

// ---------------------------------------------------------------- sorting (list view)
export type SortKey = 'number' | 'title' | 'priority' | 'due' | 'created';
export type Sort = { key: SortKey; dir: 'asc' | 'desc' };

const PRIORITY_RANK: Record<Priority, number> = { low: 0, normal: 1, high: 2, urgent: 3 };

export function sortTickets(tickets: TicketSummary[], sort: Sort, titleOf: (t: TicketSummary) => string): TicketSummary[] {
  const sign = sort.dir === 'asc' ? 1 : -1;
  const cmp = (a: TicketSummary, b: TicketSummary): number => {
    switch (sort.key) {
      case 'number':
        return a.number - b.number;
      case 'title':
        return titleOf(a).localeCompare(titleOf(b), undefined, { sensitivity: 'base' });
      case 'priority':
        return PRIORITY_RANK[a.priority] - PRIORITY_RANK[b.priority];
      case 'created':
        return a.created_at.localeCompare(b.created_at);
      case 'due': {
        // Tickets without a deadline always go last, whichever way you sort.
        if (a.due_date === null && b.due_date === null) return 0;
        if (a.due_date === null) return 1 / sign;
        if (b.due_date === null) return -1 / sign;
        return a.due_date.localeCompare(b.due_date);
      }
    }
  };
  return [...tickets].sort((a, b) => sign * cmp(a, b) || a.number - b.number);
}

/**
 * Who has how many open tickets (not in a "done" column), for the buttons at the top of the board
 * (0.14.2): [person id, count] pairs, me first, then most tickets first. Unassigned tickets are left out.
 */
export function openWorkload(tickets: TicketSummary[], columns: Column[], me: string | null): [string, number][] {
  const done = new Set(columns.filter((c) => c.is_done).map((c) => c.id));
  const counts = new Map<string, number>();
  for (const t of tickets) {
    if (!t.assignee_id || done.has(t.column_id)) continue;
    counts.set(t.assignee_id, (counts.get(t.assignee_id) ?? 0) + 1);
  }
  return [...counts].sort(([a, x], [b, y]) => (a === me ? -1 : b === me ? 1 : y - x));
}
