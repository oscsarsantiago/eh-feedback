import { useState, type FormEvent } from 'react';
import { ApiError, stepTicket } from '../api';
import { supabase } from '../supabase';
import { actionText, nextActionChoices, type NextAction, type Person, type Ticket } from '../types';

/**
 * "Next step": whose move it is and what they should do.
 *
 * WordPress edition (0.12.0, handoffs): "Assigned to Mia · To do: Fix it".
 * - The team hands the ticket to someone (team, or the client who reported it) with an action.
 * - That person presses Done (a note is optional). A client gets "Looks good" / "Needs changes…"
 *   (a note is needed). Either way it goes back to whoever handed it over, to decide what is next.
 *   Team members who cannot finish simply hand it off (no separate "send back").
 * - The team hands it on, or closes it (it moves to the Done column).
 * Each step leaves a marker in the conversation. The server decides who gets which button
 * (`step_actions`) and checks again when pressed. Columns only describe where a ticket is.
 *
 * Hosted edition: just who does it (the handoffs need the WordPress server).
 */
export function NextStep({
  ticket,
  isMember,
  people,
  handoffChoices,
  myId,
  closed,
  handoffs,
  onSave,
  onStepped,
}: {
  ticket: Ticket;
  isMember: boolean;
  people: Person[];
  /** Who a ticket can be handed to (team, plus the client who reported it). */
  handoffChoices: Person[];
  myId: string | null;
  /** The ticket is in a Done column. */
  closed: boolean;
  /** WordPress edition: the handoff buttons. */
  handoffs: boolean;
  /** Change who does it (hosted), or take it off them (WordPress: Remove). */
  onSave: (fields: { assignee_id?: string | null; next_action?: NextAction | null }) => void;
  onStepped: (next: Ticket) => void;
}) {
  const names = Object.fromEntries(people.map((p) => [p.user_id, p.display_name]));
  const name = (id: string | null | undefined) => (id ? (id === myId ? 'You' : (names[id] ?? 'Someone')) : null);
  const members = people.filter((p) => p.role === 'member');
  const ownerId = ticket.assignee_id;
  const owner = name(ownerId);
  const action = ticket.next_action ?? null;
  const can = ticket.step_actions ?? [];

  const [form, setForm] = useState<null | 'handoff' | 'done' | 'changes'>(null);
  const [who, setWho] = useState('');
  const [what, setWhat] = useState<NextAction>('fix');
  const [note, setNote] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  // 0.14.3: say where the ticket went after a step (it moves to someone else, so the box changes).
  const [notice, setNotice] = useState<string | null>(null);
  // Finished work (fix, write, plan) goes to Ready for review, so the button says so (owner, 2026-12-02).
  const doneLabel = ticket.next_action && ['fix', 'write', 'plan'].includes(ticket.next_action) ? 'Ready for review' : 'Done ✓';

  function open(next: typeof form) {
    setForm(next);
    setNotice(null);
    setNote('');
    setError(null);
    if (next === 'handoff') {
      // Reassigning starts from who has it now and what for (0.13.2), so it reads as an edit.
      setWho(ticket.assignee_id ?? '');
      setWhat(ticket.next_action ?? 'fix');
    }
  }

  async function send(step: Parameters<typeof stepTicket>[2]) {
    setBusy(true);
    setError(null);
    try {
      const next = await stepTicket(supabase, ticket.id, step);
      setForm(null);
      setNotice(stepNotice(step.decision, next, name));
      setNote('');
      onStepped(next);
    } catch (e) {
      setError(e instanceof ApiError ? e.message : 'Could not save that.');
    } finally {
      setBusy(false);
    }
  }

  function submit(e: FormEvent) {
    e.preventDefault();
    const comment = note.trim() || undefined;
    if (form === 'handoff') {
      if (!who) return setError('Pick who it goes to.');
      void send({ decision: 'handoff', assignee_id: who, next_action: what, comment });
    } else if (form === 'changes') {
      if (!comment) return setError('Say in a few words what still needs changing.');
      void send({ decision: 'changes', comment });
    } else if (form === 'done') {
      void send({ decision: 'done', comment });
    }
  }

  // "decide" means: hand it on or close it, so no Done for it. Same for finished work that came back
  // to you to review (you set the step yourself): you close it or reassign it.
  const backToMe = action === 'review' && Boolean(ticket.step_by) && ticket.step_by === ticket.assignee_id;
  const showDone = can.includes('done') && action !== 'decide' && !backToMe;
  const clientStep = !isMember;
  const choices = ticket.visibility === 'members' ? handoffChoices.filter((p) => p.role === 'member') : handoffChoices;

  let line;
  if (handoffs && closed) {
    line = <p className="next-line">Closed. Nothing left to do.</p>;
  } else if (owner) {
    // 0.14.2: the task in big bold words, the person as a name tag beside it (no "Assigned to" /
    // "To do" labels: they made the box busy). Was "Ready for action by Mia: fix it".
    line = handoffs ? (
      <p className="next-line next-facts">
        {action && <span className="next-what">{actionText(action)}</span>}
        <PersonTag name={owner} className="next-who" />
      </p>
    ) : (
      <p className="next-line">
        <strong>{owner}</strong> {owner === 'You' ? 'have' : 'has'} this
      </p>
    );
  } else {
    line = <p className="next-line muted">{isMember ? (handoffs ? 'Nobody has this yet. Assign it to someone.' : 'Nobody has this yet. Pick who does it.') : 'Waiting for the team to pick it up.'}</p>;
  }

  return (
    <section className={`next-step${handoffs && !closed ? ' next-open' : ''}`} aria-label="Next step">
      <div className="next-main">
        <div className="next-text">
          {handoffs && <p className="next-eyebrow">Next step</p>}
          {line}
        </div>
      </div>

      {!handoffs && isMember && (
        <div className="next-pick">
          <label>
            <span>Who does it</span>
            <select value={ticket.assignee_id ?? ''} onChange={(e) => onSave({ assignee_id: e.target.value || null })}>
              <option value="">Nobody</option>
              {members.map((p) => (
                <option key={p.user_id} value={p.user_id}>
                  {p.display_name}
                </option>
              ))}
            </select>
          </label>
        </div>
      )}

      {handoffs && form === null && (showDone || can.includes('handoff') || can.includes('close')) && (
        <div className="next-buttons">
          {showDone && clientStep && (
            <>
              <button type="button" className="btn btn-primary btn-big" disabled={busy} onClick={() => void send({ decision: 'done' })}>
                Looks good ✓
              </button>
              {can.includes('changes') && (
                <button type="button" className="btn btn-big-secondary" disabled={busy} onClick={() => open('changes')}>
                  Needs changes…
                </button>
              )}
            </>
          )}
          {showDone && !clientStep && (
            <>
              <button type="button" className="btn btn-primary btn-big" disabled={busy} onClick={() => open('done')}>
                {doneLabel}
              </button>
            </>
          )}
          {can.includes('handoff') && (
            <button type="button" className={`btn ${showDone ? 'btn-big-secondary' : 'btn-primary btn-big'}`} disabled={busy} onClick={() => open('handoff')}>
              {closed ? 'Reopen and assign…' : owner ? 'Reassign…' : 'Assign…'}
            </button>
          )}
          {/* One click closes it, no "are you sure" (owner, 2026-12-02); Reopen and assign undoes it. */}
          {can.includes('close') && (
            <button type="button" className="btn-link next-close" disabled={busy} onClick={() => { setNotice(null); void send({ decision: 'close' }); }}>
              Close ticket
            </button>
          )}
        </div>
      )}

      {handoffs && form !== null && (
        <form className="next-form" onSubmit={submit}>
          {form === 'handoff' && (
            <div className="next-pick">
              <label>
                <span>Assign to</span>
                <select value={who} onChange={(e) => setWho(e.target.value)} autoFocus>
                  <option value="">Pick someone…</option>
                  {choices.map((p) => (
                    <option key={p.user_id} value={p.user_id}>
                      {p.user_id === myId ? `${p.display_name} (you)` : p.display_name}
                      {p.role === 'client' ? ' (client)' : ''}
                    </option>
                  ))}
                </select>
              </label>
              <label>
                <span>To do</span>
                <select value={what} onChange={(e) => setWhat(e.target.value as NextAction)}>
                  {nextActionChoices(ticket.next_action).map((a) => (
                    <option key={a} value={a}>
                      {actionText(a)}
                    </option>
                  ))}
                </select>
              </label>
            </div>
          )}
          <label className="next-note">
            <span>{form === 'changes' ? 'What still needs changing?' : 'Note (optional)'}</span>
            <textarea rows={2} maxLength={5000} autoFocus={form !== 'handoff'} value={note} onChange={(e) => setNote(e.target.value)} />
          </label>
          <div className="row">
            <button type="submit" className="btn btn-primary" disabled={busy}>
              {busy ? 'Saving…' : form === 'handoff' ? 'Assign' : form === 'changes' ? 'Needs changes' : doneLabel}
            </button>
            <button type="button" className="btn" disabled={busy} onClick={() => open(null)}>
              Cancel
            </button>
            {/* 0.13.6: take it off them, so nobody has it (the server checks it is the team). */}
            {form === 'handoff' && owner && !closed && (
              <button
                type="button"
                className="btn-link next-remove"
                disabled={busy}
                onClick={() => {
                  setForm(null);
                  onSave({ assignee_id: null, next_action: null });
                }}
              >
                Remove {owner === 'You' ? 'you' : owner}
              </button>
            )}
          </div>
        </form>
      )}

      {notice && !error && (
        <p className="next-notice" role="status">
          {notice}
        </p>
      )}

      {error && (
        <p className="state-error" role="alert">
          {error}
        </p>
      )}
    </section>
  );
}

/** "fix it" -> "Fix it", for the Next step box and the step cards in the comments. */


/** A person as a small name tag with their initial, so "who" never looks like "what to do". */
export function PersonTag({ name, className = "" }: { name: string; className?: string }) {
  return (
    <span className={`person-tag ${className}`.trim()} data-initial={name.trim().charAt(0).toUpperCase()} title={name === "You" ? "Assigned to you" : `Assigned to ${name}`}>
      {name}
    </span>
  );
}

/** What to say after a step (0.14.3): where the ticket went, e.g. "Sent to Olive: Decide." */
export function stepNotice(decision: string, next: Ticket, name: (id: string | null | undefined) => string | null): string | null {
  if (decision === 'close') return 'Closed.';
  const who = name(next.assignee_id);
  if (!who) return decision === 'handoff' ? null : 'Done. Nobody has it now.';
  const what = next.next_action ? `: ${actionText(next.next_action)}` : '';
  if (decision === 'handoff') return null; // The box already shows who has it now.
  return who === 'You' ? `Back to you${what}.` : `Sent to ${who}${what}.`;
}
