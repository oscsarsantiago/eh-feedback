import { useEffect, useRef, useState, type FormEvent, type ReactNode } from 'react';
import { supportNote } from '../config';
import { copyLinkOrShow } from '../clipboard';
import { NO_FILTERS, type Filters } from '../filters';
import type { Person, Tag, TicketType } from '../types';

// The board's frame: one top bar (logo, view tabs, search, link, bell), one line of headline
// numbers, the filter chips (pages are a chip too), and the support note at the bottom.
// Every text from the server is a React text child (never HTML).

export type View = 'board' | 'list' | 'mine' | 'archive';

const icon = (d: ReactNode) => (
  <svg aria-hidden="true" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round">
    {d}
  </svg>
);
const ICONS: Record<View, ReactNode> = {
  board: icon(
    <>
      <rect x="3" y="4" width="5" height="16" rx="1.5" />
      <rect x="10" y="4" width="5" height="11" rx="1.5" />
      <rect x="17" y="4" width="4" height="7" rx="1.5" />
    </>,
  ),
  list: icon(<path d="M8 6h13M8 12h13M8 18h13M3.5 6h.01M3.5 12h.01M3.5 18h.01" />),
  mine: icon(
    <>
      <circle cx="12" cy="8" r="4" />
      <path d="M4 21c1.5-4 4.5-6 8-6s6.5 2 8 6" />
    </>,
  ),
  archive: icon(<path d="M3 7h18v13H3zM3 7l2-3h14l2 3M10 12h4" />),
};

export function Logo() {
  return (
    <span className="eh-logo" aria-label="Eh?">
      eh<span className="eh-spark">?</span>
    </span>
  );
}

/** The small credit note (team and owners only). No Dismiss (owner, 2026-12-02): it only shows on the plugin's own board. */
export function CoffeeCard() {
  const note = supportNote();
  if (!note) return null;
  return (
    <div className="coffee" role="note">
      <p className="coffee-text">
        {note.text}{' '}
        <a href={note.url} target="_blank" rel="noopener noreferrer">
          {note.label}
        </a>
      </p>
    </div>
  );
}

/**
 * The views as tabs along the top (Board, List, Archive; "My work" removed 2026-12-02, the Assignee filter "Me" does it). Replaced the left sidebar
 * (design review 2026-12-01: the sidebar took a quarter of the screen for four links).
 */
export function ViewTabs({ view, onView }: { view: View; onView: (v: View) => void }) {
  const item = (v: View, label: string, count?: number) => (
    <button type="button" className="view-tab" aria-current={view === v ? 'page' : undefined} onClick={() => onView(v)}>
      {ICONS[v]}
      <span>{label}</span>
      {count !== undefined && count > 0 && <span className="nav-count">{count}</span>}
    </button>
  );
  return (
    <nav aria-label="Views" className="view-tabs">
      {item('board', 'Board')}
      {item('list', 'List')}
      {item('archive', 'Archive')}
    </nav>
  );
}

