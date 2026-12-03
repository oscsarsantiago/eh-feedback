// Board logic with no screen or network in it, so it is easy to test.
import type { Column, ColumnGroup, ColumnStage, GroupPref, TicketSummary as Ticket } from './types';

export type TicketMove = { id: string; column_id: string; position: number };
export type ColumnMove = { id: string; position: number };

export function sortColumns<T extends Pick<Column, 'position' | 'name'>>(cols: T[]): T[] {
  return [...cols].sort((a, b) => a.position - b.position || a.name.localeCompare(b.name));
}

function byPosition(a: Ticket, b: Ticket): number {
  return a.position - b.position || a.number - b.number;
}

/** Tickets grouped by column, each list in board order. Every column gets a list (maybe empty). */
export function groupTickets(columns: Column[], tickets: Ticket[]): Map<string, Ticket[]> {
  const map = new Map<string, Ticket[]>(columns.map((c) => [c.id, []]));
  for (const t of tickets) map.get(t.column_id)?.push(t);
  for (const list of map.values()) list.sort(byPosition);
  return map;
}

const MIN_GAP = 1e-6;

/**
 * Put a ticket at `index` in a column (0 = top). Returns the rows to save.
 * Normally one row: its position becomes the middle of its new neighbours. If neighbours are
 * so close there is no room left, the whole column is renumbered (1000, 2000, ...).
 */
export function planTicketMove(tickets: Ticket[], ticketId: string, toColumnId: string, index: number): TicketMove[] {
  const moving = tickets.find((t) => t.id === ticketId);
  if (!moving) return [];
  const target = tickets.filter((t) => t.column_id === toColumnId && t.id !== ticketId).sort(byPosition);
  const at = Math.max(0, Math.min(index, target.length));

  // Dropped exactly where it already is: nothing to save.
  const before = tickets.filter((t) => t.column_id === toColumnId).sort(byPosition);
  if (moving.column_id === toColumnId && before.findIndex((t) => t.id === ticketId) === at) return [];

  const prev = target[at - 1];
  const next = target[at];
  let position: number;
  if (!prev && !next) position = 1000;
  else if (!prev && next) position = next.position - 1000;
  else if (prev && !next) position = prev.position + 1000;
  else position = (prev!.position + next!.position) / 2;

  const gapOk = !prev || !next || next.position - prev.position > MIN_GAP * 2;
  if (gapOk) return [{ id: ticketId, column_id: toColumnId, position }];

  const order = [...target.slice(0, at), moving, ...target.slice(at)];
  return order.map((t, i) => ({ id: t.id, column_id: toColumnId, position: (i + 1) * 1000 }));
}

/** Keyboard moves: 'up'/'down' inside the column, 'left'/'right' to the next column (to its top). */
export function planKeyboardMove(
  columns: Column[],
  tickets: Ticket[],
  ticketId: string,
  dir: 'up' | 'down' | 'left' | 'right',
): TicketMove[] {
  const t = tickets.find((x) => x.id === ticketId);
  if (!t) return [];
  const cols = sortColumns(columns);
  const grouped = groupTickets(cols, tickets);
  const list = grouped.get(t.column_id) ?? [];
  const i = list.findIndex((x) => x.id === ticketId);
  if (dir === 'up') return i > 0 ? planTicketMove(tickets, ticketId, t.column_id, i - 1) : [];
  if (dir === 'down') return i < list.length - 1 ? planTicketMove(tickets, ticketId, t.column_id, i + 1) : [];
  const ci = cols.findIndex((c) => c.id === t.column_id);
  const dest = cols[dir === 'left' ? ci - 1 : ci + 1];
  return dest ? planTicketMove(tickets, ticketId, dest.id, 0) : [];
}

/** Is there already a column with this name (ignoring capitals and extra spaces)? `exceptId` lets a column keep its own name. */
export function columnNameTaken(columns: Column[], name: string, exceptId?: string): boolean {
  const key = name.trim().replace(/\s+/g, ' ').toLowerCase();
  return columns.some((c) => c.id !== exceptId && c.name.trim().replace(/\s+/g, ' ').toLowerCase() === key);
}

export function nextColumnPosition(columns: Column[]): number {
  return columns.reduce((max, c) => Math.max(max, c.position), -1) + 1;
}

/** Apply planned moves to a local copy (used for instant on-screen updates). */
export function applyTicketMoves(tickets: Ticket[], moves: TicketMove[]): Ticket[] {
  if (moves.length === 0) return tickets;
  const byId = new Map(moves.map((m) => [m.id, m]));
  return tickets.map((t) => {
    const m = byId.get(t.id);
    return m ? { ...t, column_id: m.column_id, position: m.position } : t;
  });
}

