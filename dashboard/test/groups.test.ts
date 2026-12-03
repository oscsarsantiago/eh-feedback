import { describe, expect, it } from 'vitest';
import { flatColumns, groupStats, isCollapsed, layoutBoard, planSetGroup, planShift } from '../src/board';
import { diffWords } from '../src/diff';
import { customFieldRows } from '../src/format';
import type { ColumnGroup } from '../src/types';
import { col, tix } from './fixtures';

const grp = (id: string, position: number): ColumnGroup => ({ id, project_id: 'p1', name: id, position, collapsed_default: false });
const inGroup = (id: string, position: number, group_id: string | null) => ({ ...col(id, position), group_id });
const names = (blocks: ReturnType<typeof layoutBoard>) =>
  blocks.map((b) => (b.kind === 'group' ? `${b.group.id}[${b.columns.map((c) => c.id).join(',')}]` : b.column.id));

describe('column groups: layout', () => {
  it('puts a group where its first column is, keeps loose columns, and puts empty groups last', () => {
    const cols = [col('a', 0), inGroup('b', 1, 'g'), inGroup('c', 2, 'g'), col('d', 3)];
    expect(names(layoutBoard([grp('g', 0), grp('empty', 1)], cols))).toEqual(['a', 'g[b,c]', 'd', 'empty[]']);
  });

  it('treats a column whose group is gone as a loose column', () => {
    expect(names(layoutBoard([], [inGroup('a', 0, 'deleted'), col('b', 1)]))).toEqual(['a', 'b']);
  });

  it('lists columns in the order they are shown', () => {
    const blocks = layoutBoard([grp('g', 0)], [inGroup('a', 0, 'g'), col('b', 1), inGroup('c', 2, 'g')]);
    expect(flatColumns(blocks).map((c) => c.id)).toEqual(['a', 'c', 'b']);
  });
});

describe('column groups: moving things', () => {
  const groups = [grp('g', 0), grp('h', 1), grp('empty', 2)];
  const cols = [col('a', 0), inGroup('b', 1, 'g'), inGroup('c', 2, 'g'), inGroup('d', 3, 'h'), col('e', 4)];
  const blocks = layoutBoard(groups, cols);

  it('moves a column inside its group only', () => {
    expect(planShift(blocks, { kind: 'column', id: 'c' }, -1)).toEqual({
      columns: [
        { id: 'c', position: 1 },
        { id: 'b', position: 2 },
      ],
      groups: [],
    });
    expect(planShift(blocks, { kind: 'column', id: 'b' }, -1)).toBeNull(); // first in its group: no jumping out
    expect(planShift(blocks, { kind: 'column', id: 'c' }, 1)).toBeNull();
  });

  it('moves a whole group past its neighbour and renumbers the groups too', () => {
    const moves = planShift(blocks, { kind: 'group', id: 'g' }, 1)!;
    expect(moves.columns).toEqual([
      { id: 'd', position: 1 },
      { id: 'b', position: 2 },
      { id: 'c', position: 3 },
    ]);
    expect(moves.groups).toEqual([
      { id: 'h', position: 0 },
      { id: 'g', position: 1 },
    ]);
  });

  it('moves a loose column past a group as one step', () => {
    expect(planShift(blocks, { kind: 'column', id: 'a' }, 1)!.columns.map((m) => m.id)).toEqual(['b', 'c', 'a']);
    expect(planShift(blocks, { kind: 'column', id: 'a' }, -1)).toBeNull();
  });

  it('keeps empty groups at the end: they swap only with each other', () => {
    expect(planShift(blocks, { kind: 'group', id: 'empty' }, -1)).toBeNull();
    expect(planShift(blocks, { kind: 'column', id: 'e' }, 1)).toBeNull(); // last real block cannot jump past the empty group
    const two = layoutBoard([grp('x', 0), grp('y', 1)], []);
    expect(planShift(two, { kind: 'group', id: 'y' }, -1)).toEqual({
      columns: [],
      groups: [
        { id: 'y', position: 0 },
        { id: 'x', position: 1 },
      ],
    });
  });

  it('puts a column under a group at its end, and takes it out right after the group', () => {
    const into = planSetGroup(blocks, 'e', 'g')!;
    expect(into.groupId).toBe('g');
    expect(into.moves.columns).toEqual([
      { id: 'e', position: 3 },
      { id: 'd', position: 4 },
    ]);
    const out = planSetGroup(blocks, 'b', null)!;
    expect(out.groupId).toBeNull();
    expect(out.moves.columns).toEqual([
      { id: 'c', position: 1 },
      { id: 'b', position: 2 },
    ]);
  });

  it('does nothing for no change, an unknown column or an unknown group', () => {
    expect(planSetGroup(blocks, 'a', null)).toBeNull();
    expect(planSetGroup(blocks, 'b', 'g')).toBeNull();
    expect(planSetGroup(blocks, 'zzz', 'g')).toBeNull();
    expect(planSetGroup(blocks, 'a', 'nope')).toBeNull();
  });

  it('uses the persons own choice to fold, else the group default', () => {
    expect(isCollapsed({ ...grp('g', 0), collapsed_default: true }, undefined)).toBe(true);
    expect(isCollapsed({ ...grp('g', 0), collapsed_default: true }, { group_id: 'g', collapsed: false, seen_at: '' })).toBe(false);
  });
});

