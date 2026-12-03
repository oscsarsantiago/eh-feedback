import { useState, type ReactNode } from 'react';
import { attachmentUrl } from '../api';
import { splitMentions } from '../mentions';
import { safeLink, toBlocks, type Format, type Inline } from '../richtext';
import type { Attachment } from '../types';
import { PictureZoom } from './PictureZoom';

/** The files a text may show pictures from: only these, from the protected route of this ticket. */
export type TextFiles = { ticketId: string; list: Attachment[] };

/**
 * Shows a ticket's text or a comment. Plain text stays plain text (line breaks kept). Rich text
 * (the board's editor, a small Markdown subset) becomes React elements, one by one: bold, italic,
 * code, lists and safe links. Never HTML from a string, so a stored "<script>" or "onerror=" is
 * only ever words on the screen. Names of people who were really @mentioned are shown in bold.
 * Pictures (0.13.0) are shown only when they are one of `files` (the same ticket text's or
 * comment's attachments), loaded from the plugin's protected route; anything else is a note.
 */
export function RichText({
  body,
  format,
  mentioned = [],
  className = '',
  files,
}: {
  body: string;
  format?: Format | null;
  mentioned?: string[];
  className?: string;
  files?: TextFiles;
}) {
  const [zoom, setZoom] = useState<{ src: string; name: string } | null>(null);
  const words = (text: string, key: string): ReactNode[] =>
    splitMentions(text, mentioned).map((p, i) =>
      p.mention ? (
        <strong key={`${key}-${i}`} className="mention">
          {p.text}
        </strong>
      ) : (
        p.text
      ),
    );

  if (format !== 'md') {
    // Plain text only; line breaks are kept by CSS (white-space: pre-wrap).
    return <p className={`body-text ${className}`.trim()}>{words(body, 'w')}</p>;
  }

  const inline = (nodes: Inline[], key: string): ReactNode[] =>
    nodes.map((n, i) => {
      const k = `${key}.${i}`;
      switch (n.t) {
        case 'text':
          return <span key={k}>{words(n.v, k)}</span>;
        case 'code':
          return <code key={k}>{n.v}</code>;
        case 'b':
          return <strong key={k}>{inline(n.c, k)}</strong>;
        case 'i':
          return <em key={k}>{inline(n.c, k)}</em>;
        case 'mark':
          return <mark key={k}>{inline(n.c, k)}</mark>;
        case 'img': {
          const file = files?.list.find((f) => f.id === n.id && f.image);
          const src = file && files ? attachmentUrl(files.ticketId, file.id) : '';
          return src ? (
            <button key={k} type="button" className="rt-pic" aria-label={`${file?.name ?? 'Picture'}: show full size`} title={`${file?.name ?? 'Picture'}: show full size`} onClick={() => setZoom({ src, name: file?.name ?? 'Picture' })}>
              <img src={src} alt={n.alt || file?.name || 'Attached picture'} referrerPolicy="no-referrer" loading="lazy" />
            </button>
          ) : (
            <span key={k} className="muted small">
              [picture not available]
            </span>
          );
        }
        case 'link': {
          // Checked when reading, and once more here: only http(s) and mailto addresses become links.
          const href = safeLink(n.href);
          return href ? (
            <a key={k} href={href} target="_blank" rel="noopener noreferrer nofollow">
              {inline(n.c, k)}
            </a>
          ) : (
            <span key={k}>{inline(n.c, k)}</span>
          );
        }
      }
    });

  return (
    <div className={`rich-text ${className}`.trim()}>
      {toBlocks(body, 'md').map((b, i) =>
        b.t === 'p' ? (
          <p key={i}>{b.c.length ? inline(b.c, String(i)) : '\u00a0'}</p>
        ) : b.t === 'ul' ? (
          <ul key={i}>
            {b.items.map((item, j) => (
              <li key={j}>{inline(item, `${i}.${j}`)}</li>
            ))}
          </ul>
        ) : (
          <ol key={i}>
            {b.items.map((item, j) => (
              <li key={j}>{inline(item, `${i}.${j}`)}</li>
            ))}
          </ol>
        ),
      )}
      {zoom && <PictureZoom src={zoom.src} name={zoom.name} onClose={() => setZoom(null)} />}
    </div>
  );
}
