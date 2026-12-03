import { useMemo, useState } from 'react';
import { pagePath } from '../filters';
import { formatDate, ticketLabel, ticketTitle } from '../format';
import { plainText } from '../richtext';
import type { TicketSummary } from '../types';

/**
 * The archive (0.11.0): finished tickets that left the board. Search inside it; the team can bring
 * a ticket back with "Unarchive" (the server checks again: team only).
 */
export function ArchiveView({
  tickets,
  loading,
  prefix,
  canUnarchive,
  onOpen,
  onUnarchive,
}: {
  tickets: TicketSummary[];
  loading: boolean;
  prefix: string;
  canUnarchive: boolean;
  onOpen: (id: string) => void;
  onUnarchive: (id: string) => Promise<void>;
}) {
  const [q, setQ] = useState('');
  const [busy, setBusy] = useState<string | null>(null);
  const shown = useMemo(() => {
    const needle = q.trim().toLowerCase();
    const list = [...tickets].sort((a, b) => (b.archived_at ?? '').localeCompare(a.archived_at ?? '') || b.number - a.number);
    if (!needle) return list;
    return list.filter((t) =>
      [ticketLabel(prefix, t.number), t.title ?? '', plainText(t.body, t.body_format), t.page_url ?? ''].some((s) => s.toLowerCase().includes(needle)),
    );
  }, [tickets, q, prefix]);

  return (
    <section className="archive" aria-label="Archived tickets">
      <div className="archive-head">
        <h2>Archive</h2>
        <label className="archive-search">
          <span className="sr-only">Search the archive</span>
          <input type="search" placeholder="Search the archive…" value={q} maxLength={200} onChange={(e) => setQ(e.target.value)} />
        </label>
      </div>
      {loading ? (
        <p className="muted">Loading the archive…</p>
      ) : shown.length === 0 ? (
        <p className="muted">{tickets.length === 0 ? 'Nothing is archived yet. Done tickets are archived from the board, or after a while by themselves.' : 'Nothing in the archive matches.'}</p>
      ) : (
        <ul className="archive-list">
          {shown.map((t) => (
            <li key={t.id} className="archive-row">
              <button type="button" className="archive-open" onClick={() => onOpen(t.id)}>
                <span className="mono ticket-id">{ticketLabel(prefix, t.number)}</span>
                {pagePath(t.page_url) && <span className="mono ticket-page">{pagePath(t.page_url)}</span>}
                <span className="archive-title">{ticketTitle(t)}</span>
                {t.archived_at && <span className="muted small">Archived {formatDate(t.archived_at)}</span>}
              </button>
              {canUnarchive && (
                <button
                  type="button"
                  className="btn btn-small"
                  disabled={busy !== null}
                  aria-label={`Unarchive ${ticketLabel(prefix, t.number)}`}
                  onClick={() => {
                    setBusy(t.id);
                    void onUnarchive(t.id).finally(() => setBusy(null));
                  }}
                >
                  {busy === t.id ? 'Bringing back…' : 'Unarchive'}
                </button>
              )}
            </li>
          ))}
        </ul>
      )}
    </section>
  );
}
