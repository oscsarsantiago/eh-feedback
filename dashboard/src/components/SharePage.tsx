import { useEffect, useState } from 'react';
import { findTicketsByCode, type CodeMatch } from '../api';
import { boardPath, navigate } from '../router';
import { supabase } from '../supabase';
import { Empty, ErrorBox, Loading } from './States';

/**
 * /t/ACME-142. The lookup runs with your own permissions, so a ticket you may not see and a
 * ticket that doesn't exist give the same neutral "not found" (nothing is revealed).
 */
export function SharePage({ code }: { code: string }) {
  const [matches, setMatches] = useState<CodeMatch[] | null>(null);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    let alive = true;
    findTicketsByCode(supabase, code)
      .then((m) => {
        if (!alive) return;
        if (m.length === 1 && m[0]) navigate(boardPath(m[0].project_id, m[0].ticket_id), true);
        else setMatches(m);
      })
      .catch((e: Error) => alive && setError(e.message));
    return () => {
      alive = false;
    };
  }, [code]);

  if (error) return <ErrorBox message={error} onRetry={() => window.location.reload()} />;
  if (!matches) return <Loading what="Opening the link" />;
  if (matches.length === 0) {
    return (
      <Empty title="Not found">
        There is nothing at this link that you can open. Check that you are signed in with the right email.
      </Empty>
    );
  }
  return (
    <div className="page">
      <h1>{code}</h1>
      <p>More than one project uses this code. Which one did you mean?</p>
      <ul className="cards">
        {matches.map((m) => (
          <li key={m.ticket_id}>
            <a
              className="project-card"
              href={boardPath(m.project_id, m.ticket_id)}
              onClick={(e) => {
                e.preventDefault();
                navigate(boardPath(m.project_id, m.ticket_id));
              }}
            >
              <strong>{m.project_name}</strong>
            </a>
          </li>
        ))}
      </ul>
    </div>
  );
}