describe('column groups: what a folded group must not hide', () => {
  const now = new Date(2026, 10, 29, 12, 0, 0); // 29 Nov 2026, local time
  const cols = [col('a', 0), { ...col('done', 1), is_done: true }];
  const t = (id: string, column: string, extra: Partial<ReturnType<typeof tix>> = {}) => ({ ...tix(id, column, 1), ...extra });

  it('counts overdue, unassigned and new, and ignores Done columns for overdue and unassigned', () => {
    const tickets = [
      t('1', 'a', { due_date: '2026-11-28', assignee_id: 'u', created_at: '2026-11-01T00:00:00Z' }), // overdue
      t('2', 'a', { due_date: '2026-11-29', assignee_id: 'u', created_at: '2026-11-01T00:00:00Z' }), // due today: not overdue
      t('3', 'a', { created_at: '2026-11-01T00:00:00Z' }), // unassigned
      t('4', 'done', { due_date: '2026-01-01', created_at: '2026-11-01T00:00:00Z' }), // finished: neither
      t('5', 'elsewhere'), // not in this group
    ];
    expect(groupStats(cols, tickets, '2026-12-01T00:00:00Z', now)).toEqual({ total: 4, overdue: 1, unassigned: 1, fresh: 0 });
  });

  it('"new" means made since this person last looked; never looked = the last 7 days', () => {
    const tickets = [
      t('1', 'a', { created_at: '2026-11-20T10:00:00Z' }),
      t('2', 'a', { created_at: '2026-11-28T10:00:00Z' }),
      t('3', 'a', { created_at: '2026-11-10T10:00:00Z' }),
    ];
    expect(groupStats(cols, tickets, '2026-11-25T00:00:00Z', now).fresh).toBe(1);
    expect(groupStats(cols, tickets, null, now).fresh).toBe(1);
    expect(groupStats(cols, tickets, '2026-11-01T00:00:00Z', now).fresh).toBe(3);
  });
});

describe('text change diff', () => {
  const text = (p: ReturnType<typeof diffWords>) => p.map((x) => `${x.kind}:${x.text}`);

  it('marks only the words that changed', () => {
    expect(text(diffWords('Welcome to our shop', 'Welcome to my shop'))).toEqual(['same:Welcome to ', 'removed:our', 'added:my', 'same: shop']);
  });

  it('handles additions, removals and no change', () => {
    expect(text(diffWords('Hello', 'Hello world'))).toEqual(['same:Hello', 'added: world']);
    expect(text(diffWords('Hello world', 'Hello'))).toEqual(['same:Hello', 'removed: world']);
    expect(text(diffWords('Same', 'Same'))).toEqual(['same:Same']);
    expect(text(diffWords('', 'New text'))).toEqual(['added:New text']);
  });

  it('never loses text: removed + same rebuilds the before, added + same rebuilds the after', () => {
    const before = 'The quick brown fox jumps over the lazy dog';
    const after = 'A quick red fox leaps over the very lazy dog!';
    const d = diffWords(before, after);
    expect(d.filter((p) => p.kind !== 'added').map((p) => p.text).join('')).toBe(before);
    expect(d.filter((p) => p.kind !== 'removed').map((p) => p.text).join('')).toBe(after);
  });

  it('copes with a huge text without freezing', () => {
    const big = 'word '.repeat(2000);
    expect(text(diffWords(big, big + 'x'))).toHaveLength(2);
  });
});

describe('answers to a ticket type', () => {
  const bug = { fields: [{ key: 'what_happened', label: 'What happened?' }, { key: 'steps', label: 'How can we see it too?' }] };

  it('labels answers with the type words, in the type order, and skips blanks', () => {
    expect(customFieldRows({ steps: '1. Click', what_happened: 'It broke', empty: '  ' }, bug)).toEqual([
      { label: 'What happened?', value: 'It broke' },
      { label: 'How can we see it too?', value: '1. Click' },
    ]);
  });

  it('still shows an answer whose question was removed later, and ignores non-text junk', () => {
    expect(customFieldRows({ old_question: 'Still here', n: 5, o: { x: 1 } }, bug)).toEqual([{ label: 'old question', value: 'Still here' }]);
    expect(customFieldRows(null, bug)).toEqual([]);
    expect(customFieldRows(['x'] as unknown as Record<string, unknown>, bug)).toEqual([]);
    expect(customFieldRows({ a: 'b' }, null)).toEqual([{ label: 'a', value: 'b' }]);
  });
});

describe('column names', () => {
  const cols = [col('a', 0), { ...col('b', 1), name: 'Blocked' }];
  it('treats names that differ only by capitals or spaces as the same', async () => {
    const { columnNameTaken } = await import('../src/board');
    expect(columnNameTaken(cols, 'blocked')).toBe(true);
    expect(columnNameTaken(cols, '  BLOCKED  ')).toBe(true);
    expect(columnNameTaken(cols, 'Needs  review')).toBe(false);
  });
  it('lets a column keep its own name when renamed', async () => {
    const { columnNameTaken } = await import('../src/board');
    expect(columnNameTaken(cols, 'blocked', 'b')).toBe(false);
  });
});
