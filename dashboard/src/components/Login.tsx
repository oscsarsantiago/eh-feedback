import { useState, type FormEvent } from 'react';
import { supabase } from '../supabase';

function returnPath(): string {
  const p = window.location.pathname;
  return /^\/(t|p)\/[A-Za-z0-9-]+(\/t\/[A-Za-z0-9-]+)?\/?$/.test(p) ? p : '/';
}

export function Login() {
  const [email, setEmail] = useState('');
  const [phase, setPhase] = useState<'idle' | 'sending' | 'sent' | 'error'>('idle');

  async function submit(e: FormEvent) {
    e.preventDefault();
    const address = email.trim();
    if (!address) return;
    setPhase('sending');
    // shouldCreateUser: false = strangers cannot sign themselves up. A member must be added first.
    const { error } = await supabase.auth.signInWithOtp({
      email: address,
      // Come back to the same page (e.g. a /t/ACME-142 share link). Only same-site paths.
      options: { shouldCreateUser: false, emailRedirectTo: window.location.origin + returnPath() },
    });
    // Same answer whether or not the address has an account (don't reveal who is a member).
    // Only real failures (network, rate limit) show an error.
    if (error && (error.status === 429 || error.status === undefined || error.status >= 500)) setPhase('error');
    else setPhase('sent');
  }

  return (
    <main className="login">
      <h1>Eh? Feedback</h1>
      <p className="muted">Got a problem? Just say Eh?</p>
      {phase === 'sent' ? (
        <div className="state" role="status">
          <p className="state-title">Check your email</p>
          <p>
            If <strong>{email.trim()}</strong> has an account, a sign-in link is on its way. It works once and expires
            in 10 minutes. Open it in <strong>this same browser</strong>.
          </p>
          <button type="button" className="btn" onClick={() => setPhase('idle')}>
            Use a different email
          </button>
        </div>
      ) : (
        <form onSubmit={submit} className="stack">
          <label htmlFor="email">Your email</label>
          <input
            id="email"
            type="email"
            autoComplete="email"
            required
            value={email}
            onChange={(e) => setEmail(e.target.value)}
            placeholder="you@example.com"
          />
          <button type="submit" className="btn btn-primary" disabled={phase === 'sending'}>
            {phase === 'sending' ? 'Sending…' : 'Email me a sign-in link'}
          </button>
          {phase === 'error' && (
            <p className="state-error" role="alert">
              Could not send the link. Wait a minute and try again.
            </p>
          )}
          <p className="muted small">No password needed.</p>
        </form>
      )}
    </main>
  );
}
