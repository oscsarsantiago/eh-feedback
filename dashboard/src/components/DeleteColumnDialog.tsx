import { useState } from 'react';
import type { Column } from '../types';

type Props = {
  column: Column;
  others: Column[];
  ticketCount: number;
  busy: boolean;
  onCancel: () => void;
  onConfirm: (moveToColumnId: string) => void;
};

export function DeleteColumnDialog({ column, others, ticketCount, busy, onCancel, onConfirm }: Props) {
  const [dest, setDest] = useState(others[0]?.id ?? '');
  return (
    <div className="overlay" role="presentation">
      <div className="dialog" role="dialog" aria-modal="true" aria-labelledby="dc-title">
        <h2 id="dc-title">Delete “{column.name}”?</h2>
        {ticketCount > 0 ? (
          <>
            <p>
              This column has {ticketCount} ticket{ticketCount === 1 ? '' : 's'}. Tickets are never deleted with a column: choose where
              they go.
            </p>
            <label htmlFor="dc-dest">Move the tickets to</label>
            <select id="dc-dest" value={dest} onChange={(e) => setDest(e.target.value)}>
              {others.map((c) => (
                <option key={c.id} value={c.id}>
                  {c.name}
                </option>
              ))}
            </select>
          </>
        ) : (
          <p>This column is empty.</p>
        )}
        <div className="row">
          <button type="button" className="btn" onClick={onCancel} autoFocus>
            Cancel
          </button>
          <button type="button" className="btn btn-danger" disabled={busy || (ticketCount > 0 && !dest)} onClick={() => onConfirm(dest)}>
            {busy ? 'Deleting…' : 'Delete column'}
          </button>
        </div>
      </div>
    </div>
  );
}
