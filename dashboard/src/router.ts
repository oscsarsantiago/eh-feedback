import { useSyncExternalStore } from 'react';
import { isWp } from './edition';

// A tiny router (3 kinds of page, so no library needed).
//   /                          workspace + project picker
//   /p/<project>               the board
//   /p/<project>/t/<ticket>    the board with a ticket open
//   /t/ACME-142                share link (looked up with the normal permission rules)
//   /invite#<token>            accept an invite (works before signing in)
// WordPress build only (the address is the part after "#"; a site has one board):
//   /t/142                     the board with ticket #142 open (looked up with the normal rules)

export type Route =
  | { name: 'home' }
  | { name: 'board'; projectId: string; ticketId: string | null }
  | { name: 'share'; code: string }
  | { name: 'ticket'; number: number }
  | { name: 'invite' }
  | { name: 'notfound' };

const ID = '[0-9a-fA-F-]{36}';

export function parseRoute(path: string): Route {
  if (path === '/' || path === '') return { name: 'home' };
  const m = new RegExp(`^/p/(${ID})(?:/t/(${ID}))?/?$`).exec(path);
  if (m && m[1]) return { name: 'board', projectId: m[1], ticketId: m[2] ?? null };
  const n = isWp ? /^\/t\/([1-9][0-9]{0,9})\/?$/.exec(path) : null;
  if (n && n[1]) return { name: 'ticket', number: Number(n[1]) };
  const s = /^\/t\/([A-Za-z][A-Za-z0-9]{1,7}-[0-9]{1,9})\/?$/.exec(path);
  if (s && s[1]) return { name: 'share', code: s[1].toUpperCase() };
  if (path === '/invite' || path === '/invite/') return { name: 'invite' };
  return { name: 'notfound' };
}

export function sharePath(prefix: string, number: number): string {
  return `/t/${prefix}-${number}`;
}

export function boardPath(projectId: string, ticketId?: string | null): string {
  return ticketId ? `/p/${projectId}/t/${ticketId}` : `/p/${projectId}`;
}

// WordPress build: ticket numbers we already know the ID of, so opening #/t/142 from the board
// needs no lookup. Filled by ticketPath() and by App-wp after a lookup.
const knownTickets = new Map<number, string>();

export function rememberTicket(number: number, id: string): void {
  if (Number.isSafeInteger(number) && number > 0 && id) knownTickets.set(number, id);
}

export function knownTicketId(number: number): string | null {
  return knownTickets.get(number) ?? null;
}

/** Where a ticket opens: WordPress build #/t/142 (the number people see), else /p/<project>/t/<id>. */
export function ticketPath(projectId: string, id: string, number?: number | null): string {
  if (isWp && number && Number.isSafeInteger(number) && number > 0) {
    rememberTicket(number, id);
    return `/t/${number}`;
  }
  return boardPath(projectId, id);
}

const listeners = new Set<() => void>();
const notify = () => listeners.forEach((l) => l());
window.addEventListener('popstate', notify);
window.addEventListener('hashchange', notify);

// WordPress build: the board lives on a page of the site (the shortcode) or in wp-admin, where the
// address belongs to WordPress. So our "path" is the part after "#": #/p/<project>/t/<ticket>?view=list
function hashParts(): { path: string; search: string } {
  const h = window.location.hash.replace(/^#/, '');
  const q = h.indexOf('?');
  return { path: (q < 0 ? h : h.slice(0, q)) || '/', search: q < 0 ? '' : h.slice(q) };
}

function currentPath(): string {
  return isWp ? hashParts().path : window.location.pathname;
}

function currentSearch(): string {
  return isWp ? hashParts().search : window.location.search;
}

/** The address bar text for a path (+ query) of ours. */
function urlFor(path: string): string {
  return isWp ? `${window.location.pathname}${window.location.search}#${path}` : path;
}

/** path may carry a query string (the board keeps its filters there). */
export function navigate(path: string, replace = false): void {
  if (path === currentPath() + currentSearch()) return;
  if (replace) window.history.replaceState(null, '', urlFor(path));
  else window.history.pushState(null, '', urlFor(path));
  notify();
}

function subscribe(cb: () => void) {
  listeners.add(cb);
  return () => listeners.delete(cb);
}

export function usePath(): string {
  return useSyncExternalStore(subscribe, currentPath);
}

/** The query string (the board's filters). Changes when you navigate or press back. */
export function useSearch(): string {
  return useSyncExternalStore(subscribe, currentSearch);
}

/** Same page, new query string (filters). Replaces the history entry so back does not step through every filter click. */
export function setSearch(search: string): void {
  const path = currentPath();
  if (path + search === path + currentSearch()) return;
  window.history.replaceState(null, '', urlFor(path + search));
  notify();
}
