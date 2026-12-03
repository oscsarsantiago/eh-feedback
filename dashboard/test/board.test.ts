import { describe, expect, it } from 'vitest';
import {
  applyTicketMoves,
  groupTickets,
  nextColumnPosition,
  planColumnDelete,
  planKeyboardMove,
  planTicketMove,
  sortColumns,
} from '../src/board';
import { col, tix } from './fixtures';

const columns = [col('a', 0), col('b', 1), col('c', 2)];

describe('column order', () => {
  it('sorts by position', () => {
    expect(sortColumns([col('x', 2), col('y', 0)]).map((c) => c.id)).toEqual(['y', 'x']);
  });

  it('gives a new column the next free number', () => {
    expect(nextColumnPosition(columns)).toBe(3);
    expect(nextColumnPosition([])).toBe(0);
  });
});

describe('moving tickets', () => {
  const tickets = [tix('t1', 'a', 1000, 1), tix('t2', 'a', 2000, 2), tix('t3', 'b', 1000, 3)];

  it('groups tickets by column in board order, keeping empty columns', () => {
    const g = groupTickets(columns, [tix('x', 'a', 5, 1), tix('y', 'a', 1, 2)]);
    expect(g.get('a')!.map((t) => t.id)).toEqual(['y', 'x']);
    expect(g.get('c')).toEqual([]);
  });

  it('moves to an empty column', () => {
    expect(planTicketMove(tickets, 't1', 'c', 0)).toEqual([{ id: 't1', column_id: 'c', position: 1000 }]);
  });

  it('puts a ticket between two others, at the top and at the bottom', () => {
    expect(planTicketMove(tickets, 't3', 'a', 1)).toEqual([{ id: 't3', column_id: 'a', position: 1500 }]);
    expect(planTicketMove(tickets, 't3', 'a', 0)).toEqual([{ id: 't3', column_id: 'a', position: 0 }]);
    expect(planTicketMove(tickets, 't3', 'a', 99)).toEqual([{ id: 't3', column_id: 'a', position: 3000 }]);
  });

  it('reorders inside a column and ignores a drop on its own spot', () => {
    expect(planTicketMove(tickets, 't1', 'a', 1)).toEqual([{ id: 't1', column_id: 'a', position: 3000 }]);
    expect(planTicketMove(tickets, 't1', 'a', 0)).toEqual([]);
  });

  it('renumbers the column when there is no room left between neighbours', () => {
    const tight = [tix('p', 'a', 1, 1), tix('q', 'a', 1.0000001, 2), tix('m', 'b', 1, 3)];
    const moves = planTicketMove(tight, 'm', 'a', 1);
    expect(moves.map((m) => m.id)).toEqual(['p', 'm', 'q']);
    expect(moves.map((m) => m.position)).toEqual([1000, 2000, 3000]);
  });

  it('returns nothing for an unknown ticket', () => {
    expect(planTicketMove(tickets, 'nope', 'a', 0)).toEqual([]);
  });

  it('keyboard: up/down inside the column, left/right to the next column', () => {
    expect(planKeyboardMove(columns, tickets, 't2', 'up')).toEqual([{ id: 't2', column_id: 'a', position: 0 }]);
    expect(planKeyboardMove(columns, tickets, 't1', 'up')).toEqual([]);
    expect(planKeyboardMove(columns, tickets, 't2', 'down')).toEqual([]);
    expect(planKeyboardMove(columns, tickets, 't1', 'right')).toEqual([{ id: 't1', column_id: 'b', position: 0 }]);
    expect(planKeyboardMove(columns, tickets, 't1', 'left')).toEqual([]);
  });

  it('applies moves to a copy without changing the original', () => {
    const moves = planTicketMove(tickets, 't1', 'c', 0);
    const next = applyTicketMoves(tickets, moves);
    expect(next.find((t) => t.id === 't1')!.column_id).toBe('c');
    expect(tickets.find((t) => t.id === 't1')!.column_id).toBe('a');
  });

  it('deleting a column sends its tickets to the bottom of the chosen one, in order', () => {
    const moves = planColumnDelete(columns, tickets, 'a', 'b');
    expect(moves).toEqual([
      { id: 't1', column_id: 'b', position: 2000 },
      { id: 't2', column_id: 'b', position: 3000 },
    ]);
    expect(planColumnDelete(columns, tickets, 'a', 'a')).toEqual([]);
    expect(planColumnDelete(columns, tickets, 'a', 'gone')).toEqual([]);
  });
});
