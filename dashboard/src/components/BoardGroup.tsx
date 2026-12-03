import { useState, type FormEvent, type ReactNode } from 'react';
import type { GroupStats } from '../board';
import type { ColumnGroup } from '../types';
import { useMenuClose } from '../menu';

type Props = {
  group: ColumnGroup;
  stats: GroupStats;
  collapsed: boolean;
  /** Members only: rename, move and delete. Clients can still fold a group for themselves. */
  canEdit: boolean;
  /** The yellow "unassigned" badge is team business: clients do not get it. */
  showUnassigned: boolean;
  canShiftLeft: boolean;
  canShiftRight: boolean;
  onToggle: () => void;
  onRename: (name: string) => void;
  onShift: (delta: -1 | 1) => void;
  onDelete: () => void;
  children: ReactNode;
};

function Badge({ n, kind, icon, word }: { n: number; kind: string; icon: string; word: string }) {
  if (n === 0) return null;
  // Icon + number + word, so it is not colour alone.
  return (
    <li className={`badge badge-${kind}`}>
      <span aria-hidden="true">{icon}</span> {n} {word}
    </li>
  );
}

/** A stage that holds several columns. Folded, it still shows how many tickets and what needs attention. */
export function BoardGroup(p: Props) {
  const [renaming, setRenaming] = useState(false);
  const [draft, setDraft] = useState(p.group.name);
  const menu = useMenuClose();

  function submitRename(e: FormEvent) {
    e.preventDefault();
    const name = draft.trim();
    if (name && name !== p.group.name) p.onRename(name);
    setRenaming(false);
  }

  return (
    <section className={`group${p.collapsed ? ' group-collapsed' : ''}`} aria-label={`Group ${p.group.name}, ${p.stats.total} tickets`}>
      <header className="group-head">
        {renaming ? (
          <form onSubmit={submitRename} className="rename">
            <label className="sr-only" htmlFor={`gn-${p.group.id}`}>
              Group name
            </label>
            <input id={`gn-${p.group.id}`} autoFocus maxLength={80} value={draft} onChange={(e) => setDraft(e.target.value)} />
            <button type="submit" className="btn btn-small">
              Save
            </button>
            <button type="button" className="btn btn-small" onClick={() => setRenaming(false)}>
              Cancel
            </button>
          </form>
        ) : (
          <>
            <button type="button" className="group-toggle" aria-expanded={!p.collapsed} onClick={p.onToggle}>
              <span aria-hidden="true">{p.collapsed ? '▸' : '▾'}</span> {p.group.name} <span className="count">{p.stats.total}</span>
            </button>
            {p.canEdit && (
              <details className="menu" ref={menu}>
                <summary aria-label={`Group options for ${p.group.name}`}>⋯</summary>
                <div className="menu-items">
                  <button
                    type="button"
                    onClick={() => {
                      setDraft(p.group.name);
                      setRenaming(true);
                    }}
                  >
                    Rename
                  </button>
                  <button type="button" disabled={!p.canShiftLeft} onClick={() => p.onShift(-1)}>
                    Move left
                  </button>
                  <button type="button" disabled={!p.canShiftRight} onClick={() => p.onShift(1)}>
                    Move right
                  </button>
                  <button type="button" className="danger" onClick={p.onDelete}>
                    Delete group (keeps its columns)…
                  </button>
                </div>
              </details>
            )}
          </>
        )}
      </header>
      {p.collapsed ? (
        <ul className="badges" aria-label="Needs attention">
          <Badge n={p.stats.overdue} kind="overdue" icon="🔴" word="overdue" />
          {p.showUnassigned && <Badge n={p.stats.unassigned} kind="unassigned" icon="🟡" word="unassigned" />}
          <Badge n={p.stats.fresh} kind="new" icon="🔵" word="new" />
          {p.stats.total === 0 && <li className="muted small">No tickets</li>}
        </ul>
      ) : (
        <div className="group-columns">{p.children}</div>
      )}
    </section>
  );
}
