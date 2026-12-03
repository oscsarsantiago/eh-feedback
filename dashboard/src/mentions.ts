// @mentions. A mention is saved as a row (who was mentioned) next to the comment; the comment text
// itself stays plain text. To highlight it, the text is cut into pieces and each piece is shown as
// a React text child: nothing is ever turned into HTML.

export type Piece = { text: string; mention: boolean };

/**
 * Cuts a comment into plain pieces, marking each "@Name" of someone who was really mentioned.
 * Longer names win over shorter ones that start the same way ("@Ann Lee" before "@Ann").
 */
export function splitMentions(body: string, names: string[]): Piece[] {
  const handles = [...new Set(names.filter((n) => n.trim() !== ''))].map((n) => `@${n}`).sort((a, b) => b.length - a.length);
  if (handles.length === 0) return [{ text: body, mention: false }];
  const pieces: Piece[] = [];
  let rest = body;
  while (rest.length > 0) {
    let at = -1;
    let hit = '';
    for (const h of handles) {
      const i = rest.indexOf(h);
      if (i !== -1 && (at === -1 || i < at)) {
        at = i;
        hit = h;
      }
    }
    if (at === -1) {
      pieces.push({ text: rest, mention: false });
      break;
    }
    if (at > 0) pieces.push({ text: rest.slice(0, at), mention: false });
    pieces.push({ text: hit, mention: true });
    rest = rest.slice(at + hit.length);
  }
  return pieces;
}

/**
 * Is the person typing a mention right now? Looks at the text up to the cursor for "@" (at the
 * start or after a space) followed by letters. Returns what they typed after the "@" and where
 * the "@" is, or null.
 */
export function mentionQuery(textBeforeCursor: string): { query: string; start: number } | null {
  const m = /(^|\s)@([^\s@]{0,40})$/.exec(textBeforeCursor);
  if (!m) return null;
  return { query: m[2] ?? '', start: textBeforeCursor.length - (m[2]?.length ?? 0) - 1 };
}

export type Suggestion = { user_id: string; display_name: string };

export function filterSuggestions<T extends Suggestion>(people: T[], query: string, limit = 6): T[] {
  const q = query.trim().toLowerCase();
  return people.filter((p) => q === '' || p.display_name.toLowerCase().split(/\s+/).some((w) => w.startsWith(q))).slice(0, limit);
}

/** Replaces the half-typed "@que" with "@Full Name " and says where the cursor goes. */
export function insertMention(text: string, cursor: number, start: number, name: string): { text: string; cursor: number } {
  const inserted = `@${name} `;
  return { text: text.slice(0, start) + inserted + text.slice(cursor), cursor: start + inserted.length };
}

/** Only people whose "@Name" is still in the text get the mention (they may have deleted it). */
export function stillMentioned(body: string, picked: Suggestion[]): string[] {
  return [...new Set(picked.filter((p) => body.includes(`@${p.display_name}`)).map((p) => p.user_id))];
}
