import { ACTION_CHOICES, ACTION_WORDS, VISIBILITY_ORDER, VISIBILITY_WORDS } from '../../shared/words';
// Shapes of the rows we read. Only the columns the dashboard asks for.

export type Workspace = { id: string; name: string };

export type Project = {
  id: string;
  workspace_id: string;
  name: string;
  public_key: string;
  ticket_prefix: string;
  allowed_domains: string[];
  client_visibility: 'own' | 'all_clients';
  /** Done tickets leave the board after this many days (null = never). */
  archive_after_days: number | null;
};

/** What the signed-in person is on a project. Only decides what the screen offers: the database enforces it. */
export type Role = 'member' | 'client';

export type Person = { user_id: string; display_name: string; role: Role; email: string | null };

export type Invite = { id: string; email: string; role: Role; created_at: string; expires_at: string };

export type Signoff = 'pending' | 'approved' | 'reopened' | null;

/** A stage that holds several columns, e.g. "Review". Members manage them; clients only see them. */
export type ColumnGroup = {
  id: string;
  project_id: string;
  name: string;
  position: number;
  collapsed_default: boolean;
};

/** One person's own choice for a group: folded or not, and when they last looked at it. */
export type GroupPref = { group_id: string; collapsed: boolean; seen_at: string };

export type Column = {
  id: string;
  project_id: string;
  group_id: string | null;
  name: string;
  position: number;
  is_done: boolean;
  /** WordPress edition (0.13.5): nothing needs doing here (e.g. "Resources"), so tickets show no Next step. */
  no_action?: boolean;
  /**
   * WordPress edition (0.15.0): the fixed stage. 'new' and 'review' are one column each; 'work' is the
   * team's own columns ("In progress"); 'done' are the Done columns; 'notes' (0.15.1) are the open
   * "No action needed" columns, shown after Done as "Notes & resources". Missing: no fixed stages (hosted).
   */
  stage?: ColumnStage;
};

export type ColumnStage = 'new' | 'work' | 'review' | 'done' | 'notes';

// What a card on the board needs (the list query leaves out the heavy capture columns).
export type TicketSummary = {
  id: string;
  project_id: string;
  number: number;
  column_id: string;
  type_id: string;
  position: number;
  title: string | null;
  body: string;
  /** WordPress edition: 'md' = written in the board's rich-text editor (see richtext.ts); anything else is plain text. */
  body_format?: 'text' | 'md';
  priority: 'low' | 'normal' | 'high' | 'urgent';
  assignee_id: string | null;
  reviewer_id: string | null;
  /** WordPress edition: what the assignee should do next (the "Next step" box); missing or null = not chosen. */
  next_action?: NextAction | null;
  due_date: string | null;
  signoff: Signoff;
  visibility: 'members' | 'client';
  guest_name: string | null;
  screenshot_key: string | null;
  /** WordPress edition (W4b): 'yes' when the ticket has a screen recording. The file stays on the server. */
  recording_key?: string | null;
  /** WordPress edition (0.13.0): files on the ticket's own text (only in the full ticket). */
  attachments?: Attachment[];
  page_url: string | null;
  /** WordPress edition: the card's quick tech line. */
  browser?: string | null;
  os?: string | null;
  viewport_w?: number | null;
  viewport_h?: number | null;
  archived_at: string | null;
  created_at: string;
};

export type Ticket = TicketSummary & {
  reporter_id: string | null;
  /** WordPress edition: when the ticket's text was last edited (null = never). */
  edited_at?: string | null;
  /** WordPress edition: may the viewer edit the text (the server checks again when saving). */
  can_edit_text?: boolean;
  /** WordPress edition: the ticket this one was made from, and the tickets made from its comments (only those you may see). */
  split_from?: TicketRef | null;
  split_into?: TicketRef[];
  /** WordPress edition (0.11.0): who checks the fix (chosen reviewer, else the reporter, else the assignee). */
  review_by?: string | null;
  /** WordPress edition (0.11.0): the big buttons this person gets now (the server checks again). */
  review_actions?: ReviewAction[];
  /** WordPress edition (0.12.0): the handoff buttons this person gets now (the server checks again). */
  step_actions?: StepDecision[];
  /** WordPress edition (0.12.0): who set the current step (it comes back to them when it is done). */
  step_by?: string | null;
  element_selector: string | null;
  pin_x: number | null;
  pin_y: number | null;
  viewport_w: number | null;
  viewport_h: number | null;
  screen_w: number | null;
  screen_h: number | null;
  device_pixel_ratio: number | null;
  browser: string | null;
  browser_version: string | null;
  os: string | null;
  device: string | null;
  console_errors: unknown;
  capture_status: string;
  capture_reason: string | null;
  /** Answers to the ticket type's questions (key -> text). Untrusted: shown as plain text. */
  custom_fields: Record<string, unknown> | null;
  /** Content change tickets: the text before and after, and whether the page changed it by itself. */
  content_before: string | null;
  content_after: string | null;
  content_dynamic: boolean;
  /** WordPress build only: the ticket's short code (#142) and its copy-paste link on the site itself. */
  code?: string;
  link?: string;
  /** WordPress build, team only: a guest's name and email. */
  contact?: { name: string; email: string } | null;
};

