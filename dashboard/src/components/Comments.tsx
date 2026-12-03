import { VisibilityOptions } from "./VisibilityOptions";
import { useCallback, useEffect, useMemo, useRef, useState, type ChangeEvent, type FormEvent } from "react";
import { useLive } from "../live";
import { listComments, listMentionable, listMentions, postComment, splitComment } from "../api";
import { useAuth } from "../auth";
import { isWp } from "../edition";
import { filterSuggestions, insertMention, mentionQuery, stillMentioned } from "../mentions";
import { plainText } from "../richtext";
import { supabase } from "../supabase";
import { type Comment, type Mention, type Mentionable, type Role, type Ticket } from "../types";
import { PendingFiles, useUploads } from "./Attachments";
import { RichEditor } from "./RichEditor";
import { ErrorBox, Loading } from "./States";
import { MAX_COMMENT } from "./CommentForms";
import { CommentList } from "./CommentList";

/**
 * Members choose who sees a comment (team only by default, the safe choice). Clients always post
 * comments everyone on the project can see; the database refuses anything else from them, and
 * never sends team-only comments to clients. Typing "@" offers only the people who can see this
 * ticket (and, for a team-only comment, only the team): the database decides who that is.
 * WordPress edition: comments are written in a small rich-text box and can be edited later.
 */
