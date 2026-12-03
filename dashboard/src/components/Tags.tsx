import { useState, type FormEvent } from 'react';
import type { Tag } from '../types';

/** Tags on one ticket. Team members add and remove; clients see them without controls. */
export function TicketTags({
  tags,
  tagIds,
  canEdit,
  onAdd,
  onRemove,
  onCreate,
}: {
  tags: Tag[];
  tagIds: string[];
  canEdit: boolean;
  onAdd: (tagId: string) => void;
  onRemove: (tagId: string) => void;
  /** Make a new tag and put it on this ticket. */
  onCreate: (name: string) => Promise<void>;
}) {
  const [name, setName] = useState('');
  const [busy, setBusy] = useState(false);
  const own = tags.filter((t) => tagIds.includes(t.id));
  const free = tags.filter((t) => !tagIds.includes(t.id));

  async function create(e: FormEvent) {
    e.preventDefault();
    const n = name.trim();
    if (!n) return;
    setBusy(true);
    try {
      await onCreate(n);
      setName('');
    } finally {
      setBusy(false);
    }
  }

  if (!canEdit && own.length === 0) return null;

  return (
    <section aria-label="Tags">
      <h3>Tags</h3>
      {own.length === 0 && <p className="muted small">No tags yet.</p>}
      <ul className="tags">
        {own.map((t) => (
          <li key={t.id} className="tag">
            {/* Tag names are plain text. */}
            <span>{t.name}</span>
            {canEdit && (
              <button type="button" className="tag-x" aria-label={`Remove the tag ${t.name}`} onClick={() => onRemove(t.id)}>
                ×
              </button>
            )}
          </li>
        ))}
      </ul>
      {canEdit && (
        <div className="row">
          {free.length > 0 && (
            <>
              <label className="sr-only" htmlFor="add-tag">
                Add a tag
              </label>
              <select
                id="add-tag"
                value=""
                onChange={(e) => {
                  if (e.target.value) onAdd(e.target.value);
                }}
              >
                <option value="">Add a tag…</option>
                {free.map((t) => (
                  <option key={t.id} value={t.id}>
                    {t.name}
                  </option>
                ))}
              </select>
            </>
          )}
          <form className="row" onSubmit={(e) => void create(e)}>
            <label className="sr-only" htmlFor="new-tag">
              New tag name
            </label>
            <input id="new-tag" maxLength={40} placeholder="New tag" value={name} onChange={(e) => setName(e.target.value)} />
            <button type="submit" className="btn btn-small" disabled={busy || !name.trim()}>
              Create and add
            </button>
          </form>
        </div>
      )}
    </section>
  );
}

/** Team members only: rename and delete the project's tags. */
export function TagManager({
  tags,
  onRename,
  onDelete,
}: {
  tags: Tag[];
  onRename: (tag: Tag, name: string) => Promise<void>;
  onDelete: (tag: Tag) => Promise<void>;
}) {
  const [editing, setEditing] = useState<string | null>(null);
  const [draft, setDraft] = useState('');

  async function save(e: FormEvent, tag: Tag) {
    e.preventDefault();
    const n = draft.trim();
    if (n && n !== tag.name) await onRename(tag, n);
    setEditing(null);
  }

  return (
    <details className="small tag-edit">
      <summary>Rename or delete tags</summary>
      <p className="muted">Tags are shared by the whole project. Deleting one takes it off every ticket.</p>
      <ul className="tag-manage">
        {tags.map((t) => (
          <li key={t.id} className="row">
            {editing === t.id ? (
              <form className="row" onSubmit={(e) => void save(e, t)}>
                <label className="sr-only" htmlFor={`tag-${t.id}`}>
                  Tag name
                </label>
                <input id={`tag-${t.id}`} autoFocus maxLength={40} value={draft} onChange={(e) => setDraft(e.target.value)} />
                <button type="submit" className="btn btn-small">
                  Save
                </button>
                <button type="button" className="btn btn-small" onClick={() => setEditing(null)}>
                  Cancel
                </button>
              </form>
            ) : (
              <>
                <span className="tag">{t.name}</span>
                <button
                  type="button"
                  className="btn btn-small"
                  onClick={() => {
                    setDraft(t.name);
                    setEditing(t.id);
                  }}
                >
                  Rename
                </button>
                <button
                  type="button"
                  className="btn btn-small"
                  onClick={() => {
                    if (window.confirm(`Delete the tag "${t.name}"? It is removed from every ticket.`)) void onDelete(t);
                  }}
                >
                  Delete
                </button>
              </>
            )}
          </li>
        ))}
      </ul>
    </details>
  );
}