/** Search (press "/" to jump to it), the board's own link, and whatever goes on the right (the bell). */
export function TopBar({
  project,
  searchText,
  onSearch,
  onClearSearch,
  tabs,
  right,
}: {
  project: string;
  /** The view tabs, shown right after the logo. */
  tabs?: ReactNode;
  searchText: string | null;
  onSearch: (text: string) => void;
  onClearSearch: () => void;
  right?: ReactNode;
}) {
  const [draft, setDraft] = useState(searchText ?? '');
  const [copied, setCopied] = useState(false);
  const input = useRef<HTMLInputElement>(null);

  useEffect(() => {
    const onKey = (e: KeyboardEvent) => {
      if (e.key !== '/' || e.ctrlKey || e.metaKey || e.altKey) return;
      const t = (e.composedPath()[0] ?? e.target) as HTMLElement | null;
      if (t && (t.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(t.tagName))) return;
      e.preventDefault();
      input.current?.focus();
    };
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, []);

  function submit(e: FormEvent) {
    e.preventDefault();
    const q = draft.trim();
    if (q) onSearch(q);
    else onClearSearch();
  }

  return (
    <div className="eh-top">
      <Logo />
      <span className="sr-only">Project: {project}</span>
      {tabs}
      <div className="grow" />
      <form role="search" className="search" onSubmit={submit}>
        <svg aria-hidden="true" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round">
          <circle cx="11" cy="11" r="7" />
          <path d="M20 20l-3.5-3.5" />
        </svg>
        <label className="sr-only" htmlFor="ticket-search">
          Search tickets
        </label>
        <input id="ticket-search" ref={input} type="search" maxLength={200} placeholder="Search tickets…" value={draft} onChange={(e) => setDraft(e.target.value)} />
        <kbd title="Press / to search">/</kbd>
        <button type="submit" className="sr-only">
          Search
        </button>
      </form>
      {searchText !== null && (
        <button
          type="button"
          className="btn btn-small"
          onClick={() => {
            setDraft('');
            onClearSearch();
          }}
        >
          Clear search
        </button>
      )}
      <button
        type="button"
        className="btn btn-small btn-icon"
        aria-label={copied ? 'Link copied' : 'Copy board link'}
        title={copied ? 'Link copied' : 'Copy board link'}
        onClick={() => {
          void copyLinkOrShow(window.location.href).then(setCopied);
        }}
      >
        <svg aria-hidden="true" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round">
          <path d="M10 14a4 4 0 0 0 5.66 0l3-3a4 4 0 0 0-5.66-5.66l-1 1M14 10a4 4 0 0 0-5.66 0l-3 3a4 4 0 0 0 5.66 5.66l1-1" />
        </svg>
      </button>
      {right}
    </div>
  );
}

/** The headline numbers as one quiet line: "7 open · 2 overdue · 1 awaiting sign-off". */
export function Stats({ open, overdue, awaiting }: { open: number; overdue: number; awaiting: number }) {
  return (
    <p className="stats-line">
      <span>{open} open</span>
      <span aria-hidden="true"> · </span>
      <span className={overdue > 0 ? 'stat-alert' : undefined}>{overdue} overdue</span>
      {awaiting > 0 && (
        <>
          <span aria-hidden="true"> · </span>
          <span>{awaiting} awaiting sign-off</span>
        </>
      )}
    </p>
  );
}

type ChipKey = 'page' | 'assignee' | 'reviewer' | 'tag' | 'priority' | 'type' | 'due' | 'browser';

const DUE_LABEL: Record<string, string> = { overdue: 'Overdue', soon: 'Due in 7 days', none: 'No deadline' };
const PRIORITY_LABEL: Record<string, string> = { urgent: 'Urgent', high: 'High', normal: 'Normal', low: 'Low' };

/**
 * The filters as chips: the ones on are teal with ×; one dashed "+ Filter" chip asks "by what?",
 * then shows that filter's short list. Everything goes into the address bar (see filters.ts).
 */
export function FilterChips({
  filters,
  onChange,
  people,
  tags,
  types,
  browsers,
  pages = [],
  right,
}: {
  filters: Filters;
  onChange: (next: Filters) => void;
  people: Person[];
  tags: Tag[];
  types: TicketType[];
  browsers: string[];
  /** Pages that have feedback, most first (the "Page" chip). */
  pages?: { path: string; count: number }[];
  /** Shown at the right end of the row (the board's Sort list). */
  right?: ReactNode;
}) {
  const [open, setOpen] = useState<ChipKey | 'pick' | null>(null);
  const set = (patch: Partial<Filters>) => {
    setOpen(null);
    onChange({ ...filters, ...patch });
  };
  const members = people.filter((p) => p.role === 'member');
  const personName = (v: string | null) => (v === 'me' ? 'Me' : v === 'none' ? 'Nobody' : (people.find((p) => p.user_id === v)?.display_name ?? 'Someone'));
  const personOptions = (list: Person[]) => [
    { value: 'me', label: 'Me' },
    { value: 'none', label: 'Nobody' },
    ...list.map((p) => ({ value: p.user_id, label: p.display_name })),
  ];

  const chips: { key: ChipKey; label: string; value: string | null; text: string; options: { value: string; label: string }[] }[] = [
    { key: 'page', label: 'Page', value: filters.page, text: filters.page ?? '', options: pages.slice(0, 50).map((p) => ({ value: p.path, label: `${p.path} (${p.count})` })) },
    { key: 'assignee', label: 'Assignee', value: filters.assignee, text: personName(filters.assignee), options: personOptions(members) },
    { key: 'tag', label: 'Tag', value: filters.tag, text: tags.find((t) => t.id === filters.tag)?.name ?? 'a tag', options: tags.map((t) => ({ value: t.id, label: t.name })) },
    { key: 'due', label: 'Due date', value: filters.due, text: DUE_LABEL[filters.due ?? ''] ?? '', options: Object.entries(DUE_LABEL).map(([value, label]) => ({ value, label })) },
    { key: 'browser', label: 'Browser', value: filters.browser, text: filters.browser ?? '', options: browsers.map((b) => ({ value: b, label: b })) },
    { key: 'priority', label: 'Priority', value: filters.priority, text: PRIORITY_LABEL[filters.priority ?? ''] ?? '', options: Object.entries(PRIORITY_LABEL).map(([value, label]) => ({ value, label })) },
    { key: 'type', label: 'Type', value: filters.type, text: types.find((t) => t.key === filters.type)?.name ?? '', options: types.map((t) => ({ value: t.key, label: t.name })) },
    { key: 'reviewer', label: 'Reviewer', value: filters.reviewer, text: personName(filters.reviewer), options: personOptions(people) },
  ];
  const on = chips.filter((c) => c.value !== null);
  const off = chips.filter((c) => c.value === null && c.options.length > 0);
  const anyOn = on.length > 0;

  return (
    <div className="chips" role="group" aria-label="Filters">
      {on.map((c) => (
        <button key={c.key} type="button" className="chip chip-on" onClick={() => set({ [c.key]: null } as Partial<Filters>)} aria-label={`Remove the filter ${c.label}: ${c.text}`}>
          {c.label}: {c.text} ×
        </button>
      ))}
      {open !== null && open !== 'pick'
        ? off
            .filter((c) => c.key === open)
            .map((c) => (
              <label key={c.key} className="chip chip-pick">
                <span className="sr-only">{c.label}</span>
                <select
                  autoFocus
                  value=""
                  aria-label={c.label}
                  onChange={(e) => (e.target.value ? set({ [c.key]: e.target.value } as Partial<Filters>) : setOpen(null))}
                  onBlur={() => setOpen(null)}
                  onKeyDown={(e) => {
                    if (e.key === 'Escape') {
                      e.stopPropagation();
                      setOpen(null);
                    }
                  }}
                >
                  <option value="">{c.label}…</option>
                  {c.options.map((o) => (
                    <option key={o.value} value={o.value}>
                      {o.label}
                    </option>
                  ))}
                </select>
              </label>
            ))
        : null}
      {open === 'pick' && (
        <label className="chip chip-pick">
          <span className="sr-only">Filter by</span>
          <select
            autoFocus
            value=""
            aria-label="Filter by"
            onChange={(e) => setOpen((e.target.value as ChipKey) || null)}
            onBlur={(e) => {
              if (!e.target.value) setOpen((o) => (o === 'pick' ? null : o));
            }}
            onKeyDown={(e) => {
              if (e.key === 'Escape') {
                e.stopPropagation();
                setOpen(null);
              }
            }}
          >
            <option value="">Filter by…</option>
            {off.map((c) => (
              <option key={c.key} value={c.key}>
                {c.label}
              </option>
            ))}
          </select>
        </label>
      )}
      {open === null && off.length > 0 && (
        <button type="button" className="chip chip-add" onClick={() => setOpen('pick')}>
          + Filter
        </button>
      )}
      {anyOn && (
        <button type="button" className="chip-clear" onClick={() => onChange({ ...NO_FILTERS, view: filters.view, mine: filters.mine, sort: filters.sort })}>
          Clear filters
        </button>
      )}
      {right && <div className="chips-right">{right}</div>}
    </div>
  );
}