export function Comments({
  ticketId,
  role,
  names,
  onPosted,
  onSplit,
  reloadKey = 0,
}: {
  ticketId: string;
  role: Role;
  names?: Record<string, string>;
  onPosted?: () => void;
  /** Changes when a handoff step was saved: load again to show its marker. */
  reloadKey?: number;
  /** A new ticket was made from a comment (WordPress edition). */
  onSplit?: (made: Ticket) => void;
}) {
  const { session } = useAuth();
  const myId = session?.user.id ?? null;
  const [comments, setComments] = useState<Comment[] | null>(null);
  const [mentions, setMentions] = useState<Mention[]>([]);
  const [error, setError] = useState<string | null>(null);
  const [text, setText] = useState("");
  const [editorKey, setEditorKey] = useState(0);
  const [visibility, setVisibility] = useState<"members" | "client">(
    role === "member" ? "members" : "client",
  );
  const [busy, setBusy] = useState(false);
  const [postError, setPostError] = useState<string | null>(null);
  const [splitting, setSplitting] = useState<string | null>(null);
  const [splitNote, setSplitNote] = useState<{
    ok: boolean;
    text: string;
  } | null>(null);
  const [people, setPeople] = useState<Mentionable[]>([]);
  const [picked, setPicked] = useState<Mentionable[]>([]);
  const [query, setQuery] = useState<{ query: string; start: number } | null>(
    null,
  );
  const area = useRef<HTMLTextAreaElement>(null);
  const uploads = useUploads(ticketId);
  const effectiveVisibility = role === "member" ? visibility : "client";
  // What the person wrote, as words (the rich-text box gives Markdown).
  const words = isWp ? plainText(text, "md") : text;

  const load = useCallback(() => {
    setError(null);
    listComments(supabase, ticketId)
      .then(async (list) => {
        setComments(list);
        setMentions(
          await listMentions(
            supabase,
            list.map((c) => c.id),
          ),
        );
      })
      .catch((e: Error) => setError(e.message));
  }, [ticketId]);
  useEffect(load, [load, reloadKey]);

  // Live updates: new and edited comments from others appear without a reload. Not while this
  // person is posting; an unchanged list is left alone (no flicker, open edit boxes stay open).
  const shown = useRef("");
  useEffect(() => {
    shown.current = JSON.stringify(comments);
  }, [comments]);
  const refreshQuietly = useCallback(async () => {
    const list = await listComments(supabase, ticketId);
    if (JSON.stringify(list) === shown.current) return;
    const m = await listMentions(
      supabase,
      list.map((c) => c.id),
    );
    setComments(list);
    setMentions(m);
  }, [ticketId]);
  useLive(
    refreshQuietly,
    comments !== null && !error && !busy && splitting === null,
  );

  // The list depends on who can see a comment like this one.
  useEffect(() => {
    let cancelled = false;
    listMentionable(supabase, ticketId, effectiveVisibility).then((p) => {
      if (!cancelled) setPeople(p);
    });
    return () => {
      cancelled = true;
    };
  }, [ticketId, effectiveVisibility]);

  const suggestions = useMemo(
    () => (query ? filterSuggestions(people, query.query) : []),
    [people, query],
  );

  function onType(e: ChangeEvent<HTMLTextAreaElement>) {
    setText(e.target.value);
    setQuery(mentionQuery(e.target.value.slice(0, e.target.selectionStart)));
  }

  function pick(p: Mentionable) {
    if (!query || !area.current) return;
    const next = insertMention(
      text,
      area.current.selectionStart,
      query.start,
      p.display_name,
    );
    setText(next.text);
    setPicked((cur) =>
      cur.some((x) => x.user_id === p.user_id) ? cur : [...cur, p],
    );
    setQuery(null);
    requestAnimationFrame(() => {
      area.current?.focus();
      area.current?.setSelectionRange(next.cursor, next.cursor);
    });
  }

  async function split(c: Comment) {
    if (
      !window.confirm(
        "Make a new ticket from this comment? It goes to the first column with the same page, and both tickets are linked.",
      )
    )
      return;
    setSplitting(c.id);
    setSplitNote(null);
    try {
      const made = await splitComment(supabase, ticketId, c.id);
      setSplitNote({
        ok: true,
        text: `Made ${made.code ?? "a new ticket"} from the comment.`,
      });
      load();
      onSplit?.(made);
    } catch (err) {
      setSplitNote({ ok: false, text: (err as Error).message });
    } finally {
      setSplitting(null);
    }
  }

  async function submit(e: FormEvent) {
    e.preventDefault();
    const body = text.trim();
    const files = isWp ? uploads.ids : [];
    if ((!words.trim() && files.length === 0) || !myId || uploads.busy) return;
    if (isWp && body.length > MAX_COMMENT) {
      setPostError(`That is too long (at most ${MAX_COMMENT} characters).`);
      return;
    }
    setBusy(true);
    setPostError(null);
    try {
      // Only people still named in the text, and only those the list offered for this visibility.
      const allowed = new Set(people.map((p) => p.user_id));
      const ids = stillMentioned(words, picked).filter((id) => allowed.has(id));
      if (files.length > 0)
        await postComment(
          supabase,
          ticketId,
          body,
          effectiveVisibility,
          ids,
          "md",
          files,
        );
      else
        await postComment(
          supabase,
          ticketId,
          body,
          effectiveVisibility,
          ids,
          isWp ? "md" : "text",
        );
      uploads.clear();
      setText("");
      setPicked([]);
      setQuery(null);
      setEditorKey((k) => k + 1); // A fresh, empty box.
      load();
      onPosted?.();
    } catch (err) {
      setPostError((err as Error).message);
    } finally {
      setBusy(false);
    }
  }

  const realCount = (comments ?? []).filter((c) => !c.marker).length;
  return (
    <section aria-label="Comments" className="tk-comments">
      <h3>
        {/* Step cards are not comments: they do not count (0.14.2). */}
        Comments{realCount > 0 ? ` (${realCount})` : ""}
      </h3>
      {error ? (
        <ErrorBox message={error} onRetry={load} />
      ) : !comments ? (
        <Loading what="Loading comments" />
      ) : (
        <CommentList
          comments={comments}
          myId={myId}
          names={names}
          mentions={mentions}
          splitting={splitting}
          canRemoveAny={role === "member"}
          onFilesChanged={load}
          onDeleted={() => {
            load();
            onPosted?.();
          }}
          role={role}
          onReplied={() => {
            load();
            onPosted?.();
          }}
          onSplit={(c) => void split(c)}
          onEdited={(saved) => {
            setComments((cur) =>
              cur
                ? cur.map((c) => (c.id === saved.id ? { ...c, ...saved } : c))
                : cur,
            );
            onPosted?.();
          }}
        />
      )}
      {splitNote && (
        <p
          className={splitNote.ok ? "notice-ok" : "state-error"}
          role={splitNote.ok ? "status" : "alert"}
        >
          {splitNote.text}
        </p>
      )}
      <form onSubmit={submit} className="comment-compose">
        {isWp ? (
          <RichEditor
            key={editorKey}
            id="new-comment"
            label="Add a comment"
            placeholder={
              comments?.some((c) => c.marker) ? "Reply…" : "Write a comment…"
            }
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
        ) : (
          <>
            <label htmlFor="new-comment">Add a comment</label>
            <textarea
              id="new-comment"
              ref={area}
              rows={3}
              maxLength={20000}
              value={text}
              onChange={onType}
              onKeyDown={(e) => {
                if (e.key === "Escape" && query) {
                  e.stopPropagation(); // close the suggestions, not the ticket
                  setQuery(null);
                }
              }}
            />
            {suggestions.length > 0 && (
              <div
                className="suggest"
                role="group"
                aria-label="People you can mention"
              >
                {suggestions.map((p) => (
                  <button
                    key={p.user_id}
                    type="button"
                    className="btn btn-small"
                    onClick={() => pick(p)}
                  >
                    {p.display_name}
                    {p.role === "client" ? " (client)" : ""}
                  </button>
                ))}
              </div>
            )}
          </>
        )}
        {isWp && (
          <PendingFiles
            files={uploads.pending.filter(
              (a) => !a.image || !text.includes(`eh-att:${a.id}`),
            )}
            onRemove={(a) => void uploads.remove(a)}
            busy={uploads.busy}
            error={uploads.error}
          />
        )}
        {people.length > 0 && (
          <p className="muted small">
            Type @ to mention someone who can see this ticket.
          </p>
        )}
        <div className="compose-row">
          {role === "member" ? (
            <>
              <label htmlFor="comment-vis" className="sr-only">
                Who can see this comment
              </label>
              <select
                id="comment-vis"
                value={visibility}
                onChange={(e) =>
                  setVisibility(e.target.value as "members" | "client")
                }
              >
                <VisibilityOptions />
              </select>
            </>
          ) : (
            <p className="muted small">
              The team will see your comment, and so will anyone else who can
              see this ticket.
            </p>
          )}
          <button
            type="submit"
            className="btn btn-primary btn-small"
            disabled={
              busy ||
              uploads.busy ||
              (!words.trim() && (!isWp || uploads.ids.length === 0))
            }
          >
            {busy ? "Posting…" : "Post comment"}
          </button>
        </div>
        {postError && (
          <p className="state-error" role="alert">
            {postError}
          </p>
        )}
      </form>
    </section>
  );
}
