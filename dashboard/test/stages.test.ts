import { describe, expect, it } from 'vitest';
import { isFixedColumn, layoutBoard, planShift, splitStages } from '../src/board';
import type { Column, ColumnGroup, ColumnStage } from '../src/types';
import { col } from './fixtures';

// 0.15.0 (WordPress): fixed stages New | In progress (the team's columns) | Ready for review | Done.
const st = (id: string, position: number, stage: ColumnStage, group_id: string | null = null): Column => ({
  ...col(id, position),
  stage,
  group_id,
  is_done: stage === 'done',
});
const grp = (id: string, position: number): ColumnGroup => ({ id, project_id: 'p1', name: id, position, collapsed_default: false });
const ids = (blocks: ReturnType<typeof layoutBoard>) => blocks.map((b) => (b.kind === 'group' ? `${b.group.id}[${b.columns.map((c) => c.id).join(',')}]` : b.column.id));

describe('fixed stages', () => {
  const cols = [st('new', 0, 'new'), st('doing', 1, 'work'), st('qa', 2, 'work', 'g'), st('blocked', 3, 'work', 'g'), st('review', 4, 'review'), st('done', 5, 'done')];
  const blocks = layoutBoard([grp('g', 0), grp('empty', 1)], cols);

  it('splits the board into New, In progress (columns, groups, empty groups) and the rest', () => {
    const s = splitStages(blocks)!;
    expect(ids(s.before)).toEqual(['new']);
    expect(ids(s.work)).toEqual(['doing', 'g[qa,blocked]', 'empty[]']);
    expect(ids(s.after)).toEqual(['review', 'done']);
    expect(s.notes).toEqual([]); // no Notes & resources frame
  });

  // 0.15.1: "No action needed" columns sit in their own area after Done.
  const withNotes = layoutBoard([grp('g', 0)], [...cols, st('res', 6, 'notes'), st('notes', 7, 'notes')]);

  it('puts Notes & resources columns after Done', () => {
    const s = splitStages(withNotes)!;
    expect(ids(s.after)).toEqual(['review', 'done']);
    expect(ids(s.notes)).toEqual(['res', 'notes']);
    expect(ids(s.work)).toEqual(['doing', 'g[qa,blocked]']);
  });

  it('moves a notes column only among notes columns', () => {
    expect(planShift(withNotes, { kind: 'column', id: 'res' }, -1)).toBeNull(); // would pass Done
    expect(planShift(withNotes, { kind: 'column', id: 'res' }, 1)).not.toBeNull();
    expect(planShift(withNotes, { kind: 'column', id: 'notes' }, 1)).toBeNull();
    expect(planShift(withNotes, { kind: 'column', id: 'done' }, 1)).toBeNull(); // Done can't pass into notes
  });

  it('is off on a board without stages (hosted)', () => {
    expect(splitStages(layoutBoard([], [col('a', 0), col('b', 1)]))).toBeNull();
  });

  it('moves a column or group only within its stage', () => {
    expect(planShift(blocks, { kind: 'column', id: 'doing' }, -1)).toBeNull(); // would pass New
    expect(planShift(blocks, { kind: 'column', id: 'doing' }, 1)).not.toBeNull(); // swaps with the group
    expect(planShift(blocks, { kind: 'group', id: 'g' }, 1)).toBeNull(); // would pass Ready for review
    expect(planShift(blocks, { kind: 'column', id: 'review' }, 1)).toBeNull();
    expect(planShift(blocks, { kind: 'column', id: 'new' }, 1)).toBeNull();
  });

  it('knows the fixed columns', () => {
    expect(cols.filter(isFixedColumn).map((c) => c.id)).toEqual(['new', 'review']);
    expect(isFixedColumn(col('hosted', 0))).toBe(false);
  });
});
