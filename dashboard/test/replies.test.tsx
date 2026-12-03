// Replies to comments (0.14.0, WordPress edition): each reply hangs under its top comment, one
// level deep; step markers still group the conversation; a deleted top comment shows as
// "Deleted comment" with its replies kept. The Reply link opens a small box; a reply to a
// team-only comment is always team-only (the server forces it too).
import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";
import type { Comment } from "../src/types";

const api = vi.hoisted(() => ({
  ApiError: class ApiError extends Error {},
  postComment: vi.fn(),
  listMentionable: vi.fn(),
  deleteComment: vi.fn(),
  editComment: vi.fn(),
  listComments: vi.fn(),
  listMentions: vi.fn(),
  splitComment: vi.fn(),
  uploadAttachment: vi.fn(),
  deleteAttachment: vi.fn(),
  attachmentUrl: vi.fn(() => ""),
}));
vi.mock("../src/api", () => api);
vi.mock("../src/supabase", () => ({ supabase: {} }));
vi.mock("../src/edition", async (orig) => ({
  ...(await orig<typeof import("../src/edition")>()),
  isWp: true,
}));

const { CommentList } = await import("../src/components/CommentList");
const { nestReplies, threads } = await import("../src/comment-threads");

const c = (id: string, more: Partial<Comment> = {}): Comment => ({
  id,
  ticket_id: "t1",
  author_id: "m1",
  body: id,
  body_format: "text",
  visibility: "client",
  created_at: "2026-12-02T10:00:00Z",
  marker: null,
  parent_id: null,
  ...more,
});
const names = { m1: "Mia Member", c1: "Casey Client" };

beforeEach(() => {
  api.postComment.mockReset();
  api.postComment.mockResolvedValue(undefined);
  api.listMentionable.mockReset();
  api.listMentionable.mockResolvedValue([]);
});

describe("nesting", () => {
  it("puts replies under their top comment and keeps the step grouping", () => {
    const list = [
      c("early"),
      c("assign", { marker: { kind: "handoff", to: "m1", action: "fix" } }),
      c("question"),
      c("answer", { parent_id: "question" }),
      c("other"),
      c("thanks", { parent_id: "question" }),
    ];
    const { tops, repliesOf } = nestReplies(list);
    expect(tops.map((t) => t.id)).toEqual([
      "early",
      "assign",
      "question",
      "other",
    ]);
    expect(repliesOf.get("question")?.map((r) => r.id)).toEqual([
      "answer",
      "thanks",
    ]);
    expect(
      threads(tops).map((t) => [
        t.lead?.id ?? null,
        t.replies.map((r) => r.id),
      ]),
    ).toEqual([
      [null, ["early"]],
      ["assign", ["question", "other"]],
    ]);

    const { container } = render(
      <CommentList
        myId="m1"
        names={names}
        comments={list}
        onReplied={() => undefined}
      />,
    );
    const nested = container.querySelectorAll(".comment-replies");
    expect(nested).toHaveLength(1);
    expect(
      [...nested[0]!.querySelectorAll(":scope > .comment")].map(
        (li) => li.textContent,
      ),
    ).toEqual([
      expect.stringContaining("answer"),
      expect.stringContaining("thanks"),
    ]);
    // The replies sit inside the comment they answer, not beside it.
    expect(nested[0]!.closest(".comment")?.textContent).toContain("question");
  });

  it("a reply to a reply (older data) still sits one level deep under the top", () => {
    const { tops, repliesOf } = nestReplies([
      c("top"),
      c("r1", { parent_id: "top" }),
      c("r2", { parent_id: "r1" }),
    ]);
    expect(tops.map((t) => t.id)).toEqual(["top"]);
    expect(repliesOf.get("top")?.map((r) => r.id)).toEqual(["r1", "r2"]);
  });

  it('shows "Deleted comment" above the replies of a deleted comment, with no Reply link on it', () => {
    const list = [
      c("before"),
      c("orphan1", { parent_id: "gone" }),
      c("after"),
      c("orphan2", { parent_id: "gone" }),
    ];
    const { tops } = nestReplies(list);
    expect(
      tops.map((t) => [t.id, Boolean((t as { deleted?: boolean }).deleted)]),
    ).toEqual([
      ["before", false],
      ["gone", true],
      ["after", false],
    ]);
    const { container } = render(
      <CommentList
        myId="m1"
        names={names}
        comments={list}
        onReplied={() => undefined}
      />,
    );
    const deleted = container.querySelector(".comment-deleted") as HTMLElement;
    expect(deleted.textContent).toContain("Deleted comment");
    expect(
      deleted.querySelectorAll(".comment-replies > .comment"),
    ).toHaveLength(2);
    expect(deleted.querySelector(":scope > .comment-head button")).toBeNull();
  });
});

