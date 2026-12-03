import { useCallback, useState } from 'react';
import { attachmentUrl, deleteAttachment, uploadAttachment } from '../api';
import { imageIds, type Format } from '../richtext';
import type { Attachment } from '../types';
import { PictureZoom } from './PictureZoom';

// Attachments (WordPress edition, 0.13.0). Files live in the plugin's private folder and only ever
// come from its protected route, which checks the login, the nonce and who may see the comment or
// ticket text the file belongs to. Names are shown as plain text.

/** What the file pickers offer (the server checks the real bytes again). */
export const ACCEPT_FILES = '.png,.jpg,.jpeg,.webp,.gif,.pdf,.txt,image/png,image/jpeg,image/webp,image/gif,application/pdf,text/plain';
export const ACCEPT_PICTURES = '.png,.jpg,.jpeg,.webp,.gif,image/png,image/jpeg,image/webp,image/gif';

/** "1.2 MB", "34 KB", "120 bytes". */
export function formatSize(bytes: number): string {
  if (!Number.isFinite(bytes) || bytes < 0) return '';
  if (bytes < 1024) return `${bytes} bytes`;
  if (bytes < 1024 * 1024) return `${Math.round(bytes / 1024)} KB`;
  return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
}

/** Files uploaded for a comment or text that is still being written (only their uploader sees them). */
export function useUploads(ticketId: string) {
  const [pending, setPending] = useState<Attachment[]>([]);
  const [busy, setBusy] = useState(0);
  const [error, setError] = useState<string | null>(null);

  const upload = useCallback(
    async (file: File): Promise<Attachment | null> => {
      setError(null);
      setBusy((n) => n + 1);
      try {
        const att = await uploadAttachment(ticketId, file);
        setPending((cur) => [...cur, att]);
        return att;
      } catch (err) {
        setError((err as Error).message);
        return null;
      } finally {
        setBusy((n) => n - 1);
      }
    },
    [ticketId],
  );

  const remove = useCallback(
    async (att: Attachment) => {
      setPending((cur) => cur.filter((a) => a.id !== att.id));
      await deleteAttachment(ticketId, att.id).catch(() => undefined); // Unused files are removed after a day anyway.
    },
    [ticketId],
  );

  const clear = useCallback(() => {
    setPending([]);
    setError(null);
  }, []);

  return { pending, ids: pending.map((a) => a.id), upload, remove, clear, busy: busy > 0, error };
}

/** The files waiting to be sent with what is being written, each with "Remove". */
export function PendingFiles({ files, onRemove, busy, error }: { files: Attachment[]; onRemove: (a: Attachment) => void; busy?: boolean; error?: string | null }) {
  if (files.length === 0 && !busy && !error) return null;
  return (
    <div className="att-pending">
      {files.length > 0 && (
        <ul className="att-list" aria-label="Files to attach">
          {files.map((f) => (
            <li key={f.id} className="att-item">
              <span className="att-name">{f.name}</span> <span className="muted small">{formatSize(f.size)}</span>
              <button type="button" className="btn btn-small btn-link" aria-label={`Remove ${f.name}`} onClick={() => onRemove(f)}>
                Remove
              </button>
            </li>
          ))}
        </ul>
      )}
      {busy && (
        <p className="muted small" role="status">
          Uploading…
        </p>
      )}
      {error && (
        <p className="state-error small" role="alert">
          {error}
        </p>
      )}
    </div>
  );
}

/**
 * The files of a ticket text or comment, under it: pictures already shown inside the text are not
 * repeated. Each has a download link; "Remove" for its uploader or the team (the server checks).
 */
export function AttachmentList({
  ticketId,
  files,
  body = '',
  format,
  myId = null,
  canRemoveAny = false,
  onRemoved,
}: {
  ticketId: string;
  files: Attachment[] | undefined;
  body?: string;
  format?: Format | null;
  myId?: string | null;
  canRemoveAny?: boolean;
  onRemoved?: (id: string) => void;
}) {
  const [error, setError] = useState<string | null>(null);
  const [removing, setRemoving] = useState<string | null>(null);
  const [zoom, setZoom] = useState<{ src: string; name: string } | null>(null);
  const inline = new Set(imageIds(body, format));
  const shown = (files ?? []).filter((f) => !(f.image && inline.has(f.id)));
  if (shown.length === 0) return null;

  async function remove(f: Attachment) {
    if (!window.confirm(`Remove "${f.name}"? It cannot be brought back.`)) return;
    setRemoving(f.id);
    setError(null);
    try {
      await deleteAttachment(ticketId, f.id);
      onRemoved?.(f.id);
    } catch (err) {
      setError((err as Error).message);
    } finally {
      setRemoving(null);
    }
  }

  return (
    <div className="att-files">
      <ul className="att-list" aria-label="Attached files">
        {shown.map((f) => {
          const view = attachmentUrl(ticketId, f.id);
          const download = attachmentUrl(ticketId, f.id, true);
          return (
            <li key={f.id} className="att-item">
              {f.image && view && (
                <button type="button" className="att-thumb" aria-label={`Show ${f.name} full size`} onClick={() => setZoom({ src: view, name: f.name })}>
                  <img src={view} alt="" referrerPolicy="no-referrer" loading="lazy" />
                </button>
              )}
              <span className="att-name">{f.name}</span> <span className="muted small">{formatSize(f.size)}</span>
              {download && (
                <a className="btn btn-small btn-link" href={download} rel="noopener noreferrer" download={f.name}>
                  Download
                </a>
              )}
              {(canRemoveAny || (myId !== null && f.uploader_id === myId)) && onRemoved && (
                <button type="button" className="btn btn-small btn-link" disabled={removing !== null} aria-label={`Remove ${f.name}`} onClick={() => void remove(f)}>
                  {removing === f.id ? 'Removing…' : 'Remove'}
                </button>
              )}
            </li>
          );
        })}
      </ul>
      {zoom && <PictureZoom src={zoom.src} name={zoom.name} onClose={() => setZoom(null)} />}
      {error && (
        <p className="state-error small" role="alert">
          {error}
        </p>
      )}
    </div>
  );
}
