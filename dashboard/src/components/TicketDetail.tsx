import { VISIBILITY_PAIRS } from './VisibilityOptions';
import { useCallback, useEffect, useRef, useState, type FormEvent, type ReactNode } from 'react';
import { addTicketTag, ApiError, changeTicketKindOrPage, createTag, deleteTicket, editTicketText, editTicketTitle, getTicket, listActivity, markTicketSeen, removeTicketTag, signOff, updateTicket, type TicketFields, type TicketPatch } from '../api';
import { describeActivity, editSide } from '../activity';
import { useAuth } from '../auth';
import { copyLinkOrShow } from '../clipboard';
import { isWp } from '../edition';
import { formatDate, formatDue, safeHref, ticketLabel, ticketTitle } from '../format';
import { plainText } from '../richtext';
import { navigate, sharePath, ticketPath } from '../router';
import { supabase } from '../supabase';
import type { Activity, Column, Person, Role, Tag, Ticket, TicketRef, TicketType } from '../types';
import { Comments } from './Comments';
import { NextStep } from './NextStep';
import { typeColour } from './TicketCard';
import { Recording } from './Recording';
import { RichEditor } from './RichEditor';
import { RichText } from './RichText';
import { Screenshot } from './Screenshot';
import { Empty, ErrorBox, Loading } from './States';
import { TagManager, TicketTags } from './Tags';
import { hasExtras, TicketBody, TicketExtras, TicketTech } from './TicketContent';
import { PendingFiles, useUploads } from './Attachments';

/** Longest ticket text the server takes (Eh_Feedback_Board::MAX_TICKET_CHARS). */
const MAX_TICKET_TEXT = 20000;

/** Longest title the server takes (Eh_Feedback_Board::MAX_TITLE_CHARS). */
const MAX_TITLE = 200;

const PRIORITY: Record<string, string> = { low: 'Low', normal: 'Normal', high: 'High', urgent: 'Urgent' };

type Props = {
  ticketId: string;
  prefix: string;
  columns: Column[];
  columnId: string | null;
  role: Role;
  people: Person[];
  /** The project's ticket types, to name the type and label the answers. */
  types?: TicketType[];
  /** The project's tags and the ids on this ticket. */
  tags?: Tag[];
  tagIds?: string[];
  /** Tags changed (and maybe a new tag was made): keep the board in step. */
  onTagsChanged?: (ticketId: string, tagIds: string[], newTag?: Tag) => void;
  /** Rename / delete a tag for the whole project (team only). Filtering by tag is a board filter chip. */
  onRenameTag?: (tag: Tag, name: string) => Promise<void>;
  onDeleteTag?: (tag: Tag) => Promise<void>;
  /** The person opened the ticket: its new-activity marker can go. */
  onSeen?: (ticketId: string) => void;
  /** A member deleted the ticket (WordPress build): take it off the board and close. */
  onDeleted?: (ticketId: string) => void;
  onClose: () => void;
  onMove: (columnId: string) => void;
  /** A member changed a field: update the card on the board. */
  onChanged: (id: string, fields: TicketPatch) => void;
  /** Approve/Reopen happened (reopen moves the ticket): reload the board. */
  onSignedOff: () => void;
  /** A new ticket was made from a comment (WordPress build): put it on the board. */
  onCreated?: (t: Ticket) => void;
};

const SIGNOFF_TEXT = {
  pending: 'Waiting for the client to approve or reopen.',
  approved: 'Approved by the client.',
  reopened: 'Reopened by the client.',
} as const;

