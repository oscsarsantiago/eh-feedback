import { useCallback, useEffect, useState, type FormEvent } from 'react';
import { ApiError, createInvite, createProject, listClientProjects, listMyWorkspaceRoles, listProjects, listWorkspaces } from '../api';
import { useAuth } from '../auth';
import { config } from '../config';
import { boardPath, navigate } from '../router';
import { supabase } from '../supabase';
import type { Project, Workspace } from '../types';
import { Empty, ErrorBox, Loading } from './States';

function parseDomains(text: string): string[] {
  return text
    .split(/[\s,]+/)
    .map((d) => d.trim().toLowerCase())
    .filter(Boolean);
}

function ProjectList({ projects }: { projects: Project[] }) {
  return (
    <ul className="cards">
      {projects.map((p) => (
        <li key={p.id}>
          <a
            className="project-card"
            href={boardPath(p.id)}
            onClick={(e) => {
              e.preventDefault();
              navigate(boardPath(p.id));
            }}
          >
            <strong>{p.name}</strong>
            <span className="muted small">
              {p.ticket_prefix} · {p.allowed_domains.join(', ') || 'no domains yet'}
            </span>
          </a>
        </li>
      ))}
    </ul>
  );
}

export function Home() {
  const { session } = useAuth();
  const userId = session?.user.id ?? '';
  const [clientProjects, setClientProjects] = useState<Project[]>([]);
  const [wsRoles, setWsRoles] = useState<Record<string, string>>({});
  const [workspaces, setWorkspaces] = useState<Workspace[] | null>(null);
  const [workspaceId, setWorkspaceId] = useState<string | null>(null);
  const [projects, setProjects] = useState<Project[] | null>(null);
  const [error, setError] = useState<string | null>(null);

  const loadWorkspaces = useCallback(() => {
    setError(null);
    Promise.all([listWorkspaces(supabase), listClientProjects(supabase, userId), listMyWorkspaceRoles(supabase, userId)])
      .then(([w, cp, roles]) => {
        setClientProjects(cp);
        setWsRoles(roles);
        setWorkspaces(w);
        setWorkspaceId((cur) => cur ?? w[0]?.id ?? null);
      })
      .catch((e: Error) => setError(e.message));
  }, [userId]);
  useEffect(loadWorkspaces, [loadWorkspaces]);

  const loadProjects = useCallback((id: string) => {
    setProjects(null);
    listProjects(supabase, id)
      .then(setProjects)
      .catch((e: Error) => setError(e.message));
  }, []);
  useEffect(() => {
    if (workspaceId) loadProjects(workspaceId);
  }, [workspaceId, loadProjects]);

  if (error) return <ErrorBox message={error} onRetry={loadWorkspaces} />;
  if (!workspaces) return <Loading what="Loading your workspaces" />;
  const shared = clientProjects.length > 0 && (
    <>
      <h2>Projects shared with you</h2>
      <ProjectList projects={clientProjects} />
    </>
  );
  if (workspaces.length === 0)
    return shared ? (
      <div className="page">{shared}</div>
    ) : (
      <Empty title="Nothing here yet">
        This account has no projects yet. Ask the team you work with to send you an invite, then open the link in the email.
      </Empty>
    );

  return (
    <div className="page">
      <h1>Projects</h1>
      {workspaces.length > 1 && (
        <div className="stack">
          <label htmlFor="ws">Workspace</label>
          <select id="ws" value={workspaceId ?? ''} onChange={(e) => setWorkspaceId(e.target.value)}>
            {workspaces.map((w) => (
              <option key={w.id} value={w.id}>
                {w.name}
              </option>
            ))}
          </select>
        </div>
      )}
      {workspaces.length === 1 && <p className="muted">Workspace: {workspaces[0]?.name}</p>}

      {!projects ? (
        <Loading what="Loading projects" />
      ) : projects.length === 0 ? (
        <Empty title="No projects yet">Create your first project below, then add its code snippet to the website.</Empty>
      ) : (
        <ProjectList projects={projects} />
      )}

      {workspaceId && (
        <NewProject
          workspaceId={workspaceId}
          onCreated={(p) => {
            navigate(boardPath(p.id));
          }}
        />
      )}
      {workspaceId && wsRoles[workspaceId] === 'owner' && <InviteMember workspaceId={workspaceId} />}
      {shared}
    </div>
  );
}

