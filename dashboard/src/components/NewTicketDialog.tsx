import { VisibilityOptions } from './VisibilityOptions';
import { useState, type FormEvent } from 'react';
import { ApiError, createTicket } from '../api';
import { supabase } from '../supabase';
import { actionText, NEXT_ACTION_CHOICES, type Column, type NextAction, type Person, type Ticket, type TicketType } from '../types';
import { RichEditor } from './RichEditor';

/**
 * "+ New ticket" on the board (team only, WordPress edition): a ticket the team writes themselves,
 * without a screenshot. Only the title is needed. It is internal unless "Client can see" is
 * picked, and goes into the first open column unless another one is chosen. It can be handed to
 * someone on the team at once ("Assign to", then "To do what", 0.13.1), like a handoff.
 * The server checks all of it again.
 */
export function NewTicketDialog({
  columns,
  types,
  people = [],
  myId = null,
  onCancel,
  onCreated,
}: {
  columns: Column[];
  types: TicketType[];
  people?: Person[];
  myId?: string | null;
  onCancel: () => void;
  onCreated: (t: Ticket) => void;
}) {
  const open = columns.filter((c) => !c.is_done);
  const [title, setTitle] = useState('');
  const [body, setBody] = useState('');
  const [type, setType] = useState('');
  const [priority, setPriority] = useState<Ticket['priority']>('normal');
  const [visibility, setVisibility] = useState<Ticket['visibility']>('members');
  const [columnId, setColumnId] = useState(open[0]?.id ?? '');
  const [who, setWho] = useState('');
  const [what, setWhat] = useState<NextAction>('fix');
  const team = people.filter((p) => p.role === 'member');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  async function submit(e: FormEvent) {
    e.preventDefault();
    if (!title.trim()) return setError('Give the ticket a short title.');
    setBusy(true);
    setError(null);
    try {
      const made = await createTicket(supabase, {
        title: title.trim(),
        ...(body.trim() ? { body, format: 'md' as const } : {}),
        ...(type ? { type } : {}),
        priority,
        visibility,
        ...(columnId && columnId !== open[0]?.id ? { column_id: columnId } : {}),
        ...(who ? { assignee_id: who, next_action: what } : {}),
      });
      onCreated(made);
    } catch (err) {
      setError(err instanceof ApiError ? err.message : 'Could not make the ticket.');
      setBusy(false);
    }
  }

  return (
    <div
      className="overlay"
      role="presentation"
      onKeyDown={(e) => {
        if (e.key === 'Escape') {
          e.stopPropagation();
          onCancel();
        }
      }}
    >
      <form className="dialog dialog-wide" role="dialog" aria-modal="true" aria-labelledby="nt-title" onSubmit={(e) => void submit(e)}>
        <h2 id="nt-title">New ticket</h2>
        <label htmlFor="nt-name">Title</label>
        <input id="nt-name" maxLength={200} autoFocus value={title} onChange={(e) => setTitle(e.target.value)} placeholder="e.g. Update the footer year" />
        <RichEditor id="nt-body" label="Details (optional)" placeholder="What needs to happen?" onChange={setBody} />
        {team.length > 0 && (
          <div className="nt-grid">
            <label>
              <span>Assign to</span>
              <select id="nt-who" value={who} onChange={(e) => setWho(e.target.value)}>
                <option value="">Nobody yet</option>
                {team.map((p) => (
                  <option key={p.user_id} value={p.user_id}>
                    {p.user_id === myId ? `${p.display_name} (you)` : p.display_name}
                  </option>
                ))}
              </select>
            </label>
            {who && (
              <label>
                <span>To do</span>
                <select id="nt-what" value={what} onChange={(e) => setWhat(e.target.value as NextAction)}>
                  {NEXT_ACTION_CHOICES.map((a) => (
                    <option key={a} value={a}>
                      {actionText(a)}
                    </option>
                  ))}
                </select>
              </label>
            )}
          </div>
        )}
        <div className="nt-grid">
          {types.length > 1 && (
            <label>
              <span>Kind</span>
              <select value={type} onChange={(e) => setType(e.target.value)}>
                <option value="">General</option>
                {types
                  .filter((t) => t.key !== 'general')
                  .map((t) => (
                    <option key={t.id} value={t.key}>
                      {t.name}
                    </option>
                  ))}
              </select>
            </label>
          )}
          <label>
            <span>Priority</span>
            <select id="nt-priority" value={priority} onChange={(e) => setPriority(e.target.value as Ticket['priority'])}>
              <option value="low">Low</option>
              <option value="normal">Normal</option>
              <option value="high">High</option>
              <option value="urgent">Urgent</option>
            </select>
          </label>
          {open.length > 1 && (
            <label>
              <span>Column</span>
              <select value={columnId} onChange={(e) => setColumnId(e.target.value)}>
                {open.map((c) => (
                  <option key={c.id} value={c.id}>
                    {c.name}
                  </option>
                ))}
              </select>
            </label>
          )}
          <label>
            <span>Who can see it</span>
            <select value={visibility} onChange={(e) => setVisibility(e.target.value as Ticket['visibility'])}>
              <VisibilityOptions />
            </select>
          </label>
        </div>
        {error && (
          <p className="state-error" role="alert">
            {error}
          </p>
        )}
        <div className="row">
          <button type="button" className="btn" onClick={onCancel} disabled={busy}>
            Cancel
          </button>
          <button type="submit" className="btn btn-primary" disabled={busy}>
            {busy ? 'Making it…' : 'Make ticket'}
          </button>
        </div>
      </form>
    </div>
  );
}
