// The boxes for writing: edit a comment in place, and reply under a comment.
import { VisibilityOptions } from "./VisibilityOptions";
import { useEffect, useState, type FormEvent } from "react";
import { editComment, listMentionable, postComment } from "../api";
import { stillMentioned } from "../mentions";
import { plainText } from "../richtext";
import { supabase } from "../supabase";
import { VISIBILITY_WORDS, type Comment, type Mentionable, type Role } from "../types";
import { PendingFiles, useUploads } from "./Attachments";
import { RichEditor } from "./RichEditor";

/** Longest comment the server takes (Eh_Feedback_Board::MAX_COMMENT_CHARS). */
export const MAX_COMMENT = 5000;

/** One comment being edited in place: the rich-text box, Save and Cancel. */
export function CommentEditor({
  comment,
  onSaved,
  onCancel,
}: {
  comment: Comment;
  onSaved: (c: Comment) => void;
  onCancel: () => void;
}) {
  const [text, setText] = useState(
    comment.body_format === "md" ? comment.body : "",
  );
  const [touched, setTouched] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const uploads = useUploads(comment.ticket_id);

  async function save(e: FormEvent) {
    e.preventDefault();
    if (!touched && uploads.ids.length === 0) return onCancel();
    const body = touched ? text : comment.body;
    if (!plainText(body, "md").trim())
      return setError("A comment cannot be empty.");
    if (body.length > MAX_COMMENT)
      return setError(`That is too long (at most ${MAX_COMMENT} characters).`);
    setBusy(true);
    setError(null);
    try {
      const format = touched || comment.body_format === "md" ? "md" : "text";
      onSaved(
        uploads.ids.length > 0
          ? await editComment(
              supabase,
              comment.ticket_id,
              comment.id,
              body,
              format,
              uploads.ids,
            )
          : await editComment(
              supabase,
              comment.ticket_id,
              comment.id,
              body,
              format,
            ),
      );
    } catch (err) {
      setError((err as Error).message);
      setBusy(false);
    }
  }

  return (
    <form className="stack comment-edit" onSubmit={(e) => void save(e)}>
      <RichEditor
        id={`edit-${comment.id}`}
        label="Edit your comment"
        initialBody={comment.body}
        initialFormat={comment.body_format === "md" ? "md" : "text"}
        autoFocus
        onChange={(md) => {
          setTouched(true);
          setText(md);
        }}
        files={{
          ticketId: comment.ticket_id,
          upload: uploads.upload,
          known: [...(comment.attachments ?? []), ...uploads.pending],
        }}
      />
      <PendingFiles
        files={uploads.pending.filter(
          (a) => !a.image || !text.includes(`eh-att:${a.id}`),
        )}
        onRemove={(a) => void uploads.remove(a)}
        busy={uploads.busy}
        error={uploads.error}
      />
      <div className="row">
        <button
          type="submit"
          className="btn btn-primary btn-small"
          disabled={busy || uploads.busy}
        >
          {busy ? "Saving…" : "Save"}
        </button>
        <button
          type="button"
          className="btn btn-small"
          disabled={busy}
          onClick={onCancel}
        >
          Cancel
        </button>
      </div>
      {error && (
        <p className="state-error" role="alert">
          {error}
        </p>
      )}
    </form>
  );
}

/**
 * A small reply box under a comment (0.14.0, WordPress edition). The server hangs the reply under
 * the top comment and never makes it more visible than the comment it answers, so a reply to a
 * team-only comment is always team-only (the box says so instead of offering a choice).
 */
export function ReplyBox({
  parent,
  role,
  onPosted,
  onCancel,
}: {
  parent: Comment;
  role: Role;
  onPosted: () => void;
  onCancel: () => void;
}) {
  const ticketId = parent.ticket_id;
  const teamOnlyParent = parent.visibility === "members";
  const [text, setText] = useState("");
  const [visibility, setVisibility] = useState<"members" | "client">(
    role === "member" ? "members" : "client",
  );
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [people, setPeople] = useState<Mentionable[]>([]);
  const [picked, setPicked] = useState<Mentionable[]>([]);
  const uploads = useUploads(ticketId);
  const effective = teamOnlyParent
    ? "members"
    : role === "member"
      ? visibility
      : "client";
  const words = plainText(text, "md");

  // Who can be @mentioned depends on who will see the reply.
  useEffect(() => {
    let cancelled = false;
    listMentionable(supabase, ticketId, effective).then((p) => {
      if (!cancelled) setPeople(p);
    });
    return () => {
      cancelled = true;
    };
  }, [ticketId, effective]);

  async function submit(e: FormEvent) {
    e.preventDefault();
    if ((!words.trim() && uploads.ids.length === 0) || uploads.busy) return;
    const body = text.trim();
    if (body.length > MAX_COMMENT)
      return setError(`That is too long (at most ${MAX_COMMENT} characters).`);
    setBusy(true);
    setError(null);
    try {
      const allowed = new Set(people.map((p) => p.user_id));
      const ids = stillMentioned(words, picked).filter((id) => allowed.has(id));
      await postComment(
        supabase,
        ticketId,
        body,
        effective,
        ids,
        "md",
        uploads.ids,
        parent.id,
      );
      uploads.clear();
      onPosted();
    } catch (err) {
      setError((err as Error).message);
      setBusy(false);
    }
  }

  return (
    <form className="stack comment-reply" onSubmit={(e) => void submit(e)}>
      <RichEditor
        id={`reply-${parent.id}`}
        label="Your reply"
        placeholder="Reply…"
        autoFocus
        onChange={setText}
        mentions={{
          people,
          onPick: (p) =>
            setPicked((cur) =>
              cur.some((x) => x.user_id === p.user_id) ? cur : [...cur, p],
            ),
        }}
        files={{ ticketId, upload: uploads.upload, known: uploads.pending }}
      />
      <PendingFiles
        files={uploads.pending.filter(
          (a) => !a.image || !text.includes(`eh-att:${a.id}`),
        )}
        onRemove={(a) => void uploads.remove(a)}
        busy={uploads.busy}
        error={uploads.error}
      />
      <div className="compose-row">
        {teamOnlyParent ? (
          <p className="muted small">{VISIBILITY_WORDS.members}, like the comment it answers.</p>
        ) : role === "member" ? (
          <>
            <label htmlFor={`reply-vis-${parent.id}`} className="sr-only">
              Who can see this reply
            </label>
            <select
              id={`reply-vis-${parent.id}`}
              value={visibility}
              onChange={(e) =>
                setVisibility(e.target.value as "members" | "client")
              }
            >
              <VisibilityOptions />
            </select>
          </>
        ) : null}
        <button
          type="submit"
          className="btn btn-primary btn-small"
          disabled={
            busy || uploads.busy || (!words.trim() && uploads.ids.length === 0)
          }
        >
          {busy ? "Posting…" : "Post reply"}
        </button>
        <button
          type="button"
          className="btn btn-small"
          disabled={busy}
          onClick={onCancel}
        >
          Cancel
        </button>
      </div>
      {error && (
        <p className="state-error" role="alert">
          {error}
        </p>
      )}
    </form>
  );
}
