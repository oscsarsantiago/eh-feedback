// How a step ("Assigned to Mia · To do: Fix it") and a comment's author are written.
import { actionText, NEXT_ACTION_LABEL, type Comment } from "../types";
import { PersonTag } from "./NextStep";

/** Who wrote a comment, as the list shows it. */
export function authorName(
  c: Comment,
  myId: string | null,
  names: Record<string, string>,
): string {
  return c.author_id && c.author_id === myId
    ? "You"
    : (c.author_id && names[c.author_id]) || "Someone on the project";
}

/**
 * A step's line, in the Next step box's words (0.14.2): "Assigned to **Mia** · To do: **Fix it**".
 * Who did the step is on the line under it ("by Ryan · date").
 */
export function markerLine(
  c: Comment,
  myId: string | null,
  names: Record<string, string>,
) {
  const m = c.marker;
  if (!m) return null;
  const who = (id: string | null) =>
    id ? (id === myId ? "You" : (names[id] ?? "Someone")) : "Someone";
  const what = m.action ? NEXT_ACTION_LABEL[m.action] : null;
  const back = m.to ? (
    <>
      . Back to <strong>{who(m.to)}</strong>
    </>
  ) : null;
  const by = authorName(c, myId, names).replace("Someone on the project", "Someone");
  switch (m.kind) {
    case "handoff":
      // 0.14.2: like the Next step box: the task in bold, the person as a name tag.
      return (
        <>
          {m.action ? <strong className="step-what">{actionText(m.action)}</strong> : "Assigned"}{" "}
          <PersonTag name={who(m.to)} />
        </>
      );
    case "done":
      return (
        <>
          <strong>{by}</strong> finished
          {what && (
            <>
              : <strong>{what}</strong>
            </>
          )}
          {back}
        </>
      );
    case "changes":
      return (
        <>
          <strong>{by}</strong> asked for changes{back}
        </>
      );
    case "closed":
      return (
        <>
          <strong>{by}</strong> closed the ticket
        </>
      );
  }
}