describe("the reply box", () => {
  it("Reply opens a box under the comment and posts a reply to it", async () => {
    const onReplied = vi.fn();
    render(
      <CommentList
        myId="m1"
        names={names}
        comments={[c("question", { author_id: "c1" })]}
        role="member"
        onReplied={onReplied}
      />,
    );
    fireEvent.click(
      screen.getByRole("button", { name: /Reply to the comment/ }),
    );
    const box = document.getElementById("reply-question") as HTMLElement;
    expect(box.getAttribute("contenteditable")).toBe("true");
    expect(
      screen.queryByRole("button", { name: /Reply to the comment/ }),
    ).toBeNull();
    box.replaceChildren(document.createTextNode("On it"));
    fireEvent.input(box);
    fireEvent.change(screen.getByLabelText("Who can see this reply"), {
      target: { value: "client" },
    });
    fireEvent.click(screen.getByRole("button", { name: "Post reply" }));
    await waitFor(() => expect(onReplied).toHaveBeenCalled());
    expect(api.postComment).toHaveBeenCalledWith(
      {},
      "t1",
      "On it",
      "client",
      [],
      "md",
      [],
      "question",
    );
    expect(document.getElementById("reply-question")).toBeNull();
  });

  it("a reply to a team-only comment is team-only, with no choice offered", async () => {
    render(
      <CommentList
        myId="m1"
        names={names}
        comments={[c("secret", { visibility: "members" })]}
        role="member"
        onReplied={() => undefined}
      />,
    );
    fireEvent.click(
      screen.getByRole("button", { name: /Reply to the comment/ }),
    );
    expect(screen.queryByLabelText("Who can see this reply")).toBeNull();
    expect(
      screen.getByText("Internal, like the comment it answers."),
    ).toBeTruthy();
    await waitFor(() =>
      expect(api.listMentionable).toHaveBeenCalledWith({}, "t1", "members"),
    );
    const box = document.getElementById("reply-secret") as HTMLElement;
    box.replaceChildren(document.createTextNode("Noted"));
    fireEvent.input(box);
    fireEvent.click(screen.getByRole("button", { name: "Post reply" }));
    await waitFor(() => expect(api.postComment).toHaveBeenCalled());
    expect(api.postComment.mock.calls[0]?.[3]).toBe("members");
  });

  it("a client replies to everyone, and Cancel closes the box without posting", () => {
    render(
      <CommentList
        myId="c1"
        names={names}
        comments={[c("question")]}
        role="client"
        onReplied={() => undefined}
      />,
    );
    fireEvent.click(
      screen.getByRole("button", { name: /Reply to the comment/ }),
    );
    expect(screen.queryByLabelText("Who can see this reply")).toBeNull();
    fireEvent.click(screen.getByRole("button", { name: "Cancel" }));
    expect(document.getElementById("reply-question")).toBeNull();
    expect(api.postComment).not.toHaveBeenCalled();
  });

  it("shows the error and keeps the box when the server refuses", async () => {
    api.postComment.mockRejectedValue(
      new Error("That comment is no longer there, so you cannot reply to it."),
    );
    const onReplied = vi.fn();
    render(
      <CommentList
        myId="m1"
        names={names}
        comments={[c("question")]}
        role="member"
        onReplied={onReplied}
      />,
    );
    fireEvent.click(
      screen.getByRole("button", { name: /Reply to the comment/ }),
    );
    const box = document.getElementById("reply-question") as HTMLElement;
    box.replaceChildren(document.createTextNode("Hi"));
    fireEvent.input(box);
    fireEvent.click(screen.getByRole("button", { name: "Post reply" }));
    expect((await screen.findByRole("alert")).textContent).toContain(
      "no longer there",
    );
    expect(onReplied).not.toHaveBeenCalled();
    expect(document.getElementById("reply-question")).not.toBeNull();
  });

  it("Reply on step markers too (0.14.1), and none without a reply handler", () => {
    const list = [
      c("assign", { marker: { kind: "handoff", to: "m1", action: "fix" } }),
      c("note"),
    ];
    const { unmount } = render(
      <CommentList
        myId="m1"
        names={names}
        comments={list}
        onReplied={() => undefined}
      />,
    );
    expect(
      screen.getAllByRole("button", { name: /Reply to the comment/ }),
    ).toHaveLength(2);
    // Only the latest step is current; there is one step here, so nothing is dimmed.
    expect(document.querySelector(".marker-old")).toBeNull();
    unmount();
    render(<CommentList myId="m1" names={names} comments={list} />);
    expect(
      screen.queryByRole("button", { name: /Reply to the comment/ }),
    ).toBeNull();
  });
});
