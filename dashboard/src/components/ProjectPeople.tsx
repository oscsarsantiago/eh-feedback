import { useCallback, useEffect, useState, type FormEvent } from 'react';
import { ApiError, createInvite, listInvites, removeClient, revokeInvite, updateProjectSettings } from '../api';
import { useAuth } from '../auth';
import { config } from '../config';
import { formatDate } from '../format';
import { supabase } from '../supabase';
import { VISIBILITY_WORDS, type Invite, type Person, type Project } from '../types';

type Props = {
  project: Project;
  people: Person[];
  onProjectChanged: (p: Project) => void;
  onPeopleChanged: () => void;
};

/** Members only: who the clients are, invites, and what clients can see. */
export function ProjectPeople({ project, people, onProjectChanged, onPeopleChanged }: Props) {
  const { session } = useAuth();
  const [invites, setInvites] = useState<Invite[]>([]);
  const [email, setEmail] = useState('');
  const [busy, setBusy] = useState(false);
  const [message, setMessage] = useState<string | null>(null);
  const [link, setLink] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const clients = people.filter((p) => p.role === 'client');

  const loadInvites = useCallback(() => {
    listInvites(supabase, project.id)
      .then(setInvites)
      .catch(() => setInvites([]));
  }, [project.id]);
  useEffect(loadInvites, [loadInvites]);

  async function run(action: () => Promise<void>) {
    setBusy(true);
    setError(null);
    setMessage(null);
    try {
      await action();
    } catch (e) {
      setError(e instanceof ApiError ? e.message : 'Something went wrong.');
    } finally {
      setBusy(false);
    }
  }

  function invite(e: FormEvent) {
    e.preventDefault();
    const address = email.trim();
    if (!address || !session) return;
    void run(async () => {
      const res = await createInvite(config.apiUrl, session.access_token, { email: address, project_id: project.id });
      setEmail('');
      setLink(res.link);
      setMessage(
        res.emailed
          ? `Invite emailed to ${address}. You can also send them the link below.`
          : `Email is not set up yet, so send ${address} this link yourself. It works once, for that email only, for 7 days.`,
      );
      loadInvites();
    });
  }

  return (
    <details className="panel">
      <summary>Clients and settings</summary>

      <div className="stack">
        <label htmlFor="client-vis">What clients see on this project</label>
        <select
          id="client-vis"
          value={project.client_visibility}
          disabled={busy}
          onChange={(e) => {
            const v = e.target.value as Project['client_visibility'];
            void run(async () => {
              await updateProjectSettings(supabase, project.id, { client_visibility: v });
              onProjectChanged({ ...project, client_visibility: v });
            });
          }}
        >
          <option value="own">Only their own feedback</option>
          <option value="all_clients">Feedback from all clients on this project</option>
        </select>
        <p className="muted small">Tickets and comments marked “{VISIBILITY_WORDS.members}” are never shown to clients either way.</p>
      </div>

      <div className="stack">
        <label htmlFor="archive-days">Tidy up finished tickets</label>
        <select
          id="archive-days"
          value={project.archive_after_days ?? ''}
          disabled={busy}
          onChange={(e) => {
            const v = e.target.value === '' ? null : Number(e.target.value);
            void run(async () => {
              await updateProjectSettings(supabase, project.id, { archive_after_days: v });
              onProjectChanged({ ...project, archive_after_days: v });
            });
          }}
        >
          <option value="">Never move them off the board</option>
          <option value="7">Archive Done tickets after 7 days</option>
          <option value="14">Archive Done tickets after 14 days</option>
          <option value="30">Archive Done tickets after 30 days</option>
          <option value="90">Archive Done tickets after 90 days</option>
        </select>
        <p className="muted small">
          Archived tickets leave the board but can still be searched and brought back. Tickets still waiting for the client’s sign-off are never archived.
        </p>
      </div>

      <h3>Clients</h3>
      {clients.length === 0 ? (
        <p className="muted">No clients yet.</p>
      ) : (
        <ul className="people">
          {clients.map((c) => (
            <li key={c.user_id} className="row">
              <span>
                {c.display_name} <span className="muted small">{c.email}</span>
              </span>
              <button
                type="button"
                className="btn btn-small danger"
                disabled={busy}
                onClick={() =>
                  void run(async () => {
                    await removeClient(supabase, project.id, c.user_id);
                    setMessage(`${c.display_name} no longer has access to this project.`);
                    onPeopleChanged();
                  })
                }
              >
                Remove
              </button>
            </li>
          ))}
        </ul>
      )}

      <form onSubmit={invite} className="stack">
        <label htmlFor="invite-email">Invite a client to this project (by email)</label>
        <input id="invite-email" type="email" required maxLength={320} value={email} onChange={(e) => setEmail(e.target.value)} />
        <button type="submit" className="btn btn-primary" disabled={busy || !email.trim()}>
          Send invite
        </button>
      </form>
      {message && <p role="status">{message}</p>}
      {link && (
        <p>
          <label htmlFor="invite-link" className="small">
            Invite link
          </label>
          <input id="invite-link" readOnly value={link} onFocus={(e) => e.target.select()} />
        </p>
      )}
      {error && (
        <p className="state-error" role="alert">
          {error}
        </p>
      )}

      {invites.length > 0 && (
        <>
          <h3>Waiting to be accepted</h3>
          <ul className="people">
            {invites.map((i) => (
              <li key={i.id} className="row">
                <span>
                  {i.email} <span className="muted small">· expires {formatDate(i.expires_at)}</span>
                </span>
                <button
                  type="button"
                  className="btn btn-small"
                  disabled={busy}
                  onClick={() =>
                    void run(async () => {
                      await revokeInvite(supabase, i.id);
                      loadInvites();
                    })
                  }
                >
                  Cancel invite
                </button>
              </li>
            ))}
          </ul>
        </>
      )}
    </details>
  );
}
