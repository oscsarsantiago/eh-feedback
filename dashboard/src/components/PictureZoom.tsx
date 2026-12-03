import { useEffect, useRef } from 'react';

/**
 * An attached picture, full size over the page (same look as the enlarged screenshot). Escape, the
 * Close button or a click outside the picture closes it (only it, not the ticket). "Open in new tab"
 * is there for zooming further or saving.
 */
export function PictureZoom({ src, name, onClose }: { src: string; name: string; onClose: () => void }) {
  const closeRef = useRef<HTMLButtonElement>(null);
  useEffect(() => {
    const before = document.activeElement as HTMLElement | null;
    closeRef.current?.focus();
    return () => before?.focus?.();
  }, []);
  return (
    <div
      className="zoom"
      role="dialog"
      aria-modal="true"
      aria-label={`${name}, full size`}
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
        <a className="btn" href={src} target="_blank" rel="noopener noreferrer">
          Open in new tab
        </a>
        <button type="button" className="btn" onClick={onClose} ref={closeRef}>
          Close
        </button>
      </div>
      <div className="zoom-frame" onClick={(e) => e.target === e.currentTarget && onClose()}>
        <img src={src} alt={name} referrerPolicy="no-referrer" />
      </div>
    </div>
  );
}