/** "Ready for review" (assignee), "Done" and "Needs more work" (reviewer). */
export type ReviewAction = 'ready' | 'approve' | 'rework';

/**
 * 0.12.0 handoffs: the team hands the ticket to someone with an action; that person says Done
 * (or, a client, "needs changes"); it goes back to whoever handed it over, who hands it on or closes it.
 */
export type StepDecision = 'handoff' | 'done' | 'changes' | 'close';

/** A step left in the conversation (plain data, shown as a line above the note). */
export type Marker = { kind: 'handoff' | 'done' | 'changes' | 'closed'; to: string | null; action: NextAction | null };

/** Another ticket, as a link: its id, short code (#15) and short link on the site. */
export type TicketRef = { id: string; code: string; link: string; number?: number };

export type Comment = {
  id: string;
  ticket_id: string;
  author_id: string | null;
  body: string;
  /** WordPress edition: 'md' = rich text (see richtext.ts); anything else is plain text. */
  body_format?: 'text' | 'md';
  visibility: 'members' | 'client';
  /**
   * WordPress edition (0.14.0): the top comment this one replies to (one level deep), or null.
   * It may name a comment that was deleted since (shown as "deleted comment").
   */
  parent_id?: string | null;
  /** WordPress edition: when it was last edited (null = never). */
  edited_at?: string | null;
  /** WordPress edition: may the viewer edit it (the server checks again when saving). */
  can_edit?: boolean;
  /** WordPress edition: may the viewer make a new ticket from it (the server checks again). */
  can_split?: boolean;
  /** WordPress edition (0.13.3): may the viewer delete it (the server checks again). Never step markers. */
  can_delete?: boolean;
  /** WordPress edition (0.12.0): this comment marks a step (handoff, done, changes, closed). */
  marker?: Marker | null;
  /** WordPress edition (0.13.0): files on this comment (as private as the comment). */
  attachments?: Attachment[];
  created_at: string;
};

/**
 * WordPress edition (0.13.0): a file on a ticket's text or a comment. The file itself only ever
 * comes from the plugin's protected route (api.attachmentUrl), never from a public address.
 */
export type Attachment = {
  id: string;
  /** The original file name, cleaned by the server. Shown as plain text. */
  name: string;
  /** Its real type (checked by the server from the bytes). */
  type: string;
  size: number;
  /** A picture: may be shown inside the text. */
  image: boolean;
  uploader_id: string | null;
};

export type Activity = {
  id: number;
  ticket_id: string;
  actor_id: string | null;
  action: string;
  from_value: unknown;
  to_value: unknown;
  at: string;
};

export type TypeField = { key: string; label: string; hint?: string };

/** The fixed "what to do" list (server: Eh_Feedback_Board::NEXT_ACTIONS). */
export const NEXT_ACTIONS = ['fix', 'check', 'reply', 'decide', 'write', 'review', 'plan'] as const;
export type NextAction = (typeof NEXT_ACTIONS)[number];
/** The words live in shared/words.ts so the board and the widget always match. */
export const NEXT_ACTION_LABEL: Record<NextAction, string> = ACTION_WORDS;
export { VISIBILITY_WORDS, VISIBILITY_ORDER };
/** What the pickers offer (0.13.6): four short words. The others stay valid for older tickets. */
export const NEXT_ACTION_CHOICES: readonly NextAction[] = ACTION_CHOICES;
/** The one wording of a task everywhere (box, step cards, board cards, pickers): one word, "Review" (owner, 2026-12-02). */
export const actionText = (a: NextAction) => ACTION_WORDS[a];
/** The choices, plus the ticket's current action if it is an older one (so it still shows). */
export const nextActionChoices = (current?: NextAction | null): NextAction[] =>
  current && !NEXT_ACTION_CHOICES.includes(current) ? [...NEXT_ACTION_CHOICES, current] : [...NEXT_ACTION_CHOICES];

export type TicketType = { id: string; key: string; name: string; icon: string | null; fields: TypeField[] };

export type Tag = { id: string; project_id: string; name: string };

export type TicketTag = { ticket_id: string; tag_id: string };

/** Who may be @mentioned on a ticket (the database already left out anyone who cannot see it). */
export type Mentionable = { user_id: string; display_name: string; role: Role };

export type Mention = { comment_id: string; user_id: string };

export type NotificationKind = 'assigned' | 'review_requested' | 'mentioned' | 'approved' | 'reopened' | 'new_client_ticket' | 'comment';

export type Notification = {
  id: string;
  kind: NotificationKind | string;
  created_at: string;
  read_at: string | null;
  actor_id: string | null;
  ticket_id: string | null;
  ticket: { number: number; title: string | null; body: string; body_format?: 'text' | 'md'; project_id: string; project: { ticket_prefix: string; name: string } | null } | null;
};
