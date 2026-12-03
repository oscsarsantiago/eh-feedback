import { useCallback, useEffect, useRef, useState } from 'react';
import { countUnreadNotifications, listNotifications, listPeople, markNotificationsRead } from '../api';
import { describeNotification } from '../activity';
import { formatDate } from '../format';
import { navigate, ticketPath } from '../router';
import { supabase } from '../supabase';
import type { Notification } from '../types';

const REFRESH_MS = 60_000;

/** The bell in the top bar: unread count, the latest notifications, mark read. In-app only (email comes later). */
export function NotificationBell() {
  const [open, setOpen] = useState(false);
  const [unread, setUnread] = useState(0);
  const [items, setItems] = useState<Notification[] | null>(null);
  const [names, setNames] = useState<Record<string, string>>({});
  const [error, setError] = useState<string | null>(null);
  const box = useRef<HTMLDivElement>(null);

  const refreshCount = useCallback(() => {
    countUnreadNotifications(supabase)
      .then(setUnread)
      .catch(() => undefined); // the bell is a nicety: stay quiet when offline
  }, []);

  useEffect(() => {
    refreshCount();
    // Not while the tab is hidden; coming back (focus) refreshes it at once.
    const t = window.setInterval(() => document.visibilityState === 'visible' && refreshCount(), REFRESH_MS);
    window.addEventListener('focus', refreshCount);
    return () => {
      window.clearInterval(t);
      window.removeEventListener('focus', refreshCount);
    };
  }, [refreshCount]);

  const loadList = useCallback(async () => {
    setError(null);
    try {
      const list = await listNotifications(supabase);
      setItems(list);
      // Names of the people in the projects these are about (the database decides which names you may see).
      const projects = [...new Set(list.map((n) => n.ticket?.project_id).filter((p): p is string => Boolean(p)))];
      const people = (await Promise.all(projects.map((p) => listPeople(supabase, p).catch(() => [])))).flat();
      setNames(Object.fromEntries(people.map((p) => [p.user_id, p.display_name])));
    } catch (e) {
      setError((e as Error).message);
    }
  }, []);

  useEffect(() => {
    if (open) void loadList();
  }, [open, loadList]);

  useEffect(() => {
    if (!open) return;
    const onKey = (e: KeyboardEvent) => {
      if (e.key === 'Escape') setOpen(false);
    };
    const onClick = (e: MouseEvent) => {
      if (box.current && !box.current.contains(e.target as Node)) setOpen(false);
    };
    window.addEventListener('keydown', onKey);
    window.addEventListener('mousedown', onClick);
    return () => {
      window.removeEventListener('keydown', onKey);
      window.removeEventListener('mousedown', onClick);
    };
  }, [open]);

  async function openNotification(n: Notification) {
    setOpen(false);
    if (!n.read_at) {
      setUnread((c) => Math.max(0, c - 1));
      markNotificationsRead(supabase, n.id).catch(() => undefined);
    }
    if (n.ticket?.project_id && n.ticket_id) navigate(ticketPath(n.ticket.project_id, n.ticket_id, n.ticket.number));
  }

  async function readAll() {
    try {
      await markNotificationsRead(supabase);
      setUnread(0);
      setItems((cur) => cur?.map((n) => ({ ...n, read_at: n.read_at ?? new Date().toISOString() })) ?? null);
    } catch (e) {
      setError((e as Error).message);
    }
  }

  return (
    <div className="bell" ref={box}>
      <button
        type="button"
        className="btn btn-small"
        aria-expanded={open}
        aria-haspopup="true"
        aria-label={unread > 0 ? `Notifications, ${unread} unread` : 'Notifications, none unread'}
        onClick={() => setOpen((o) => !o)}
      >
        🔔{unread > 0 && <span className="badge">{unread > 99 ? '99+' : unread}</span>}
      </button>
      {open && (
        <div className="bell-panel" role="region" aria-label="Notifications">
          <div className="row bell-head">
            <strong>Notifications</strong>
            <button type="button" className="btn btn-small" disabled={unread === 0} onClick={() => void readAll()}>
              Mark all read
            </button>
          </div>
          {error && (
            <p className="state-error" role="alert">
              {error}
            </p>
          )}
          {!items && !error && <p className="muted small">Loading…</p>}
          {items && items.length === 0 && <p className="muted small">Nothing yet. You will see it here when someone assigns you a ticket, asks for your review or mentions you.</p>}
          <ul className="bell-list">
            {items?.map((n) => (
              <li key={n.id}>
                <button type="button" className={n.read_at ? 'bell-item' : 'bell-item bell-unread'} onClick={() => void openNotification(n)}>
                  {/* Plain text: the ticket title and names come from other people. */}
                  <span>{describeNotification(n, names)}</span>
                  {n.ticket?.title && <span className="muted small bell-title">{n.ticket.title}</span>}
                  <span className="muted small">{formatDate(n.created_at)}</span>
                </button>
              </li>
            ))}
          </ul>
        </div>
      )}
    </div>
  );
}
