import type { ReactNode } from 'react';
import { diffWords } from '../diff';
import { captureInfo, consoleErrorLines, customFieldRows, formatDate, safeHref, ticketLabel, ticketTitle } from '../format';
import type { Ticket, TicketType } from '../types';
import { AttachmentList } from './Attachments';
import { RichText } from './RichText';

// The words and technical details of a ticket. All of it comes from strangers' browsers, so
// every value is a React text child (escaped), never HTML. Links only for http(s) addresses.

/**
 * The ticket's own text (plain or rich), or a note that there is none, and (WordPress edition,
 * 0.13.0) its attached files. `files` says who may remove them and what to do after.
 */
export function TicketBody({
  ticket,
  hasMore = false,
  files,
}: {
  ticket: Ticket;
  hasMore?: boolean;
  files?: { myId: string | null; canRemoveAny: boolean; onRemoved: (id: string) => void };
}) {
  return (
    <>
      {ticket.body.trim() ? (
        <RichText body={ticket.body} format={ticket.body_format} files={{ ticketId: ticket.id, list: ticket.attachments ?? [] }} />
      ) : (
        <p className="muted">{hasMore ? 'No extra comment.' : 'No comment text.'}</p>
      )}
      <AttachmentList
        ticketId={ticket.id}
        files={ticket.attachments}
        body={ticket.body}
        format={ticket.body_format}
        myId={files?.myId ?? null}
        canRemoveAny={files?.canRemoveAny ?? false}
        onRemoved={files?.onRemoved}
      />
    </>
  );
}

/** The answers to the ticket type's questions and a content change (before / after). */
export function TicketExtras({ ticket, type = null }: { ticket: Ticket; type?: TicketType | null }) {
  const answers = customFieldRows(ticket.custom_fields, type);
  const changed = ticket.content_after !== null && ticket.content_after !== undefined;
  return (
    <>
      {answers.length > 0 && (
        <section aria-label="Answers">
          <dl className="answers">
            {answers.map((a) => (
              <div key={a.label} className="answer">
                <dt>{a.label}</dt>
                <dd className="body-text">{a.value}</dd>
              </div>
            ))}
          </dl>
        </section>
      )}

      {changed && (
        <section aria-label="Text change" className="text-change">
          <h3>Text change</h3>
          <p className="diff">
            {diffWords(ticket.content_before ?? '', ticket.content_after ?? '').map((piece, i) =>
              piece.kind === 'removed' ? (
                <del key={i}>{piece.text}</del>
              ) : piece.kind === 'added' ? (
                <ins key={i}>{piece.text}</ins>
              ) : (
                <span key={i}>{piece.text}</span>
              ),
            )}
          </p>
          <dl className="before-after">
            <dt>Before</dt>
            <dd className="body-text">{ticket.content_before || '(empty)'}</dd>
            <dt>After</dt>
            <dd className="body-text">{ticket.content_after}</dd>
          </dl>
          {ticket.content_dynamic && (
            <p className="notice-dynamic">
              Heads up: this text changed by itself on the page while it was being edited, so “Before” may not match what the page shows now.
            </p>
          )}
        </section>
      )}
    </>
  );
}

/** True when the ticket has answers or a content change (so an empty text is "no extra comment"). */
export function hasExtras(ticket: Ticket, type: TicketType | null): boolean {
  return customFieldRows(ticket.custom_fields, type).length > 0 || (ticket.content_after !== null && ticket.content_after !== undefined);
}

/** Browser, system, sizes and console errors: last on the ticket, compact. */
export function TicketTech({ ticket, skipPage = false }: { ticket: Ticket; skipPage?: boolean }) {
  const rows = captureInfo(ticket).filter((r) => !(skipPage && r.label === 'Page'));
  const errors = consoleErrorLines(ticket.console_errors);
  return (
    <section aria-label="Technical details" className="tech">
      <h3>Captured details</h3>
      {rows.length === 0 ? (
        <p className="muted small">Nothing was captured.</p>
      ) : (
        <dl className="facts facts-compact">
          {rows.map((r) => {
            const href = r.label === 'Page' ? safeHref(r.value) : null;
            return (
              <div key={r.label} className="fact">
                <dt>{r.label}</dt>
                <dd>
                  {href ? (
                    <a href={href} target="_blank" rel="noopener noreferrer nofollow">
                      {r.value}
                    </a>
                  ) : (
                    r.value
                  )}
                </dd>
              </div>
            );
          })}
        </dl>
      )}
      {ticket.capture_status !== 'ok' && (
        <p className="muted small">
          Screenshot status: {ticket.capture_status}
          {ticket.capture_reason ? ` (${ticket.capture_reason})` : ''}
        </p>
      )}

      <h3>Console errors</h3>
      {errors.length === 0 ? (
        <p className="muted small">None recorded.</p>
      ) : (
        <ul className="errors">
          {errors.map((line, i) => (
            <li key={i}>
              <code>{line}</code>
            </li>
          ))}
        </ul>
      )}
    </section>
  );
}

/**
 * The whole ticket in reading order (used where there is no board around it): title, text,
 * media, answers, facts, technical details. The board's ticket panel (TicketDetail) arranges the
 * same pieces itself.
 */
export function TicketContent({
  ticket,
  prefix,
  names = {},
  type = null,
  media = null,
}: {
  ticket: Ticket;
  prefix: string;
  names?: Record<string, string>;
  type?: TicketType | null;
  /** Shown right under the comment (the screenshot): the first thing people look at. */
  media?: ReactNode;
}) {
  const who = (id: string | null, fallback: string) => (id && names[id]) || fallback;
  return (
    <>
      <h2 id="ticket-title">
        <span className="ticket-id">{ticketLabel(prefix, ticket.number)}</span> {ticketTitle(ticket)}
      </h2>
      <p className="muted small">
        {ticket.guest_name && !ticket.reporter_id ? `From ${ticket.guest_name} (guest)` : `Reported by ${who(ticket.reporter_id, 'a signed-in user')}`} · {formatDate(ticket.created_at)}
      </p>

      <section aria-label="Comment">
        <TicketBody ticket={ticket} hasMore={hasExtras(ticket, type)} />
      </section>

      {media}

      <TicketExtras ticket={ticket} type={type} />

      <dl className="facts">
        {type && (
          <>
            <dt>Type</dt>
            <dd>
              {type.icon ? `${type.icon} ` : ''}
              {type.name}
            </dd>
          </>
        )}
        <dt>Priority</dt>
        <dd>{ticket.priority}</dd>
        {ticket.due_date && (
          <>
            <dt>Deadline</dt>
            <dd>{ticket.due_date}</dd>
          </>
        )}
        {ticket.assignee_id && (
          <>
            <dt>Assignee</dt>
            <dd>{who(ticket.assignee_id, 'a team member')}</dd>
          </>
        )}
        {ticket.reviewer_id && (
          <>
            <dt>Reviewer</dt>
            <dd>{who(ticket.reviewer_id, 'someone on the project')}</dd>
          </>
        )}
      </dl>

      <TicketTech ticket={ticket} />
    </>
  );
}
