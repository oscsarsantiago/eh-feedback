import { createContext, useContext } from 'react';

export type CommentCount = { total: number; unread: number };

/** What every card on the board needs besides its ticket: names for the assignee, comment counts. */
export type CardInfo = {
  /** user id -> display name (never emails) */
  names: Record<string, string>;
  myId: string | null;
  /** ticket id -> comments this person may read, and how many are new to them (WordPress build). */
  comments: Map<string, CommentCount>;
};

export const CardInfoContext = createContext<CardInfo>({ names: {}, myId: null, comments: new Map() });

export const useCardInfo = () => useContext(CardInfoContext);

/** "Sam Smith" -> "SS"; empty or odd names -> "?". */
export function initials(name: string): string {
  const parts = name.trim().split(/\s+/).filter(Boolean);
  const letters = (parts.length > 1 ? [parts[0], parts[parts.length - 1]] : parts).map((p) => Array.from(p ?? '')[0] ?? '');
  const out = letters.join('').toUpperCase();
  return out || '?';
}

/** The short tech line on a card: "Safari · macOS · 820×1180" (only the parts we have). */
export function techLine(t: { browser?: string | null; os?: string | null; viewport_w?: number | null; viewport_h?: number | null }): string {
  const size = t.viewport_w && t.viewport_h ? `${t.viewport_w}×${t.viewport_h}` : '';
  return [t.browser ?? '', t.os ?? '', size].filter((x) => x.trim() !== '').join(' · ');
}
