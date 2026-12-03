import { useCallback, useEffect, useRef, useState } from 'react';
import { fetchScreenshotUrl } from '../api';
import { useAuth } from '../auth';
import { config } from '../config';
import { pinPercent } from '../format';
import type { Ticket } from '../types';
import { Loading } from './States';

type Phase = { kind: 'loading' } | { kind: 'none' } | { kind: 'error'; message: string } | { kind: 'ready'; url: string };

const ALT = 'Screenshot of the page at the moment the feedback was sent';

/** The picture with the red pin drawn where the comment was placed. */
function ShotImage({ url, pin, onError, ratio }: { url: string; pin: { x: number; y: number } | null; onError: () => void; ratio?: string }) {
  return (
    <>
      <img src={url} alt={ALT} referrerPolicy="no-referrer" onError={onError} style={ratio ? { aspectRatio: ratio } : undefined} />
      {pin && (
        <span className="pin" style={{ left: `${pin.x}%`, top: `${pin.y}%` }} role="img" aria-label="Where the comment was placed">
          ●
        </span>
      )}
    </>
  );
}

/** Full-size view. Escape or a click outside the picture closes it (and only it, not the ticket). */
function Zoom({ url, pin, onClose, onError }: { url: string; pin: { x: number; y: number } | null; onClose: () => void; onError: () => void }) {
  const closeRef = useRef<HTMLButtonElement>(null);
  useEffect(() => closeRef.current?.focus(), []);
  return (
    <div
      className="zoom"
      role="dialog"
      aria-modal="true"
      aria-label="Screenshot, full size"
      onClick={(e) => {
        if (e.target === e.currentTarget) onClose();
      }}
      onKeyDown={(e) => {
        if (e.key === 'Escape') {
          // Stop here so the ticket panel's own Escape handler does not close the ticket too.
          e.stopPropagation();
          e.nativeEvent.stopImmediatePropagation();
          onClose();
        }
      }}
    >
      <div className="zoom-bar">
        <button type="button" className="btn" onClick={onClose} ref={closeRef}>
          Close
        </button>
      </div>
      <div className="zoom-frame">
        <ShotImage url={url} pin={pin} onError={onError} />
      </div>
    </div>
  );
}

/**
 * The picture is fetched through the Worker, which checks the person's login and the database
 * rules, then hands back a link that works for 5 minutes. No public link to the file exists.
 */
export function Screenshot({ ticket, heading = true }: { ticket: Ticket; heading?: boolean }) {
  const { session } = useAuth();
  const token = session?.access_token ?? null;
  const [phase, setPhase] = useState<Phase>({ kind: 'loading' });
  const [retried, setRetried] = useState(false);
  const [zoomed, setZoomed] = useState(false);
  const shotRef = useRef<HTMLButtonElement>(null);
  const closeZoom = () => {
    setZoomed(false);
    shotRef.current?.focus();
  };
  const hasShot = Boolean(ticket.screenshot_key);

  const load = useCallback(() => {
    if (!token || !hasShot) return;
    setPhase({ kind: 'loading' });
    fetchScreenshotUrl(config.apiUrl, token, ticket.id)
      .then((url) => setPhase(url ? { kind: 'ready', url } : { kind: 'none' }))
      .catch((e: Error) => setPhase({ kind: 'error', message: e.message }));
  }, [token, hasShot, ticket.id]);
  useEffect(load, [load]);

  const onImageError = () => {
    // The 5-minute link may have expired: ask for a fresh one once.
    if (!retried) {
      setRetried(true);
      load();
    } else {
      setZoomed(false);
      setPhase({ kind: 'error', message: 'The screenshot could not be displayed.' });
    }
  };

  const ratio = ticket.viewport_w && ticket.viewport_h ? `${ticket.viewport_w} / ${ticket.viewport_h}` : undefined;
  let content;
  if (!hasShot || phase.kind === 'none') content = <p className="muted">No screenshot for this ticket.</p>;
  else if (phase.kind === 'loading')
    // Keep the picture's room while it loads, so what is below (the recording) does not jump up.
    content = (
      <div className="shot-placeholder" style={ratio ? { aspectRatio: ratio } : undefined}>
        <Loading what="Loading the screenshot" />
      </div>
    );
  else if (phase.kind === 'error')
    content = (
      <div className="state state-error" role="alert">
        <p>{phase.message}</p>
        <button type="button" className="btn btn-small" onClick={load}>
          Try again
        </button>
      </div>
    );
  else {
    const pin = pinPercent(ticket);
    content = (
      <figure className="shot">
        <button type="button" className="shot-frame" ref={shotRef} onClick={() => setZoomed(true)} aria-label="Show the screenshot full size">
          <ShotImage url={phase.url} pin={pin} onError={onImageError} ratio={ratio} />
        </button>
        {/* 0.14.2: the same "Enlarge" corner button as the recording (only a look: the click lands on the picture's own button). */}
        <span className="btn btn-small media-enlarge" aria-hidden="true">
          Enlarge
        </span>
        {zoomed && <Zoom url={phase.url} pin={pin} onClose={closeZoom} onError={onImageError} />}
      </figure>
    );
  }

  return (
    <section aria-label="Screenshot">
      {heading && (
        <div className="media-head">
          <h3>Screenshot</h3>
        </div>
      )}
      {content}
    </section>
  );
}
