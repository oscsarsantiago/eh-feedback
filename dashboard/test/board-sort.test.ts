// Sorting the tickets inside a board column (the "Sort" list on the board).
import { describe, expect, it } from 'vitest';
import { filtersToSearch, NO_FILTERS, openWorkload, parseFilters, sortColumn } from '../src/filters';
import { col, tix } from './fixtures';

const names: Record<string, string> = { u1: 'Zoe', u2: 'adam' };
const nameOf = (id: string) => names[id] ?? '';
const ids = (list: { id: string }[]) => list.map((t) => t.id);

const a = { ...tix('a', 'c', 1000), priority: 'low' as const, due_date: '2027-03-01', assignee_id: 'u1', created_at: '2026-11-01T10:00:00Z' };
const b = { ...tix('b', 'c', 2000), priority: 'urgent' as const, due_date: null, assignee_id: null, created_at: '2026-11-03T10:00:00Z' };
const c = { ...tix('c', 'c', 3000), priority: 'high' as const, due_date: '2027-01-15', assignee_id: 'u2', created_at: '2026-11-02T10:00:00Z' };
const d = { ...tix('d', 'c', 4000), priority: 'urgent' as const, due_date: '2027-01-15', assignee_id: 'u2', created_at: '2026-11-02T10:00:00Z' };
const column = [a, b, c, d]; // the dragged ("my order") order

describe('board column sort', () => {
  it('keeps the dragged order for "My order"', () => {
    expect(sortColumn(column, 'manual', nameOf)).toBe(column);
  });

  it('priority: urgent first; ties keep the dragged order', () => {
    expect(ids(sortColumn(column, 'priority', nameOf))).toEqual(['b', 'd', 'c', 'a']);
  });

  it('deadline: soonest first, no deadline last', () => {
    expect(ids(sortColumn(column, 'due', nameOf))).toEqual(['c', 'd', 'a', 'b']);
  });

  it('who does it: by name (any case), nobody last', () => {
    expect(ids(sortColumn(column, 'assignee', nameOf))).toEqual(['c', 'd', 'a', 'b']);
  });

  it('newest and oldest first', () => {
    expect(ids(sortColumn(column, 'newest', nameOf))).toEqual(['b', 'c', 'd', 'a']);
    expect(ids(sortColumn(column, 'oldest', nameOf))).toEqual(['a', 'c', 'd', 'b']);
  });

  it('never changes the list it was given', () => {
    sortColumn(column, 'priority', nameOf);
    expect(ids(column)).toEqual(['a', 'b', 'c', 'd']);
  });

  it('goes into the address bar, and junk there is ignored', () => {
    expect(filtersToSearch({ ...NO_FILTERS, sort: 'due' })).toBe('?sort=due');
    expect(filtersToSearch(NO_FILTERS)).toBe('');
    expect(parseFilters('?sort=due').sort).toBe('due');
    expect(parseFilters('?sort=<script>').sort).toBe('manual');
  });
});

// 0.14.2: the buttons at the top of the board say who has how many open tickets.
describe('who has what', () => {
  const cols = [{ ...col('open', 1), is_done: false }, { ...col('done', 2), is_done: true }];
  const t = (id: string, who: string | null, col = 'open') => ({ ...a, id, assignee_id: who, column_id: col });
  it('counts open tickets per person, me first, then most first; done and unassigned left out', () => {
    const list = [t('1', 'u2'), t('2', 'u2'), t('3', 'u3'), t('4', 'u3'), t('5', 'u3'), t('6', 'u1'), t('7', 'u1', 'done'), t('8', null)];
    expect(openWorkload(list, cols, 'u1')).toEqual([['u1', 1], ['u3', 3], ['u2', 2]]);
  });
  it('a click filters by that person (assignee= in the address)', () => {
    expect(filtersToSearch({ ...NO_FILTERS, assignee: 'me' })).toBe('?assignee=me');
    expect(parseFilters('?do=fix')).toEqual(NO_FILTERS);
    // WordPress people are plain numbers (this filter never worked there before 0.14.2).
    expect(parseFilters('?assignee=3').assignee).toBe('3');
    expect(parseFilters('?assignee=3x').assignee).toBeNull();
    expect(parseFilters('?assignee=0').assignee).toBeNull();
  });
});
