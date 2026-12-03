import { useMemo, useState } from 'react';
import { dueState, sortTickets, todayString, type Sort, type SortKey } from '../filters';
import { ticketLabel, ticketTitle } from '../format';
import type { Column, Tag, TicketSummary, TicketType } from '../types';

type Props = {
  tickets: TicketSummary[];
  prefix: string;
  columns: Column[];
  types: TicketType[];
  /** user id -> display name */
  names: Record<string, string>;
  tags: Tag[];
  tagIds: Map<string, Set<string>>;
  unread: Set<string>;
  onOpen: (id: string) => void;
};

const HEAD: { key: SortKey | null; label: string }[] = [
  { key: 'number', label: 'Ticket' },
  { key: 'title', label: 'Title' },
  { key: null, label: 'Type' },
  { key: null, label: 'Column' },
  { key: 'priority', label: 'Priority' },
  { key: null, label: 'Assignee' },
  { key: null, label: 'Reviewer' },
  { key: 'due', label: 'Deadline' },
  { key: null, label: 'Tags' },
  { key: 'created', label: 'Created' },
];

/** The same tickets as the board, as a table you can sort. All cells are plain text. */
export function ListView({ tickets, prefix, columns, types, names, tags, tagIds, unread, onOpen }: Props) {
  const [sort, setSort] = useState<Sort>({ key: 'number', dir: 'desc' });
  const rows = useMemo(() => sortTickets(tickets, sort, ticketTitle), [tickets, sort]);
  const colById = useMemo(() => new Map(columns.map((c) => [c.id, c])), [columns]);
  const typeById = useMemo(() => new Map(types.map((t) => [t.id, t])), [types]);
  const tagById = useMemo(() => new Map(tags.map((t) => [t.id, t])), [tags]);
  const today = todayString();

  function toggle(key: SortKey) {
    setSort((s) => (s.key === key ? { key, dir: s.dir === 'asc' ? 'desc' : 'asc' } : { key, dir: key === 'title' || key === 'number' ? 'asc' : 'desc' }));
  }

  if (tickets.length === 0) return <p className="muted list-empty">No tickets match.</p>;

  return (
    <div className="table-wrap">
      <table className="list">
        <caption className="sr-only">Tickets</caption>
        <thead>
          <tr>
            {HEAD.map((h) => (
              <th key={h.label} scope="col" aria-sort={h.key && sort.key === h.key ? (sort.dir === 'asc' ? 'ascending' : 'descending') : undefined}>
                {h.key ? (
                  <button type="button" className="sort" onClick={() => toggle(h.key as SortKey)}>
                    {h.label}
                    {sort.key === h.key ? (sort.dir === 'asc' ? ' ▲' : ' ▼') : ''}
                  </button>
                ) : (
                  h.label
                )}
              </th>
            ))}
          </tr>
        </thead>
        <tbody>
          {rows.map((t) => {
            const col = colById.get(t.column_id);
            const type = typeById.get(t.type_id);
            const due = dueState(t.due_date, today, col?.is_done ?? false);
            const ticketTagNames = [...(tagIds.get(t.id) ?? [])].map((id) => tagById.get(id)?.name).filter((n): n is string => Boolean(n));
            return (
              <tr key={t.id} className={t.archived_at ? 'row-archived' : undefined}>
                <td>{ticketLabel(prefix, t.number)}</td>
                <td>
                  <button type="button" className="link" onClick={() => onOpen(t.id)} data-ticket-open={t.id}>
                    {ticketTitle(t)}
                  </button>
                  {unread.has(t.id) && <span className="dot" role="img" aria-label="new activity" title="New activity" />}
                  {t.archived_at && <span className="pill">archived</span>}
                </td>
                <td>{type ? type.name : ''}</td>
                <td>{col?.name ?? ''}</td>
                <td>{t.priority}</td>
                <td>{t.assignee_id ? (names[t.assignee_id] ?? 'Someone') : ''}</td>
                <td>{t.reviewer_id ? (names[t.reviewer_id] ?? 'Someone') : ''}</td>
                <td>
                  {t.due_date ?? ''}
                  {due === 'overdue' && <span className="pill pill-urgent">overdue</span>}
                  {due === 'soon' && <span className="pill pill-high">soon</span>}
                </td>
                <td>{ticketTagNames.join(', ')}</td>
                <td>{t.created_at.slice(0, 10)}</td>
              </tr>
            );
          })}
        </tbody>
      </table>
    </div>
  );
}