export function applyColumnMoves(columns: Column[], moves: ColumnMove[]): Column[] {
  const byId = new Map(moves.map((m) => [m.id, m.position]));
  return columns.map((c) => (byId.has(c.id) ? { ...c, position: byId.get(c.id)! } : c));
}

/** Deleting a column: its tickets go to the bottom of another column first. */
export function planColumnDelete(columns: Column[], tickets: Ticket[], columnId: string, destId: string): TicketMove[] {
  if (columnId === destId || !columns.some((c) => c.id === destId)) return [];
  const moving = tickets.filter((t) => t.column_id === columnId).sort(byPosition);
  const dest = tickets.filter((t) => t.column_id === destId);
  const last = dest.reduce((max, t) => Math.max(max, t.position), 0);
  return moving.map((t, i) => ({ id: t.id, column_id: destId, position: last + (i + 1) * 1000 }));
}

// ---------------------------------------------------------------- column groups (step 8)
// A group holds several columns (e.g. a "Review" stage). On the board a group sits where its
// first column is; columns outside any group stand alone; groups with no columns yet go last.

export type GroupBlock = { kind: 'group'; group: ColumnGroup; columns: Column[] };
export type ColumnBlock = { kind: 'column'; column: Column };
export type Block = GroupBlock | ColumnBlock;
export type Target = { kind: 'group' | 'column'; id: string };
export type GroupMove = { id: string; position: number };
export type BoardMoves = { columns: ColumnMove[]; groups: GroupMove[] };

export function sortGroups(groups: ColumnGroup[]): ColumnGroup[] {
  return [...groups].sort((a, b) => a.position - b.position || a.name.localeCompare(b.name));
}

export function layoutBoard(groups: ColumnGroup[], columns: Column[]): Block[] {
  const blocks: Block[] = [];
  const placed = new Map<string, GroupBlock>();
  for (const c of sortColumns(columns)) {
    const group = c.group_id ? groups.find((g) => g.id === c.group_id) : undefined;
    if (!group) {
      blocks.push({ kind: 'column', column: c });
      continue;
    }
    let block = placed.get(group.id);
    if (!block) {
      block = { kind: 'group', group, columns: [] };
      placed.set(group.id, block);
      blocks.push(block);
    }
    block.columns.push(c);
  }
  for (const g of sortGroups(groups)) if (!placed.has(g.id)) blocks.push({ kind: 'group', group: g, columns: [] });
  return blocks;
}

/** Every column in the order it is shown, left to right. */
export function flatColumns(blocks: Block[]): Column[] {
  return blocks.flatMap((b) => (b.kind === 'group' ? b.columns : [b.column]));
}

/** Numbers columns 0, 1, 2... and groups 0, 1, 2... in shown order; returns only what changed. */
function renumber(blocks: Block[]): BoardMoves {
  const columns = flatColumns(blocks).flatMap((c, i) => (c.position === i ? [] : [{ id: c.id, position: i }]));
  const groups = blocks
    .filter((b): b is GroupBlock => b.kind === 'group')
    .flatMap((b, i) => (b.group.position === i ? [] : [{ id: b.group.id, position: i }]));
  return { columns, groups };
}

const isEmptyGroup = (b: Block) => b.kind === 'group' && b.columns.length === 0;

/** A block's fixed stage (0.15.0, WordPress), or undefined on a board without stages. */
export function blockStage(b: Block): ColumnStage | undefined {
  return b.kind === 'column' ? b.column.stage : b.columns[0]?.stage;
}

/** New and Ready for review are fixed: renamed, never moved, removed, grouped or made Done. */
export const isFixedColumn = (c: Column) => c.stage === 'new' || c.stage === 'review';

export type StagedBoard = { before: Block[]; work: Block[]; after: Block[]; notes: Block[] };

/**
 * A board with fixed stages (0.15.0) in three parts: New, then In progress (the team's own columns
 * and groups, shown together), then Ready for review and Done, then (0.15.1) Notes & resources: the
 * "No action needed" columns, empty when there are none. Null on a board without stages.
 */
export function splitStages(blocks: Block[]): StagedBoard | null {
  if (!blocks.some((b) => blockStage(b) !== undefined)) return null;
  const out: StagedBoard = { before: [], work: [], after: [], notes: [] };
  for (const b of blocks) {
    const s = blockStage(b);
    if (s === 'new') out.before.push(b);
    else if (s === 'review' || s === 'done') out.after.push(b);
    else if (s === 'notes') out.notes.push(b);
    else out.work.push(b); // In progress, and groups with no columns yet
  }
  return out;
}

