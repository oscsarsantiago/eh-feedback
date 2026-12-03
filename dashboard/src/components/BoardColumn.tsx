import { useLayoutEffect, useRef, useState, type DragEvent, type FormEvent } from 'react';
import type { Column, ColumnGroup, Tag, TicketSummary, TicketType } from '../types';
import { isFixedColumn } from '../board';
import { useMenuClose } from '../menu';
import { TicketCard } from './TicketCard';

type Props = {
  column: Column;
  count: number; // number of columns on the board
  canShiftLeft: boolean;
  canShiftRight: boolean;
  groups: ColumnGroup[];
  types: Map<string, TicketType>;
  tickets: TicketSummary[];
  allColumns: Column[];
  prefix: string;
  /** Members only: rename/move/delete the column and move tickets. */
  canEdit: boolean;
  /** How far along the board this column is (0..1): the thin bar under its name. */
  progress?: number;
  /** False while a filter or search narrows the board (see TicketCard). */
  canDrag?: boolean;
  unread?: Set<string>;
  /** tag ids per ticket, and the project's tags (for their names) */
  tagIds?: Map<string, Set<string>>;
  tagsById?: Map<string, Tag>;
  onOpenTicket: (id: string) => void;
  onKeyMove: (ticketId: string, dir: 'up' | 'down' | 'left' | 'right') => void;
  onDropTicket: (ticketId: string, index: number) => void;
  onRename: (name: string) => void;
  onShift: (delta: -1 | 1) => void;
  onSetGroup: (groupId: string | null) => void;
  onDelete: () => void;
  onToggleDone: () => void;
  /** WordPress edition: switch "No action needed" (no Next step for its tickets). */
  onToggleNoAction?: () => void;
};

/** Where in the list a drop landed: before the first card whose middle is below the pointer. */
export function dropIndex(list: HTMLElement, clientY: number, excludeId: string | null): number {
  const cards = Array.from(list.querySelectorAll<HTMLElement>('[data-ticket-id]')).filter((c) => c.dataset.ticketId !== excludeId);
  for (let i = 0; i < cards.length; i++) {
    const r = cards[i]!.getBoundingClientRect();
    if (clientY < r.top + r.height / 2) return i;
  }
  return cards.length;
}

