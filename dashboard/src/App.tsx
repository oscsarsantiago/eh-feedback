import { AuthProvider, useAuth } from './auth';
import { BoardPage } from './components/BoardPage';
import { Home } from './components/Home';
import { InvitePage } from './components/InvitePage';
import { SharePage } from './components/SharePage';
import { Login } from './components/Login';
import { NotificationBell } from './components/NotificationBell';
import { Empty, Loading } from './components/States';
import { configProblem } from './config';
import { navigate, parseRoute, usePath } from './router';
import { supabase } from './supabase';

function Shell() {
  const { session, loading } = useAuth();
  const route = parseRoute(usePath());

  if (loading) return <Loading />;
  if (!session && route.name === 'invite') return <InvitePage />; // works before signing in
  if (!session) return <Login />; // protected: every page below needs a login

  return (
    <>
      <header className="topbar">
        <a
          href="/"
          className="brand"
          onClick={(e) => {
            e.preventDefault();
            navigate('/');
          }}
        >
          Eh? Feedback
        </a>
        <span className="topbar-user muted small">{session.user.email}</span>
        <NotificationBell />
        <button type="button" className="btn btn-small" onClick={() => void supabase.auth.signOut()}>
          Sign out
        </button>
      </header>
      <main>
        {route.name === 'home' && <Home />}
        {route.name === 'board' && <BoardPage key={route.projectId} projectId={route.projectId} ticketId={route.ticketId} />}
        {route.name === 'share' && <SharePage key={route.code} code={route.code} />}
        {route.name === 'invite' && <InvitePage />}
        {route.name === 'notfound' && (
          <Empty title="Page not found">
            <a
              href="/"
              onClick={(e) => {
                e.preventDefault();
                navigate('/');
              }}
            >
              Go to your projects
            </a>
          </Empty>
        )}
      </main>
    </>
  );
}

export function App() {
  if (configProblem) {
    return (
      <main className="login">
        <h1>Eh? Feedback</h1>
        <p className="state state-error" role="alert">
          {configProblem}
        </p>
      </main>
    );
  }
  return (
    <AuthProvider>
      <Shell />
    </AuthProvider>
  );
}