export function TicketDetail({ ticketId, prefix, columns, columnId, role, people, types = [], tags = [], tagIds = [], onTagsChanged, onRenameTag, onDeleteTag, onSeen, onDeleted, onClose, onMove, onChanged, onSignedOff, onCreated }: Props) {
  const myId = useAuth().session?.user.id ?? null;
  const [ticket, setTicket] = useState<Ticket | null | undefined>(undefined);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [stepCount, setStepCount] = useState(0);
  const [copied, setCopied] = useState(false);
  const [activity, setActivity] = useState<Activity[]>([]);
  const closeRef = useRef<HTMLButtonElement>(null);
  const panelRef = useRef<HTMLElement>(null);
  const names = Object.fromEntries(people.map((p) => [p.user_id, p.display_name]));
  const isMember = role === 'member';

  const load = useCallback(() => {
    setError(null);
    getTicket(supabase, ticketId)
      .then(setTicket)
      .catch((e: Error) => setError(e.message));
    listActivity(supabase, ticketId)
      .then(setActivity)
      .catch(() => setActivity([])); // history is a nice-to-have
  }, [ticketId]);
  useEffect(load, [load]);
  // Looking at a ticket counts as seen: the new-activity marker on the board goes away.
  const loadedId = ticket ? ticket.id : null;
  useEffect(() => {
    if (!loadedId || !myId) return;
    void markTicketSeen(supabase, myId, loadedId);
    onSeen?.(loadedId);
  }, [loadedId, myId, onSeen]);
  // Reload after a move so the new column, sign-off state and history row show up.
  const lastColumn = useRef(columnId);
  useEffect(() => {
    if (columnId && columnId !== lastColumn.current) {
      lastColumn.current = columnId;
      load();
    }
  }, [columnId, load]);

  useEffect(() => closeRef.current?.focus(), []);
  useEffect(() => {
    const onKey = (e: KeyboardEvent) => {
      if (e.key === 'Escape') onClose();
    };
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, [onClose]);
  // A click on the board next to the panel closes it (0.13.1). Only clicks inside the dashboard
  // count (its shadow root in WordPress), and not while another window (a dialog) is open over it.
  useEffect(() => {
    const panel = panelRef.current;
    if (!panel) return;
    const root = panel.getRootNode() as Document | ShadowRoot;
    const onDown = (e: Event) => {
      if ((e as PointerEvent).button !== 0) return;
      const path = e.composedPath();
      if (path.includes(panel)) return;
      if (path.some((n) => n instanceof Element && (n.classList.contains('overlay') || n.getAttribute('role') === 'dialog'))) return;
      onClose();
    };
    root.addEventListener('pointerdown', onDown);
    return () => root.removeEventListener('pointerdown', onDown);
  }, [onClose]);

  async function save(fields: TicketFields) {
    if (!ticket) return;
    const before = ticket;
    setNotice(null);
    setTicket({ ...ticket, ...fields });
    try {
      await updateTicket(supabase, ticket.id, fields);
      onChanged(ticket.id, fields);
      listActivity(supabase, ticket.id).then(setActivity).catch(() => undefined);
    } catch (e) {
      setTicket(before);
      setNotice(e instanceof ApiError ? e.message : 'Could not save the change.');
    }
  }

  // Kind or page (WordPress edition, team): saved, then the ticket is read again (the server
  // stores the page in its own tidy form and the kind as an id).
  async function changeKindOrPage(values: { type?: string; page_url?: string }) {
    if (!ticket) return;
    setNotice(null);
    try {
      await changeTicketKindOrPage(supabase, ticket.id, values);
      const fresh = await getTicket(supabase, ticket.id);
      if (fresh) {
        setTicket(fresh);
        onChanged(fresh.id, { type_id: fresh.type_id, page_url: fresh.page_url });
      }
      refreshHistory();
    } catch (e) {
      setNotice(e instanceof ApiError ? e.message : 'Could not save the change.');
    }
  }

  async function changeTags(action: 'add' | 'remove', tagId: string) {
    if (!ticket) return;
    setNotice(null);
    try {
      if (action === 'add') await addTicketTag(supabase, ticket.project_id, ticket.id, tagId);
      else await removeTicketTag(supabase, ticket.id, tagId);
      const next = action === 'add' ? [...tagIds.filter((x) => x !== tagId), tagId] : tagIds.filter((x) => x !== tagId);
      onTagsChanged?.(ticket.id, next);
      listActivity(supabase, ticket.id).then(setActivity).catch(() => undefined);
    } catch (e) {
      setNotice(e instanceof ApiError ? e.message : 'Could not change the tags.');
    }
  }

  async function createAndAdd(name: string) {
    if (!ticket) return;
    setNotice(null);
    try {
      const tag = await createTag(supabase, ticket.project_id, name);
      await addTicketTag(supabase, ticket.project_id, ticket.id, tag.id);
      onTagsChanged?.(ticket.id, [...tagIds, tag.id], tag);
      listActivity(supabase, ticket.id).then(setActivity).catch(() => undefined);
    } catch (e) {
      setNotice(e instanceof ApiError ? e.message : 'Could not create the tag.');
    }
  }

  async function decide(decision: 'approved' | 'reopened') {
    if (!ticket) return;
    setBusy(true);
    setNotice(null);
    try {
      await signOff(supabase, ticket.id, decision);
      onSignedOff();
      load();
    } catch (e) {
      setNotice(e instanceof ApiError ? e.message : 'Something went wrong.');
    } finally {
      setBusy(false);
    }
  }

  async function remove() {
    if (!ticket) return;
    if (!window.confirm(`Delete ${ticketLabel(prefix, ticket.number)} for good? Its comments, history, screenshot and recording are deleted too. This cannot be undone.`)) return;
    setBusy(true);
    setNotice(null);
    try {
      await deleteTicket(supabase, ticket.id);
      onDeleted?.(ticket.id);
    } catch (e) {
      setNotice(e instanceof ApiError ? e.message : 'Could not delete the ticket.');
    } finally {
      setBusy(false);
    }
  }

  async function copyLink() {
    if (!ticket) return;
    // WordPress build: the site's own short link (?eh=142), made by the server.
    // On a plain http:// site the browser blocks the modern copy; copyLinkOrShow falls back.
    if (await copyLinkOrShow(ticket.link ?? `${window.location.origin}${sharePath(prefix, ticket.number)}`)) {
      setCopied(true);
      window.setTimeout(() => setCopied(false), 2000);
    }
  }

  const column = columns.find((c) => c.id === (columnId ?? ticket?.column_id));
  const members = people.filter((p) => p.role === 'member');
  // A ticket can be handed to anyone on the team, or the client who reported it.
  const reporter = ticket?.reporter_id ? people.find((p) => p.user_id === ticket.reporter_id && p.role !== 'member') : undefined;
  const handoffChoices = reporter ? [...members, reporter] : members;
  const who = (id: string | null, fallback: string) => (id && names[id]) || fallback;
  const type = ticket ? (types.find((t) => t.id === ticket.type_id) ?? null) : null;
  const pageHref = ticket ? safeHref(ticket.page_url) : null;
  // No account behind the ticket = a guest sent it (the WordPress edition gives the team the
  // guest's name in `contact`, never in `guest_name`). Clients are not told who others are.
  const guestName = ticket?.contact?.name || ticket?.guest_name;
  const reportedBy = !ticket
    ? ''
    : !ticket.reporter_id
      ? guestName
        ? `${guestName} (guest)`
        : isMember
          ? 'A guest'
          : 'Someone else'
      : ticket.reporter_id === myId
        ? 'You'
        : who(ticket.reporter_id, 'A signed-in user');
  const refreshHistory = () => {
    if (ticket) listActivity(supabase, ticket.id).then(setActivity).catch(() => undefined);
  };
  const ticketSaved = (next: Ticket) => {
    setTicket(next);
    onChanged(next.id, { title: next.title, body: next.body, body_format: next.body_format });
    refreshHistory();
  };

  return (
    <aside className="detail" role="dialog" aria-modal="false" aria-labelledby="ticket-title" aria-label="Ticket details" ref={panelRef}>
      <div className="detail-bar">
        {ticket && (
          <div className="tk-actions">
            <code className="small">{ticket.link ? (ticket.code ?? ticketLabel(prefix, ticket.number)) : sharePath(prefix, ticket.number)}</code>
            <IconButton label={copied ? 'Link copied' : 'Copy link'} icon={copied ? 'check' : 'link'} onClick={() => void copyLink()} />
            {isMember && !ticket.archived_at && <IconButton label="Archive ticket" icon="archive" disabled={busy} onClick={() => void save({ archived_at: new Date().toISOString() })} />}
            {isMember && isWp && <IconButton label="Delete ticket" icon="trash" danger disabled={busy} onClick={() => void remove()} />}
            {/* Who can see it sits up here beside the icons (owner, 2026-12-02), not in the side column. */}
            {isMember && (
              <PillSelect
                label="Who can see it"
                className=" tk-vis"
                value={ticket.visibility}
                options={VISIBILITY_PAIRS}
                onChange={(v) => void save({ visibility: v as Ticket['visibility'] })}
              />
            )}
          </div>
        )}
        <button type="button" className="btn detail-close" onClick={onClose} ref={closeRef}>
          ← Back to board
        </button>
      </div>
      <div className="detail-body">
        {error ? (
          <ErrorBox message={error} onRetry={load} />
        ) : ticket === undefined ? (
          <Loading what="Loading the ticket" />
        ) : ticket === null ? (
          <Empty title="Ticket not found">It may have been deleted, or you may not have access.</Empty>
        ) : (
          <div className="tk-layout">
            {/* Main column: the title, the request right under it, the conversation, then the next step. */}
            <div className="tk-main">
              <TicketTitle ticket={ticket} prefix={prefix} canEdit={isWp && ticket.can_edit_text === true} onSaved={ticketSaved} />
              {ticket.split_from && (
                <p className="tk-split-note">
                  Split from <TicketLink to={ticket.split_from} projectId={ticket.project_id} />
                </p>
              )}


              <TicketText ticket={ticket} canEdit={isWp && ticket.can_edit_text === true} hasMore={hasExtras(ticket, type)} onSaved={ticketSaved} myId={myId} isMember={isMember} />
              <TicketExtras ticket={ticket} type={type} />

              {notice && (
                <p className="state-error" role="alert">
                  {notice}
                </p>
              )}

              {column?.is_done && !isWp && (
                <section className="panel" aria-label="Sign-off">
                  <h3>Sign-off</h3>
                  <p>{SIGNOFF_TEXT[ticket.signoff ?? 'pending']}</p>
                  {!isMember && !(ticket.review_actions ?? []).includes('approve') && (
                    <div className="row">
                      <button type="button" className="btn btn-primary" disabled={busy || ticket.signoff === 'approved'} onClick={() => void decide('approved')}>
                        Approve
                      </button>
                      <button type="button" className="btn" disabled={busy} onClick={() => void decide('reopened')}>
                        Reopen
                      </button>
                    </div>
                  )}
                </section>
              )}

              {ticket.archived_at && (
                <section className="panel" aria-label="Archived">
                  <p>This ticket is archived, so it is not on the board.</p>
                  {isMember && (
                    <button type="button" className="btn" onClick={() => void save({ archived_at: null })}>
                      Bring back to the board
                    </button>
                  )}
                </section>
              )}


              {ticket.split_into && ticket.split_into.length > 0 && (
                <p className="tk-split-note">
                  Split into{' '}
                  {ticket.split_into.map((r, i) => (
                    <span key={r.id}>
                      {i > 0 ? ', ' : ''}
                      <TicketLink to={r} projectId={ticket.project_id} />
                    </span>
                  ))}
                </p>
              )}

              {/* 0.13.7: the next step sits between the request and the comments. */}
              {/* 0.13.5: in a "No action needed" column (e.g. Resources) there is no next step to show. */}
              {!(isWp && column?.no_action && !column.is_done) && (
                <NextStep
                  ticket={ticket}
                  isMember={isMember}
                  people={people}
                  handoffChoices={handoffChoices}
                  myId={myId}
                  closed={columns.find((c) => c.id === ticket.column_id)?.is_done === true}
                  handoffs={isWp}
                  onSave={(f) => void save(f)}
                  onStepped={(next) => {
                    setTicket(next);
                    onSignedOff();
                    refreshHistory();
                    setStepCount((n) => n + 1);
                  }}
                />
              )}

              <Comments
                ticketId={ticket.id}
                role={role}
                names={names}
                onPosted={refreshHistory}
                reloadKey={stepCount}
                onSplit={(made) => {
                  load();
                  onCreated?.(made);
                }}
              />

            </div>

            {/* Side column: the picture (and recording tab) first, then the facts as pills the team
                can change on hover, then the rest, quieter. */}
            <div className="tk-side">
              <TicketMedia ticket={ticket} />
              <TicketMeta
                ticket={ticket}
                columns={columns}
                columnId={columnId}
                type={type}
                types={types}
                reporter={reportedBy}
                pageHref={pageHref}
                isMember={isMember}
                onMove={onMove}
                onSave={(f) => void save(f)}
                onKindOrPage={isWp && isMember ? (v) => void changeKindOrPage(v) : undefined}
              />

              {(isMember || tagIds.length > 0) && (
                <details className="side-fold">
                  <summary>Tags ({tagIds.length})</summary>
                  <TicketTags
                    tags={tags}
                    tagIds={tagIds}
                    canEdit={isMember}
                    onAdd={(id) => void changeTags('add', id)}
                    onRemove={(id) => void changeTags('remove', id)}
                    onCreate={createAndAdd}
                  />
                  {isMember && onRenameTag && onDeleteTag && tags.length > 0 && <TagManager tags={tags} onRename={onRenameTag} onDelete={onDeleteTag} />}
                </details>
              )}

              <TicketTech ticket={ticket} skipPage />

              <details className="side-fold tech" aria-label="History">
                <summary>History ({activity.length})</summary>
                {activity.length === 0 ? (
                  <p className="muted small">No changes yet.</p>
                ) : (
                  <ul className="history">
                    {activity.map((a) => (
                      <li key={a.id}>
                        {describeActivity(a, { columns, types, names, myId })} <span className="muted small">· {formatDate(a.at)}</span>
                        <EditedText a={a} />
                      </li>
                    ))}
                  </ul>
                )}
              </details>
            </div>
          </div>
        )}
      </div>
    </aside>
  );
}

/**
 * The facts as one tidy list (0.13.8): a quiet label on the left, the value on the right. For the
 * team, Type/Status/Priority/Seen by are lists that show a border and ▾ on hover or keyboard focus
 * and save at once; Due is a friendly date that opens the date picker. Then who reported it, when,
 * the page, and (team only) the guest's contact.
 */
function TicketMeta({
  ticket,
  columns,
  columnId,
  type,
  types,
  reporter,
  pageHref,
  isMember,
  onMove,
  onSave,
  onKindOrPage,
}: {
  ticket: Ticket;
  columns: Column[];
  columnId?: string | null;
  type: TicketType | null;
  types: TicketType[];
  reporter: string;
  pageHref: string | null;
  isMember: boolean;
  onMove: (columnId: string) => void;
  onSave: (f: TicketFields) => void;
  /** Team, WordPress edition: change the kind or the page (0.13.3). */
  onKindOrPage?: (v: { type?: string; page_url?: string }) => void;
}) {
  const column = columns.find((c) => c.id === (columnId ?? ticket.column_id));
  const strong = ticket.priority === 'urgent' || ticket.priority === 'high' ? ' pill-strong' : '';
  const editKind = onKindOrPage !== undefined && types.length > 1;
  return (
    <dl className="tk-meta tk-grid">
      {(editKind || (type && type.key !== 'general')) && (
        <MetaRow label="Type">
          {editKind ? (
            <PillSelect
              label="Kind"
              className={` ticket-type type-${typeColour(type?.key ?? 'general')}`}
              value={type?.key ?? 'general'}
              options={types.map((t) => [t.key, t.name])}
              onChange={(v) => onKindOrPage?.({ type: v })}
            />
          ) : (
            type && <span className={`pill ticket-type type-${typeColour(type.key)}`}>{type.name}</span>
          )}
        </MetaRow>
      )}
      {(column || (isMember && columnId)) && (
        <MetaRow label="Status">
          {isMember && columnId ? (
            <PillSelect label="Column" value={columnId} options={columns.map((c) => [c.id, c.name])} onChange={onMove} />
          ) : (
            <span className="pill">{column?.name}</span>
          )}
        </MetaRow>
      )}
      <MetaRow label="Priority">
        {isMember ? (
          <PillSelect
            label="Priority"
            className={strong}
            value={ticket.priority}
            options={(['low', 'normal', 'high', 'urgent'] as const).map((p) => [p, PRIORITY[p] ?? p])}
            onChange={(v) => onSave({ priority: v as Ticket['priority'] })}
          />
        ) : (
          <span className={`pill${strong}`}>{PRIORITY[ticket.priority] ?? ticket.priority}</span>
        )}
      </MetaRow>
      {(isMember || ticket.due_date) && (
        <MetaRow label="Due">
          {isMember ? <DeadlinePill due={ticket.due_date} onSave={(d) => onSave({ due_date: d })} /> : <span className="pill">{formatDue(ticket.due_date ?? '')}</span>}
        </MetaRow>
      )}
      <MetaRow label="Reported by">{reporter}</MetaRow>
      <MetaRow label="Sent">{formatDate(ticket.created_at)}</MetaRow>
      {(onKindOrPage || ticket.page_url) && (
        <MetaRow label="Page">
          {onKindOrPage ? (
            <PageEdit url={ticket.page_url} href={pageHref} onSave={(page_url) => onKindOrPage({ page_url })} />
          ) : pageHref ? (
            <a href={pageHref} target="_blank" rel="noopener noreferrer nofollow" title={ticket.page_url ?? undefined}>
              {shortPage(ticket.page_url ?? '')} ↗
            </a>
          ) : (
            shortPage(ticket.page_url ?? '')
          )}
        </MetaRow>
      )}
      {isMember && ticket.contact && (
        <MetaRow label="Guest contact">
          <span className="tk-contact">
            {ticket.contact.name} · {ticket.contact.email}
          </span>
        </MetaRow>
      )}
    </dl>
  );
}

/** One label/value line of the facts list. */
function MetaRow({ label, children }: { label: string; children: ReactNode }) {
  return (
    <div className="tk-row">
      <dt>{label}</dt>
      <dd>{children}</dd>
    </div>
  );
}

/**
 * The page a ticket is about, for the team (0.13.3): the short address as a link, and on hover a
 * pencil to change it. A path like "/shop" is completed with this site's address; the server
 * accepts only pages of this site. Empty removes it.
 */
function PageEdit({ url, href, onSave }: { url: string | null; href: string | null; onSave: (url: string) => void }) {
  const [editing, setEditing] = useState(false);
  const [draft, setDraft] = useState(url ?? '');
  if (editing) {
    return (
      <form
        className="page-edit"
        onSubmit={(e) => {
          e.preventDefault();
          const v = draft.trim();
          onSave(v.startsWith('/') ? new URL(v, window.location.origin).href : v);
          setEditing(false);
        }}
      >
        <input aria-label="Page address" type="text" autoFocus value={draft} onChange={(e) => setDraft(e.target.value)} placeholder="/shop or the full address" />
        <button type="submit" className="btn btn-small">
          Save
        </button>
        <button type="button" className="btn btn-small" onClick={() => setEditing(false)}>
          Cancel
        </button>
      </form>
    );
  }
  return (
    <span className="page-show">
      {url ? (
        href ? (
          <a href={href} target="_blank" rel="noopener noreferrer nofollow" title={url}>
            {shortPage(url)} ↗
          </a>
        ) : (
          shortPage(url)
        )
      ) : (
        'No page'
      )}
      <button
        type="button"
        className="btn-link hover-only"
        onClick={() => {
          setDraft(url ?? '');
          setEditing(true);
        }}
      >
        {url ? 'Change page' : 'Add page'}
      </button>
    </span>
  );
}

/** A pill that is a list underneath (team only). The name is for screen readers and the tooltip. */
function PillSelect({ label, value, options, onChange, className = '' }: { label: string; value: string; options: [string, string][]; onChange: (v: string) => void; className?: string }) {
  return (
    <span className={`pill pill-edit${className}`} title={`Change: ${label.toLowerCase()}`}>
      <select aria-label={label} value={value} onChange={(e) => onChange(e.target.value)}>
        {options.map(([v, text]) => (
          <option key={v} value={v}>
            {text}
          </option>
        ))}
      </select>
      <span className="pill-caret" aria-hidden="true">
        ▾
      </span>
    </span>
  );
}

/**
 * The deadline as a friendly date ("Dec 14") that looks like the other pills; a click opens the
 * browser's date picker (an invisible date field over the pill). Without a deadline, "+ Deadline".
 */
function DeadlinePill({ due, onSave }: { due: string | null; onSave: (d: string | null) => void }) {
  const [adding, setAdding] = useState(false);
  const field = useRef<HTMLInputElement>(null);
  useEffect(() => {
    if (adding) openPicker(field.current);
  }, [adding]);
  if (!due && !adding) {
    return (
      <button type="button" className="pill pill-ghost" onClick={() => setAdding(true)}>
        + Deadline
      </button>
    );
  }
  return (
    <span className="pill pill-edit pill-date" title="Change: deadline">
      <span aria-hidden="true">{due ? formatDue(due) : 'Pick a date'}</span>
      <input
        ref={field}
        type="date"
        aria-label="Deadline"
        value={due ?? ''}
        onChange={(e) => onSave(e.target.value || null)}
        onBlur={() => setAdding(false)}
        onClick={(e) => openPicker(e.currentTarget)}
        onKeyDown={(e) => {
          if (e.key === 'Enter' || e.key === ' ') {
            e.preventDefault();
            openPicker(e.currentTarget);
          }
        }}
      />
      <span className="pill-caret" aria-hidden="true">
        ▾
      </span>
    </span>
  );
}

/** Opens a date field's picker where the browser allows it (not in tests or older browsers). */
function openPicker(el: HTMLInputElement | null) {
  if (!el) return;
  try {
    el.showPicker();
  } catch {
    el.focus();
  }
}

const ICONS = {
  link: 'M10 13a5 5 0 0 0 7.07 0l3-3a5 5 0 0 0-7.07-7.07l-1.5 1.5M14 11a5 5 0 0 0-7.07 0l-3 3a5 5 0 0 0 7.07 7.07l1.5-1.5',
  check: 'M5 12l5 5L20 7',
  archive: 'M3 4h18v4H3zM5 8v12h14V8M10 12h4',
  trash: 'M3 6h18M8 6V4h8v2M6 6l1 14h10l1-14M10 11v6M14 11v6',
};

/** A small square button with only an icon; its name is the label and the tooltip. */
function IconButton({ label, icon, onClick, disabled, danger }: { label: string; icon: keyof typeof ICONS; onClick: () => void; disabled?: boolean; danger?: boolean }) {
  return (
    <button type="button" className={`icon-btn${danger ? ' icon-danger' : ''}`} aria-label={label} title={label} disabled={disabled} onClick={onClick}>
      <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
        <path d={ICONS[icon]} />
      </svg>
    </button>
  );
}

/** "https://site.test/blog/" -> "/blog" for the meta line (the full address is the link's tooltip). */
function shortPage(url: string): string {
  try {
    const u = new URL(url);
    return u.pathname === '/' ? '/' : u.pathname.replace(/\/$/, '');
  } catch {
    return url;
  }
}

/** A link to another ticket that opens it on the board (the short link is the fallback). */
function TicketLink({ to, projectId }: { to: TicketRef; projectId: string }) {
  return (
    <a
      href={safeHref(to.link) ?? '#'}
      onClick={(e) => {
        e.preventDefault();
        navigate(ticketPath(projectId, to.id, to.number));
      }}
    >
      {to.code || 'another ticket'}
    </a>
  );
}

/** The title, with "Edit" for the people allowed to (one plain line; WordPress edition). */
function TicketTitle({ ticket, prefix, canEdit, onSaved }: { ticket: Ticket; prefix: string; canEdit: boolean; onSaved: (t: Ticket) => void }) {
  const [editing, setEditing] = useState(false);
  const [draft, setDraft] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  async function saveTitle(e: FormEvent) {
    e.preventDefault();
    const next = draft.replace(/\s+/g, ' ').trim();
    if (next === (ticket.title ?? '')) return setEditing(false);
    setBusy(true);
    setError(null);
    try {
      onSaved(await editTicketTitle(supabase, ticket.id, next));
      setEditing(false);
    } catch (err) {
      setError(err instanceof ApiError ? err.message : 'Could not save the title.');
    } finally {
      setBusy(false);
    }
  }

  if (editing) {
    return (
      <form className="tk-title-edit" onSubmit={(e) => void saveTitle(e)}>
        <label htmlFor="edit-ticket-title">Title</label>
        <input
          id="edit-ticket-title"
          autoFocus
          maxLength={MAX_TITLE}
          value={draft}
          placeholder="Empty: the board shows the first line of the request"
          onChange={(e) => setDraft(e.target.value)}
          onKeyDown={(e) => {
            if (e.key === 'Escape') {
              e.stopPropagation();
              e.nativeEvent.stopImmediatePropagation();
              setEditing(false);
            }
          }}
        />
        <div className="row">
          <button type="submit" className="btn btn-primary btn-small" disabled={busy}>
            {busy ? 'Saving…' : 'Save'}
          </button>
          <button type="button" className="btn btn-small" disabled={busy} onClick={() => setEditing(false)}>
            Cancel
          </button>
        </div>
        {error && (
          <p className="state-error" role="alert">
            {error}
          </p>
        )}
      </form>
    );
  }
  return (
    <div className="tk-title">
      <h2 id="ticket-title">
        {/* The code (#16) is in the bar at the top, so not again here (0.13.2). */}
        <span className="sr-only">{ticketLabel(prefix, ticket.number)} </span>
        {ticketTitle(ticket)}
      </h2>
      {canEdit && (
        <button
          type="button"
          className="btn btn-small btn-link"
          aria-label="Edit the title"
          onClick={() => {
            setDraft(ticket.title ?? '');
            setError(null);
            setEditing(true);
          }}
        >
          Edit
        </button>
      )}
    </div>
  );
}

/** For an edit in the history: the text before and after, when asked for (nothing is lost silently). */
function EditedText({ a }: { a: Activity }) {
  if (a.action !== 'text_edit' && a.action !== 'comment_edit') return null;
  const before = editSide(a.from_value);
  const after = editSide(a.to_value);
  if (!before || !after) return null;
  return (
    <details className="small history-edit">
      <summary>Show the old and new text</summary>
      <p className="muted">Before</p>
      <RichText body={before.text} format={before.format} />
      <p className="muted">After</p>
      <RichText body={after.text} format={after.format} />
    </details>
  );
}

/** The ticket's text, with "Edit" for the people allowed to (WordPress edition; the server checks again). */
function TicketText({
  ticket,
  canEdit,
  hasMore,
  onSaved,
  myId = null,
  isMember = false,
}: {
  ticket: Ticket;
  canEdit: boolean;
  hasMore: boolean;
  onSaved: (t: Ticket) => void;
  myId?: string | null;
  isMember?: boolean;
}) {
  const [editing, setEditing] = useState(false);
  const uploads = useUploads(ticket.id); // Attachments (0.13.0).
  // A file was removed: show the ticket without it.
  const fileRemoved = (fileId: string) => onSaved({ ...ticket, attachments: (ticket.attachments ?? []).filter((f) => f.id !== fileId) });
  const [text, setText] = useState('');
  const [touched, setTouched] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  async function saveText(e: FormEvent) {
    e.preventDefault();
    if (!touched && uploads.ids.length === 0) return setEditing(false);
    const body = touched ? text : ticket.body;
    if (!plainText(body, 'md').trim()) return setError('The text cannot be empty.');
    if (body.length > MAX_TICKET_TEXT) return setError(`That is too long (at most ${MAX_TICKET_TEXT} characters).`);
    setBusy(true);
    setError(null);
    try {
      const format = touched || ticket.body_format === 'md' ? 'md' : 'text';
      onSaved(uploads.ids.length > 0 ? await editTicketText(supabase, ticket.id, body, format, uploads.ids) : await editTicketText(supabase, ticket.id, body, format));
      uploads.clear();
      setEditing(false);
    } catch (err) {
      setError(err instanceof ApiError ? err.message : 'Could not save the text.');
    } finally {
      setBusy(false);
    }
  }

  // The request only repeats the title: no need to show it twice (still editable).
  const plain = plainText(ticket.body, ticket.body_format === 'md' ? 'md' : 'text').trim();
  const sameAsTitle = !hasMore && (ticket.attachments ?? []).length === 0 && plain !== '' && !plain.includes('\n') && plain === (ticket.title?.trim() || plain);
  if (sameAsTitle && !editing) {
    return canEdit ? (
      <div className="tk-request-same">
        <button
          type="button"
          className="btn btn-small btn-link"
          aria-label="Edit the request"
          onClick={() => {
            setTouched(false);
            setError(null);
            setEditing(true);
          }}
        >
          Add details to the request
        </button>
      </div>
    ) : null;
  }

  return (
    <section aria-label="Comment" className="tk-request">
      <div className="media-head">
        <h3 className="tk-request-head">Request details</h3>
        {canEdit && !editing && (
          <button
            type="button"
            className="btn btn-small"
            aria-label="Edit the request"
            onClick={() => {
              setTouched(false);
              setError(null);
              setEditing(true);
            }}
          >
            Edit
          </button>
        )}
      </div>
      {editing ? (
        <form className="stack" onSubmit={(e) => void saveText(e)}>
          <RichEditor
            id="edit-ticket-text"
            label="Edit the request"
            initialBody={ticket.body}
            initialFormat={ticket.body_format === 'md' ? 'md' : 'text'}
            autoFocus
            onChange={(md) => {
              setTouched(true);
              setText(md);
            }}
            files={{ ticketId: ticket.id, upload: uploads.upload, known: [...(ticket.attachments ?? []), ...uploads.pending] }}
          />
          <PendingFiles files={uploads.pending.filter((a) => !a.image || !text.includes(`eh-att:${a.id}`))} onRemove={(a) => void uploads.remove(a)} busy={uploads.busy} error={uploads.error} />
          <div className="row">
            <button type="submit" className="btn btn-primary btn-small" disabled={busy || uploads.busy}>
              {busy ? 'Saving…' : 'Save'}
            </button>
            <button type="button" className="btn btn-small" disabled={busy} onClick={() => setEditing(false)}>
              Cancel
            </button>
          </div>
          {error && (
            <p className="state-error" role="alert">
              {error}
            </p>
          )}
        </form>
      ) : (
        <>
          <TicketBody ticket={ticket} hasMore={hasMore} files={{ myId, canRemoveAny: isMember, onRemoved: fileRemoved }} />
          {ticket.edited_at && <p className="muted small">Edited {formatDate(ticket.edited_at)}</p>}
        </>
      )}
    </section>
  );
}

/** The picture and, when there is one, the recording, as two tabs (the recording loads when its tab opens). */
function TicketMedia({ ticket }: { ticket: Ticket }) {
  const hasRec = Boolean(ticket.recording_key);
  const [tab, setTab] = useState<'shot' | 'rec'>('shot');
  return (
    <div className="tk-media">
      {hasRec ? (
        <div className="media-tabs" role="tablist" aria-label="What the reporter saw">
          <button type="button" role="tab" aria-selected={tab === 'shot'} className={tab === 'shot' ? 'on' : ''} onClick={() => setTab('shot')}>
            Screenshot
          </button>
          <button type="button" role="tab" aria-selected={tab === 'rec'} className={tab === 'rec' ? 'on' : ''} onClick={() => setTab('rec')}>
            Recording
          </button>
        </div>
      ) : (
        <h3 className="media-title">Screenshot</h3>
      )}
      <div hidden={tab !== 'shot'}>
        <Screenshot ticket={ticket} heading={false} />
      </div>
      {hasRec && (
        <div hidden={tab !== 'rec'}>
          <Recording ticket={ticket} heading={false} />
        </div>
      )}
    </div>
  );
}