export function BoardColumn(p: Props) {
  const listRef = useRef<HTMLUListElement>(null);
  const [over, setOver] = useState(false);
  const [renaming, setRenaming] = useState(false);
  const [draft, setDraft] = useState(p.column.name);
  const dragId = useRef<string | null>(null);
  // The cards skip redraws (TicketCard memo), so their handlers read the latest props from here.
  const latest = useRef(p);
  useLayoutEffect(() => {
    latest.current = p;
  });
  // 0.15.0: New and Ready for review are fixed; only In progress columns go in a group.
  const fixed = isFixedColumn(p.column);
  const groupable = !p.column.stage || p.column.stage === 'work';
  const menu = useMenuClose();

  function onDragOver(e: DragEvent) {
    if (!p.canEdit || p.canDrag === false || !e.dataTransfer.types.includes('text/x-eh-ticket')) return;
    e.preventDefault(); // allow dropping here
    e.dataTransfer.dropEffect = 'move';
    setOver(true);
  }
  function onDrop(e: DragEvent) {
    if (!p.canEdit) return;
    e.preventDefault();
    setOver(false);
    const id = e.dataTransfer.getData('text/x-eh-ticket');
    if (!id || !listRef.current) return;
    p.onDropTicket(id, dropIndex(listRef.current, e.clientY, id));
  }
  function submitRename(e: FormEvent) {
    e.preventDefault();
    const name = draft.trim();
    if (name && name !== p.column.name) p.onRename(name);
    setRenaming(false);
  }

  return (
    <section
      className={`column${over ? ' column-over' : ''}`}
      aria-label={`${p.column.name}, ${p.tickets.length} tickets`}
      // The whole column takes a dropped ticket, not only the strip of cards (0.13.3: since the
      // columns grew with the page, the space under the cards did not accept a drop).
      onDragOver={onDragOver}
      onDragLeave={(e) => {
        if (!e.currentTarget.contains(e.relatedTarget as Node | null)) setOver(false);
      }}
      onDrop={onDrop}
    >
      <header className="column-head">
        {renaming ? (
          <form onSubmit={submitRename} className="rename">
            <label className="sr-only" htmlFor={`rn-${p.column.id}`}>
              Column name
            </label>
            <input id={`rn-${p.column.id}`} autoFocus maxLength={80} value={draft} onChange={(e) => setDraft(e.target.value)} />
            <button type="submit" className="btn btn-small">
              Save
            </button>
            <button type="button" className="btn btn-small" onClick={() => setRenaming(false)}>
              Cancel
            </button>
          </form>
        ) : (
          <>
            <h2>
              {p.column.name} <span className="count">{p.tickets.length}</span>
              {p.column.is_done && <span className="pill">done</span>}
              {p.column.no_action && !p.column.is_done && <span className="pill">no action</span>}
            </h2>
            {p.canEdit && (
              <details className="menu" ref={menu}>
                <summary aria-label={`Column options for ${p.column.name}`}>⋯</summary>
                <div className="menu-items">
                  <button
                    type="button"
                    onClick={() => {
                      setDraft(p.column.name);
                      setRenaming(true);
                    }}
                  >
                    Rename
                  </button>
                  {/* 0.15.1: with fixed stages the board already has its Done stage, so no "Mark as Done". */}
                  {!fixed && !p.column.stage && (
                    <button type="button" onClick={p.onToggleDone}>
                      {p.column.is_done ? 'Not a Done column' : 'Mark as Done column'}
                    </button>
                  )}
                  {/* 0.15.1: only In progress columns become notes (New, Ready for review and Done can't). */}
                  {p.onToggleNoAction && (p.column.no_action || (!fixed && !p.column.is_done)) && (
                    <button type="button" onClick={p.onToggleNoAction}>
                      {p.column.no_action
                        ? p.column.stage
                          ? 'Move to In progress'
                          : 'Tickets here need action again'
                        : p.column.stage
                          ? 'Move to Notes'
                          : 'No action needed here'}
                    </button>
                  )}
                  {!fixed && (
                    <>
                      <button type="button" disabled={!p.canShiftLeft} onClick={() => p.onShift(-1)}>
                        Move left
                      </button>
                      <button type="button" disabled={!p.canShiftRight} onClick={() => p.onShift(1)}>
                        Move right
                      </button>
                    </>
                  )}
                  {groupable && (
                  <label className="menu-field">
                    Group
                    <select value={p.column.group_id ?? ''} onChange={(e) => p.onSetGroup(e.target.value || null)}>
                      <option value="">No group</option>
                      {p.groups.map((g) => (
                        <option key={g.id} value={g.id}>
                          {g.name}
                        </option>
                      ))}
                    </select>
                  </label>
                  )}
                  {fixed ? (
                    <p className="menu-note">A fixed stage: tickets move here on their own. It can be renamed, not moved or deleted.</p>
                  ) : (
                    <button type="button" className="danger" disabled={p.count <= 1} onClick={p.onDelete}>
                      Delete…
                    </button>
                  )}
                </div>
              </details>
            )}
          </>
        )}
      </header>
      {p.progress !== undefined && (
        <div className="col-bar" aria-hidden="true">
          <span style={{ width: `${Math.round(Math.max(0, Math.min(1, p.progress)) * 100)}%` }} />
        </div>
      )}
      <ul ref={listRef} className="column-list">
        {p.tickets.map((t) => (
          <TicketCard
            key={t.id}
            ticket={t}
            prefix={p.prefix}
            columns={p.allColumns}
            type={p.types.get(t.type_id)}
            canMove={p.canEdit}
            canDrag={p.canEdit && p.canDrag !== false}
            unread={p.unread?.has(t.id) ?? false}
            tagNames={[...(p.tagIds?.get(t.id) ?? [])].map((id) => p.tagsById?.get(id)?.name).filter((n): n is string => Boolean(n))}
            onOpen={() => latest.current.onOpenTicket(t.id)}
            onKeyMove={(dir) => latest.current.onKeyMove(t.id, dir)}
            onDragStart={(e) => {
              dragId.current = t.id;
              e.dataTransfer.setData('text/x-eh-ticket', t.id);
              e.dataTransfer.effectAllowed = 'move';
            }}
            onDragEnd={() => {
              dragId.current = null;
              setOver(false);
            }}
          />
        ))}
        {p.tickets.length === 0 && <li className="column-empty">No tickets here</li>}
      </ul>
    </section>
  );
}