function NewProject({ workspaceId, onCreated }: { workspaceId: string; onCreated: (p: Project) => void }) {
  const [name, setName] = useState('');
  const [prefix, setPrefix] = useState('');
  const [domains, setDomains] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  async function submit(e: FormEvent) {
    e.preventDefault();
    setBusy(true);
    setError(null);
    try {
      const code = (prefix || name.replace(/[^A-Za-z0-9]/g, '').slice(0, 4) || 'PRJ').toUpperCase();
      const p = await createProject(supabase, {
        workspace_id: workspaceId,
        name: name.trim(),
        ticket_prefix: code,
        allowed_domains: parseDomains(domains),
      });
      onCreated(p);
    } catch (err) {
      setError((err as Error).message);
      setBusy(false);
    }
  }

  return (
    <details className="panel">
      <summary>New project</summary>
      <form onSubmit={submit} className="stack">
        <label htmlFor="np-name">Project name</label>
        <input id="np-name" required maxLength={120} value={name} onChange={(e) => setName(e.target.value)} />
        <label htmlFor="np-prefix">Short code for ticket numbers (optional, e.g. ACME)</label>
        <input id="np-prefix" maxLength={8} value={prefix} onChange={(e) => setPrefix(e.target.value)} />
        <label htmlFor="np-domains">Website addresses allowed to send feedback (one per line, e.g. example.com)</label>
        <textarea id="np-domains" rows={3} value={domains} onChange={(e) => setDomains(e.target.value)} />
        <button type="submit" className="btn btn-primary" disabled={busy || !name.trim()}>
          {busy ? 'Creating…' : 'Create project'}
        </button>
        {error && (
          <p className="state-error" role="alert">
            {error}
          </p>
        )}
      </form>
    </details>
  );
}

/** Owners only (the database refuses everyone else): invite a team member to the workspace. */
function InviteMember({ workspaceId }: { workspaceId: string }) {
  const { session } = useAuth();
  const [email, setEmail] = useState('');
  const [busy, setBusy] = useState(false);
  const [result, setResult] = useState<{ link: string; emailed: boolean } | null>(null);
  const [error, setError] = useState<string | null>(null);

  async function submit(e: FormEvent) {
    e.preventDefault();
    if (!session) return;
    setBusy(true);
    setError(null);
    setResult(null);
    try {
      setResult(await createInvite(config.apiUrl, session.access_token, { email: email.trim(), workspace_id: workspaceId }));
      setEmail('');
    } catch (err) {
      setError(err instanceof ApiError ? err.message : 'Could not create the invite.');
    } finally {
      setBusy(false);
    }
  }

  return (
    <details className="panel">
      <summary>Invite a team member</summary>
      <form onSubmit={submit} className="stack">
        <label htmlFor="im-email">Their email</label>
        <input id="im-email" type="email" required maxLength={320} value={email} onChange={(e) => setEmail(e.target.value)} />
        <p className="muted small">Team members see every project and ticket in this workspace.</p>
        <button type="submit" className="btn btn-primary" disabled={busy || !email.trim()}>
          Send invite
        </button>
      </form>
      {result && (
        <p role="status">
          {result.emailed ? 'Invite emailed. ' : 'Email is not set up yet: send them this link yourself. '}
          <input aria-label="Invite link" readOnly value={result.link} onFocus={(e) => e.target.select()} />
        </p>
      )}
      {error && (
        <p className="state-error" role="alert">
          {error}
        </p>
      )}
    </details>
  );
}
