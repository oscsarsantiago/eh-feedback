import { memo, type DragEvent, type KeyboardEvent } from 'react';
import { ticketLabel, ticketTitle } from '../format';
import { actionText, VISIBILITY_WORDS, type Column, type TicketSummary, type TicketType } from '../types';
import { useCardInfo } from './card-info';

type Props = {
  ticket: TicketSummary;
  prefix: string;
  columns: Column[];
  /** The ticket's type: a coloured edge + label on the card (General gets a plain grey edge, no label). */
  type?: TicketType;
  /** Members only. Clients get no drag and no keyboard move (the server refuses anyway). */
  canMove?: boolean;
  /** Dragging off while a filter is on: positions would be guessed from a partial list. */
  canDrag?: boolean;
  /** New activity since this person last opened it. */
  unread?: boolean;
  /** Names of the tags on the ticket (plain text). */
  tagNames?: string[];
  onOpen: () => void;
  onKeyMove: (dir: 'up' | 'down' | 'left' | 'right') => void;
  onDragStart: (e: DragEvent) => void;
  onDragEnd: () => void;
};

const KEYS: Record<string, 'up' | 'down' | 'left' | 'right'> = {
  ArrowUp: 'up',
  ArrowDown: 'down',
  ArrowLeft: 'left',
  ArrowRight: 'right',
};

const SIGNOFF_LABEL = { pending: 'awaiting sign-off', approved: 'approved', reopened: 'reopened' } as const;

/** The page's path ("/about"), short enough for a card; the full address is on the ticket. */
function pagePath(url: string | null): string {
  if (!url) return '';
  try {
    const u = new URL(url);
    if (u.protocol !== 'https:' && u.protocol !== 'http:') return '';
    const path = u.pathname === '/' ? '/' : u.pathname.replace(/\/$/, '');
    return path.length > 28 ? `${path.slice(0, 27)}…` : path;
  } catch {
    return '';
  }
}

/** Today in the viewer's own calendar, as YYYY-MM-DD (deadlines are dates without a time). */
function today(): string {
  const d = new Date();
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}

function shortDate(ymd: string): string {
  const d = new Date(`${ymd}T00:00:00`);
  return Number.isNaN(d.getTime()) ? ymd : d.toLocaleDateString(undefined, { month: 'short', day: 'numeric' });
}

/** Colour family for a ticket type (CSS classes `type-*`); unknown types get one picked from their key. */
const TYPE_COLOURS = ['bug', 'content', 'design', 'question', 'violet', 'pink'] as const;
const KNOWN: Record<string, (typeof TYPE_COLOURS)[number]> = { bug: 'bug', content_change: 'content', design_tweak: 'design', question: 'question' };
export function typeColour(key: string | undefined): string {
  if (!key || key === 'general') return 'general';
  const known = KNOWN[key];
  if (known) return known;
  let h = 0;
  for (const ch of key) h = (h * 31 + ch.charCodeAt(0)) >>> 0;
  return TYPE_COLOURS[h % TYPE_COLOURS.length] ?? 'general';
}

/**
 * A card on the board (design review 2026-12-01: cards must be told apart at a glance):
 * a coloured edge + label for the type, the title (the biggest thing), the page, a few facts
 * (urgent/high, deadline, tags), and whose move it is: the assignee, or the reviewer while it
 * waits for sign-off. Browser details live on the ticket, not the card.
 * Every piece of ticket text below is a React text child: shown as plain text, never as HTML.
 * Moving: drag, or Alt + arrow keys, or the Column list inside the ticket (no list on the card).
 */