/**
 * One step left (-1) or right (+1). A column inside a group moves among that group's columns;
 * a group or a loose column swaps with its neighbour. Returns null when it cannot move.
 */
export function planShift(blocks: Block[], target: Target, delta: -1 | 1): BoardMoves | null {
  const inGroup = target.kind === 'column' ? blocks.find((b): b is GroupBlock => b.kind === 'group' && b.columns.some((c) => c.id === target.id)) : undefined;
  if (inGroup) {
    const i = inGroup.columns.findIndex((c) => c.id === target.id);
    const j = i + delta;
    if (j < 0 || j >= inGroup.columns.length) return null;
    const columns = [...inGroup.columns];
    [columns[i], columns[j]] = [columns[j]!, columns[i]!];
    return renumber(blocks.map((b) => (b === inGroup ? { ...inGroup, columns } : b)));
  }
  const i = blocks.findIndex((b) => (target.kind === 'group' ? b.kind === 'group' && b.group.id === target.id : b.kind === 'column' && b.column.id === target.id));
  const j = i + delta;
  if (i < 0 || j < 0 || j >= blocks.length) return null;
  // Empty groups stay at the end, so they only swap with each other.
  if (isEmptyGroup(blocks[i]!) !== isEmptyGroup(blocks[j]!)) return null;
  // Fixed stages (0.15.0): a block only moves within its stage.
  const a = blockStage(blocks[i]!);
  const b = blockStage(blocks[j]!);
  if ((a || b) && a !== b) return null;
  const next = [...blocks];
  [next[i], next[j]] = [next[j]!, next[i]!];
  return renumber(next);
}

/**
 * Put a column under a group (at its end), or take it out (it then stands right after that group).
 * `groupId` is what to save on the column; `moves` renumbers the rest. Null if nothing changes.
 */
export function planSetGroup(blocks: Block[], columnId: string, groupId: string | null): { groupId: string | null; moves: BoardMoves } | null {
  const column = flatColumns(blocks).find((c) => c.id === columnId);
  if (!column || (column.group_id ?? null) === groupId) return null;
  if (groupId && !blocks.some((b) => b.kind === 'group' && b.group.id === groupId)) return null;
  const moved: Column = { ...column, group_id: groupId };
  const next: Block[] = [];
  for (const b of blocks) {
    if (b.kind === 'column') {
      if (b.column.id !== columnId) next.push(b);
    } else {
      const kept = b.columns.filter((c) => c.id !== columnId);
      const gets = groupId === b.group.id;
      next.push({ ...b, columns: gets ? [...kept, moved] : kept });
      if (!groupId && b.columns.some((c) => c.id === columnId)) next.push({ kind: 'column', column: moved });
    }
  }
  return { groupId, moves: renumber(next) };
}

export function applyGroupMoves(groups: ColumnGroup[], moves: GroupMove[]): ColumnGroup[] {
  const byId = new Map(moves.map((m) => [m.id, m.position]));
  return groups.map((g) => (byId.has(g.id) ? { ...g, position: byId.get(g.id)! } : g));
}

export function nextGroupPosition(groups: ColumnGroup[]): number {
  return groups.reduce((max, g) => Math.max(max, g.position), -1) + 1;
}

/** Folded or not: the person's own choice, else the group's default. */
export function isCollapsed(group: ColumnGroup, pref: GroupPref | undefined): boolean {
  return pref ? pref.collapsed : group.collapsed_default;
}

export type GroupStats = { total: number; overdue: number; unassigned: number; fresh: number };

const NEW_WINDOW_DAYS = 7;

const localDate = (d: Date) =>
  `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;

/**
 * What a folded group must not hide: how many tickets, how many are overdue (past their deadline,
 * not in a Done column), unassigned (not in a Done column) and new (made since this person last
 * looked at the group; if they never did, in the last 7 days).
 */
export function groupStats(columns: Column[], tickets: Ticket[], seenAt: string | null, now: Date = new Date()): GroupStats {
  const byColumn = new Map(columns.map((c) => [c.id, c]));
  const today = localDate(now);
  const since = seenAt ? Date.parse(seenAt) : now.getTime() - NEW_WINDOW_DAYS * 86_400_000;
  const stats: GroupStats = { total: 0, overdue: 0, unassigned: 0, fresh: 0 };
  for (const t of tickets) {
    const col = byColumn.get(t.column_id);
    if (!col) continue;
    stats.total++;
    if (!col.is_done) {
      if (t.due_date && t.due_date < today) stats.overdue++;
      if (!t.assignee_id) stats.unassigned++;
    }
    if (Date.parse(t.created_at) > since) stats.fresh++;
  }
  return stats;
}
