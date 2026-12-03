// How the conversation is grouped: replies under their comment, comments under each step.
import { type Comment } from "./types";

/** A comment as the list shows it: a real one, or a stand-in for a deleted comment that still has replies. */
export type Shown = Comment & { deleted?: boolean };

/**
 * Replies (0.14.0): each reply sits under its top comment, one level deep (a reply to a reply
 * joins the same top comment). Replies whose top comment was deleted sit under a "deleted
 * comment" stand-in, placed where the first of them was. Returns the top-level comments in order
 * (for `threads()`) and the replies of each.
 */
export function nestReplies(comments: Comment[]): {
  tops: Shown[];
  repliesOf: Map<string, Comment[]>;
} {
  const byId = new Map(comments.map((c) => [c.id, c]));
  const root = (id: string) => {
    let at = id;
    // Older or odd data: climb to the top (a few steps at most, never in circles).
    for (let i = 0; i < 5; i++) {
      const up = byId.get(at)?.parent_id;
      if (!up || up === at) break;
      at = up;
    }
    return at;
  };
  const tops: Shown[] = [];
  const repliesOf = new Map<string, Comment[]>();
  for (const c of comments) {
    if (!c.parent_id || c.parent_id === c.id || c.marker) {
      tops.push(c);
      continue;
    }
    const top = root(c.parent_id);
    let list = repliesOf.get(top);
    if (!list) {
      list = [];
      repliesOf.set(top, list);
      if (!byId.has(top)) {
        tops.push({
          id: top,
          ticket_id: c.ticket_id,
          author_id: null,
          body: "",
          visibility: c.visibility,
          created_at: c.created_at,
          marker: null,
          deleted: true,
        });
      }
    }
    list.push(c);
  }
  return { tops, repliesOf };
}

/**
 * The conversation as threads (0.13.4): each step marker ("Ryan assigned this to Mia: fix it") is
 * a main post, and the comments written after it sit under it until the next step. Comments
 * from before the first step stand on their own. Replies (0.14.0) are not in this list: they
 * hang under their own comment (`nestReplies()`).
 */
export function threads<C extends Comment>(
  comments: C[],
): { lead: C | null; replies: C[] }[] {
  const out: { lead: C | null; replies: C[] }[] = [];
  for (const c of comments) {
    const last = out[out.length - 1];
    if (c.marker) out.push({ lead: c, replies: [] });
    else if (last) last.replies.push(c);
    else out.push({ lead: null, replies: [c] });
  }
  return out;
}