function Card({ ticket, prefix, columns, type, canMove = true, canDrag = canMove, unread = false, tagNames = [], onOpen, onKeyMove, onDragStart, onDragEnd }: Props) {
  const { names, myId, comments } = useCardInfo();
  const label = ticketLabel(prefix, ticket.number);
  const page = pagePath(ticket.page_url);
  const done = columns.find((c) => c.id === ticket.column_id)?.is_done ?? false;
  const overdue = Boolean(ticket.due_date && !done && ticket.due_date < today());
  const count = comments.get(ticket.id);
  // Whose move is it? While it waits for sign-off, the reviewer's; otherwise the assignee's.
  const reviewing = ticket.signoff === 'pending' && ticket.reviewer_id !== null;
  const ownerId = reviewing ? ticket.reviewer_id : ticket.assignee_id;
  const assignee = ownerId ? (ownerId === myId ? 'You' : (names[ownerId] ?? 'Someone')) : null;
  const colour = typeColour(type?.key);

  function onKeyDown(e: KeyboardEvent) {
    const dir = KEYS[e.key];
    if (canMove && e.altKey && dir) {
      e.preventDefault();
      onKeyMove(dir);
    }
  }

  return (
    <li
      className={`ticket type-${colour}${unread ? ' ticket-unread' : ''}${done ? ' ticket-done' : ''}`}
      draggable={canDrag}
      onDragStart={canDrag ? onDragStart : undefined}
      onDragEnd={canDrag ? onDragEnd : undefined}
      data-ticket-id={ticket.id}
    >
      <button type="button" className="ticket-open" onClick={onOpen} onKeyDown={onKeyDown} data-ticket-open={ticket.id} title={canMove ? 'Open. Drag, or Alt + arrow keys, to move.' : undefined}>
        <span className="ticket-top">
          {/* The number comes first for screen readers ("EH-2 ..."); CSS shows the type label on the left. */}
          <span className="ticket-id">{label}</span>
          {unread && <span className="dot" role="img" aria-label="new activity" title="New activity" />}
          {type && type.key !== 'general' && <span className="ticket-type">{type.name}</span>}
        </span>
        <span className="ticket-title">{ticketTitle(ticket)}</span>
        {page && <span className="ticket-page">{page}</span>}
        <span className="ticket-meta">
          {(ticket.priority === 'high' || ticket.priority === 'urgent') && <span className={`pill pill-${ticket.priority}`}>{ticket.priority === 'urgent' ? 'Urgent' : 'High'}</span>}
          {ticket.due_date && (
            <span className={`pill${overdue ? ' pill-overdue' : ''}`}>
              {overdue ? 'Overdue' : 'Due'} · {shortDate(ticket.due_date)}
            </span>
          )}
          {ticket.visibility === 'members' && <span className="pill pill-team" title="Clients can't see this">{VISIBILITY_WORDS.members}</span>}
          {/* In a done column the card is green; "approved" would only repeat that (0.14.2). */}
          {ticket.signoff && !reviewing && !(done && ticket.signoff === 'approved') && <span className="pill">{SIGNOFF_LABEL[ticket.signoff]}</span>}
          {tagNames.map((n) => (
            <span key={n} className="pill pill-tag">
              {n}
            </span>
          ))}
        </span>
        <span className="ticket-foot">
          {/* 0.14.2: the person as a small name tag, the task in plain words beside it; nothing when nobody has it. */}
          {assignee && (
            <span className="ticket-assignee" title={`${reviewing ? 'To check: ' : 'Assigned to '}${assignee}`}>
              <span className="sr-only">{reviewing ? 'To check: ' : 'Assigned to '}</span>
              <span className="ticket-person person-tag" data-initial={assignee.charAt(0).toUpperCase()}>
                {assignee}
              </span>
              {reviewing && <span className="ticket-todo"> · to check</span>}
              {!reviewing && ticket.next_action && <span className="ticket-todo"> · {actionText(ticket.next_action)}</span>}
            </span>
          )}
          {count && count.total > 0 && (
            <span className="ticket-comments">
              {count.unread > 0 && (
                <span className="badge-comments" title={`${count.unread} new comment${count.unread === 1 ? '' : 's'}`}>
                  <span aria-hidden="true">💬 </span>
                  {count.unread}
                  <span className="sr-only"> new comment{count.unread === 1 ? '' : 's'}, </span>
                </span>
              )}
              <span className="muted" title={`${count.total} comment${count.total === 1 ? '' : 's'}`}>
                {count.unread > 0 ? '' : <span aria-hidden="true">💬 </span>}
                {count.total}
                <span className="sr-only"> comment{count.total === 1 ? '' : 's'} in all</span>
              </span>
            </span>
          )}
        </span>
      </button>
    </li>
  );
}

/**
 * Speed: a card redraws only when its own data changes, not on every keystroke or live refresh of
 * the board. The handlers are ignored here, so the column must pass ones that always call the
 * latest code (BoardColumn reads its props through a ref). Names and comment counts come from
 * context, which still redraws the card when they change.
 */
export const TicketCard = memo(Card, (a, b) => {
  for (const k of Object.keys({ ...a, ...b }) as (keyof Props)[]) {
    if (typeof a[k] === 'function' || typeof b[k] === 'function') continue;
    if (k === 'tagNames') {
      if ((a.tagNames ?? []).join('|') !== (b.tagNames ?? []).join('|')) return false;
    } else if (a[k] !== b[k]) return false;
  }
  return true;
});
