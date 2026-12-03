// The conversation on a ticket: steps, comments and replies, with Edit / Reply / Delete.
import { useState } from "react";
import { deleteComment } from "../api";
import { isWp } from "../edition";
import { formatDate } from "../format";
import { supabase } from "../supabase";
import { type Comment, type Mention, type Role } from "../types";
import { AttachmentList } from "./Attachments";
import { RichText } from "./RichText";
import { nestReplies, threads, type Shown } from "../comment-threads";
import { authorName, markerLine } from "./CommentMarker";
import { CommentEditor, ReplyBox } from "./CommentForms";

export function CommentList({
  comments,
  myId,
  names = {},
  mentions = [],
  onEdited,
  onSplit,
  splitting = null,
  canRemoveAny = false,
  onFilesChanged,
  onDeleted,
  role = "client",
  onReplied,
}: {
  comments: Comment[];
  myId: string | null;
  names?: Record<string, string>;
  mentions?: Mention[];
  /** A comment was edited (WordPress edition): show the saved version. */
  onEdited?: (c: Comment) => void;
  /** "New ticket from this" was pressed (WordPress edition). */
  onSplit?: (c: Comment) => void;
  /** A split is being made: no second click meanwhile. */
  splitting?: string | null;
  /** The viewer is on the team: may remove any file they can see (the server checks). */
  canRemoveAny?: boolean;
  /** A file was removed (WordPress edition): load the comments again. */
  onFilesChanged?: () => void;
  /** A comment was deleted (WordPress edition): load the comments again. */
  onDeleted?: () => void;
  /** The viewer's role on this ticket: the reply box offers "who can see it" to the team only. */
  role?: Role;
  /** A reply was posted (WordPress edition, 0.14.0): load the comments again. Without it, no Reply links. */
  onReplied?: () => void;
}) {
  const [editing, setEditing] = useState<string | null>(null);
  const [replying, setReplying] = useState<string | null>(null);
  const [deleting, setDeleting] = useState<string | null>(null);
  const [deleteError, setDeleteError] = useState<{
    id: string;
    text: string;
  } | null>(null);
  if (comments.length === 0) return <p className="muted">No comments yet.</p>;

  async function remove(c: Comment) {
    if (
      !window.confirm(
        "Delete this comment for good? Its files go too. This cannot be undone.",
      )
    )
      return;
    setDeleting(c.id);
    setDeleteError(null);
    try {
      await deleteComment(supabase, c.ticket_id, c.id);
      onDeleted?.();
    } catch (err) {
      setDeleteError({ id: c.id, text: (err as Error).message });
    } finally {
      setDeleting(null);
    }
  }

  const { tops, repliesOf } = nestReplies(comments);

  // Under a comment: its replies, and the reply box when someone answers it.
  const below = (c: Comment) => {
    const kids = repliesOf.get(c.id) ?? [];
    return (
      <>
        {kids.length > 0 && (
          <ul className="comments comment-replies" aria-label="Replies">
            {kids.map(item)}
          </ul>
        )}
        {replying === c.id && onReplied && (
          <ReplyBox
            parent={c}
            role={role}
            onCancel={() => setReplying(null)}
            onPosted={() => {
              setReplying(null);
              onReplied();
            }}
          />
        )}
      </>
    );
  };

  // 0.14.1: only the latest step is current; older ones are dimmed.
  const lastStep = [...comments].reverse().find((c) => c.marker)?.id ?? null;

  function item(c: Shown) {
    if (c.deleted) {
      return (
        <li key={c.id} className="comment comment-deleted">
          <p className="comment-head muted small">Deleted comment</p>
          {below(c)}
        </li>
      );
    }
    return (
      <li
        key={c.id}
        className={
          c.marker
            ? `comment comment-marker marker-${c.marker.kind}${c.id === lastStep ? "" : " marker-old"}`
            : "comment"
        }
      >
        {c.marker && (
          <p className="marker-line">{markerLine(c, myId, names)}</p>
        )}
        <p className="comment-head">
          {c.marker ? (
            // 0.14.1: a step reads like the Next step box; who did it goes on this small line.
            <span className="muted small">
              {c.marker.kind === "handoff" ? "by " : ""}
              {authorName(c, myId, names)} · {formatDate(c.created_at)}
            </span>
          ) : (
            <>
              <strong>{authorName(c, myId, names)}</strong>
              <span className="muted small"> · {formatDate(c.created_at)}</span>
            </>
          )}
          {c.edited_at && (
            <span className="muted small">
              {" "}
              · edited {formatDate(c.edited_at)}
            </span>
          )}
          {c.visibility === "members" && !c.marker && (
            <span className="vis-team muted small"> · team only</span>
          )}
          {isWp &&
            onReplied &&
            editing !== c.id &&
            replying !== c.id && (
              <button
                type="button"
                className="btn btn-small btn-link comment-reply-link"
                onClick={() => setReplying(c.id)}
                aria-label={`Reply to the comment from ${formatDate(c.created_at)}`}
              >
                Reply
              </button>
            )}
          {isWp && c.can_edit && editing !== c.id && (
            <button
              type="button"
              className="btn btn-small btn-link"
              onClick={() => setEditing(c.id)}
              aria-label={`Edit the comment from ${formatDate(c.created_at)}`}
            >
              Edit
            </button>
          )}
          {isWp && c.can_delete && editing !== c.id && (
            <button
              type="button"
              className="btn btn-small btn-link btn-danger-link"
              disabled={deleting !== null}
              onClick={() => void remove(c)}
              aria-label={`Delete the comment from ${formatDate(c.created_at)}`}
            >
              {deleting === c.id ? "Deleting…" : "Delete"}
            </button>
          )}
          {isWp && c.can_split && onSplit && editing !== c.id && (
            <button
              type="button"
              className="btn btn-small btn-link"
              disabled={splitting !== null}
              onClick={() => onSplit(c)}
              title="This is a new request: make it its own ticket so this one can be closed"
            >
              {splitting === c.id
                ? "Making the ticket…"
                : "New ticket from this"}
            </button>
          )}
        </p>
        {deleteError?.id === c.id && (
          <p className="state-error" role="alert">
            {deleteError.text}
          </p>
        )}
        {editing === c.id ? (
          <CommentEditor
            comment={c}
            onCancel={() => setEditing(null)}
            onSaved={(saved) => {
              setEditing(null);
              onEdited?.(saved);
            }}
          />
        ) : (
          <>
            {(c.marker || (c.attachments ?? []).length > 0) &&
            !c.body.trim() ? null : (
              <RichText
                body={c.body}
                format={c.body_format}
                files={{ ticketId: c.ticket_id, list: c.attachments ?? [] }}
                mentioned={mentions
                  .filter((m) => m.comment_id === c.id)
                  .map((m) => names[m.user_id])
                  .filter((n): n is string => Boolean(n))}
              />
            )}
            <AttachmentList
              ticketId={c.ticket_id}
              files={c.attachments}
              body={c.body}
              format={c.body_format}
              myId={myId}
              canRemoveAny={canRemoveAny}
              onRemoved={onFilesChanged}
            />
          </>
        )}
        {below(c)}
      </li>
    );
  }

  return (
    <ul className="comments">
      {threads(tops).map((t) =>
        t.lead === null ? (
          t.replies.map(item)
        ) : (
          <li key={`thread-${t.lead.id}`} className="thread">
            <ul className="comments">{item(t.lead)}</ul>
            {t.replies.length > 0 && (
              <ul className="comments thread-replies" aria-label="Replies">
                {t.replies.map(item)}
              </ul>
            )}
          </li>
        ),
      )}
    </ul>
  );
}
