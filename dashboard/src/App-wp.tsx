import { useEffect, useState } from 'react';
import { findTicketsByCode, getProject } from './api';
import { BoardPage } from './components/BoardPage';
import { Empty, ErrorBox, Loading } from './components/States';
import { currentConfigProblem, wp } from './config-wp';
import { knownTicketId, navigate, parseRoute, rememberTicket, usePath } from './router';
import { supabase } from './supabase';
import type { Project } from './types';

// The WordPress build's one screen: the board of this site (a site is one project), with a ticket
// open when the address says so. The login is WordPress' own, so there is no login or project picker.
function Shell() {
  const route = parseRoute(usePath());
  const [project, setProject] = useState<Project | null | undefined>(undefined);
  const [error, setError] = useState<string | null>(null);

  const load = () => {
    setError(null);
    getProject(supabase, '')
      .then(setProject)
      .catch((e: Error) => setError(e.message));
  };
  useEffect(load, []);

  // #/t/142: the number people see. Look up which ticket that is (with the normal permission
  // check on the server); numbers opened from the board are already known.
  const number = route.name === 'ticket' ? route.number : null;
  const [lookup, setLookup] = useState<{ number: number; id: string | null } | null>(null);
  useEffect(() => {
    if (number === null || knownTicketId(number)) return;
    let alive = true;
    findTicketsByCode(supabase, String(number))
      .then((m) => {
        const id = m[0]?.ticket_id ?? null;
        if (id) rememberTicket(number, id);
        if (alive) setLookup({ number, id });
      })
      .catch(() => alive && setLookup({ number, id: null }));
    return () => {
      alive = false;
    };
  }, [number]);

  if (error) {
    return (
      <>
        <ErrorBox message={error} onRetry={load} />
        {wp.login && (
          <p className="muted small">
            <a href={wp.login}>Log in again</a>
          </p>
        )}
      </>
    );
  }
  if (project === undefined) return <Loading what="Loading the board" />;
  if (project === null) return <Empty title="Board not found">You may not have access to the feedback board.</Empty>;
  // undefined = still looking it up (the board shows meanwhile), null = not found or not yours.
  const numberId = number === null ? undefined : (knownTicketId(number) ?? (lookup?.number === number ? lookup.id : undefined));
  const missing = number !== null && numberId === null;
  if (route.name === 'notfound' || missing) {
    return (
      <Empty title={missing ? `Ticket #${number} not found` : 'Page not found'}>
        <a
          href="#/"
          onClick={(e) => {
            e.preventDefault();
            navigate('/');
          }}
        >
          Go to the board
        </a>
        {missing && <> It may have been deleted, or you may not have access.</>}
      </Empty>
    );
  }
  // Only the ticket comes from the address: the project is always this site's.
  const ticketId = route.name === 'board' ? route.ticketId : (numberId ?? null);
  return <BoardPage key={project.id} projectId={project.id} ticketId={ticketId} />;
}

export function App() {
  const problem = currentConfigProblem();
  if (problem) {
    return (
      <p className="state state-error" role="alert">
        {problem}
      </p>
    );
  }
  return (
    // 0.11.0: no header here: the board has its own sidebar (logo) and top bar (search, the bell).
    <main className="eh-root">
      <Shell />
    </main>
  );
}
