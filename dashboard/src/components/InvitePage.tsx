import { useEffect, useState, type FormEvent } from 'react';
import { ApiError, acceptInvite, startInvite } from '../api';
import { useAuth } from '../auth';
import { config } from '../config';
import { boardPath, navigate } from '../router';
import { supabase } from '../supabase';
import { Empty, Loading } from './States';

// The invite link is /invite#<token>. The token is kept in this browser while the person signs
// in (the magic link comes back to /invite), then used once and forgotten.
const KEY = 'eh-invite-token';
const TOKEN_RE = /^[0-9a-f]{64}$/;

export function takeInviteToken(): string | null {
  const fromHash = window.location.hash.replace(/^#/, '');
  try {
    if (TOKEN_RE.test(fromHash)) {
      window.localStorage.setItem(KEY, fromHash);
      window.history.replaceState(null, '', '/invite'); // drop the token from the address bar
      return fromHash;
    }
    const saved = window.localStorage.getItem(KEY);
    return saved && TOKEN_RE.test(saved) ? saved : null;
  } catch {
    return TOKEN_RE.test(fromHash) ? fromHash : null; // storage blocked: works if signed in already
  }
}

function forgetInviteToken() {
  try {
    window.localStorage.removeItem(KEY);
  } catch {
    /* nothing stored */
  }
}

const INVALID = 'This invite link has already been used, has expired or was cancelled. Ask for a new one.';

export function InvitePage() {
  const { session } = useAuth();
  const [token] = useState(takeInviteToken);
  if (!token) return <Empty title="Invite not found">{INVALID}</Empty>;
  return session ? <AcceptInvite token={token} /> : <SignInForInvite token={token} />;
}

function SignInForInvite({ token }: { token: string }) {
  const [email, setEmail] = useState<string | null | undefined>(undefined);
  const [phase, setPhase] = useState<'idle' | 'sending' | 'sent' | 'error'>('idle');
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    startInvite(config.apiUrl, token)
      .then(setEmail)
      .catch((e: Error) => setError(e.message));
  }, [token]);

  async function send() {
    if (!email) return;
    setPhase('sending');
    const { error: err } = await supabase.auth.signInWithOtp({
      email,
      options: { shouldCreateUser: false, emailRedirectTo: `${window.location.origin}/invite` },
    });
    setPhase(err ? 'error' : 'sent');
  }

  if (error) return <Empty title="Something went wrong">{error}</Empty>;
  if (email === undefined) return <Loading what="Checking your invite" />;
  if (email === null) {
    forgetInviteToken();
    return <Empty title="Invite not valid">{INVALID}</Empty>;
  }
  return (
    <main className="login">
      <h1>You’re invited</h1>
      {phase === 'sent' ? (
        <p role="status">
          A sign-in link is on its way to <strong>{email}</strong>. Open it in <strong>this same browser</strong> to finish.
        </p>
      ) : (
        <div className="stack">
          <p>
            This invite is for <strong>{email}</strong>. We’ll email you a sign-in link (no password needed).
          </p>
          <button type="button" className="btn btn-primary" disabled={phase === 'sending'} onClick={() => void send()}>
            {phase === 'sending' ? 'Sending…' : 'Email me a sign-in link'}
          </button>
          {phase === 'error' && (
            <p className="state-error" role="alert">
              Could not send the link. Wait a minute and try again.
            </p>
          )}
        </div>
      )}
    </main>
  );
}

function AcceptInvite({ token }: { token: string }) {
  const [name, setName] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  async function submit(e: FormEvent) {
    e.preventDefault();
    setBusy(true);
    setError(null);
    try {
      const res = await acceptInvite(supabase, token, name.trim());
      forgetInviteToken();
      navigate(res.project_id ? boardPath(res.project_id) : '/', true);
    } catch (err) {
      setError(err instanceof ApiError ? err.message : 'Could not accept the invite.');
      setBusy(false);
    }
  }

  return (
    <div className="page">
      <h1>Accept your invite</h1>
      <form onSubmit={submit} className="stack">
        <label htmlFor="inv-name">Your name, as others on the project will see it (optional)</label>
        <input id="inv-name" maxLength={80} value={name} onChange={(e) => setName(e.target.value)} />
        <button type="submit" className="btn btn-primary" disabled={busy}>
          {busy ? 'Joining…' : 'Accept invite'}
        </button>
        {error && (
          <p className="state-error" role="alert">
            {error}
          </p>
        )}
      </form>
    </div>
  );
}
