import type { ReactNode } from 'react';
import { wp } from './config-wp';

// WordPress build: the login is WordPress' own. Whoever sees the board is already logged in; the
// "session" only carries who they are and the REST nonce (which the screenshot picture needs).
type WpSession = { user: { id: string; email: string }; access_token: string };
type AuthState = { session: WpSession | null; loading: boolean };

export function AuthProvider({ children }: { children: ReactNode }) {
  return <>{children}</>;
}

export function useAuth(): AuthState {
  if (!wp.user.id) return { session: null, loading: false };
  return { session: { user: { id: wp.user.id, email: wp.user.name }, access_token: wp.nonce }, loading: false };
}
