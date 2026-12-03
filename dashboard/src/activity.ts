// Plain-language lines for the ticket history and the notification bell. Everything returned is
// plain text; the screens show it as React text, never as HTML. The names and values come from
// the database or from people, so they are untrusted.
import { NEXT_ACTION_LABEL, VISIBILITY_WORDS, type Activity, type Column, type NextAction, type Notification, type TicketType } from './types';

export type DescribeContext = {
  columns: Column[];
  types?: TicketType[];
  /** user id -> display name */
  names: Record<string, string>;
  myId?: string | null;
};

const PRIORITY: Record<string, string> = { low: 'Low', normal: 'Normal', high: 'High', urgent: 'Urgent' };

const str = (v: unknown): string | null => (typeof v === 'string' && v ? v : null);

function who(id: string | null, ctx: DescribeContext): string {
  if (!id) return 'The system';
  if (ctx.myId && id === ctx.myId) return 'You';
  return ctx.names[id] ?? 'Someone';
}

function person(v: unknown, ctx: DescribeContext): string {
  const id = str(v);
  if (!id) return 'nobody';
  if (ctx.myId && id === ctx.myId) return 'you';
  return ctx.names[id] ?? 'someone';
}

/** The code of a linked ticket in the history (the server only sends ones you may see). */
function ref(v: unknown): string {
  const code = v && typeof v === 'object' ? (v as Record<string, unknown>).code : null;
  return typeof code === 'string' && code ? code : 'another ticket';
}

/** "Sam moved this to Done". */
export function describeActivity(a: Activity, ctx: DescribeContext): string {
  const actor = who(a.actor_id, ctx);
  const column = (v: unknown) => ctx.columns.find((c) => c.id === v)?.name ?? 'another column';
  switch (a.action) {
    case 'created':
      return a.actor_id ? `${actor} created this ticket` : 'Feedback came in from the website';
    case 'column_id':
      return `${actor} moved this to ${column(a.to_value)}`;
    case 'signoff':
      if (a.to_value === 'approved') return `${actor} approved this`;
      if (a.to_value === 'reopened') return `${actor} reopened this`;
      if (a.to_value === 'pending') return 'Waiting for the client to approve or reopen';
      return `${actor} cleared the sign-off`;
    case 'priority':
      return `${actor} set the priority to ${PRIORITY[String(a.to_value)] ?? 'a new value'}`;
    case 'assignee_id':
      return a.to_value ? `${actor} assigned this to ${person(a.to_value, ctx)}` : `${actor} took the assignee off`;
    case 'reviewer_id':
      return a.to_value ? `${actor} asked ${person(a.to_value, ctx)} to review this` : `${actor} cleared the reviewer`;
    case 'next_action': {
      const label = NEXT_ACTION_LABEL[String(a.to_value) as NextAction];
      return label ? `${actor} set the next step to “${label}”` : `${actor} cleared the next step`;
    }
    case 'due_date':
      return a.to_value ? `${actor} set the deadline to ${str(a.to_value) ?? 'a new date'}` : `${actor} removed the deadline`;
    case 'visibility':
      return a.to_value === 'members' ? `${actor} set who can see it to “${VISIBILITY_WORDS.members}”` : `${actor} set who can see it to “${VISIBILITY_WORDS.client}”`;
    case 'type_id':
      return `${actor} changed the type to ${ctx.types?.find((t) => t.id === a.to_value)?.name ?? 'another type'}`;
    case 'title':
      return `${actor} changed the title`;
    case 'body':
      return `${actor} edited the text`;
    case 'text_edit':
      return `${actor} edited the request`;
    case 'title_edit':
      return `${actor} edited the title`;
    case 'split_into':
      return `${actor} made ${ref(a.to_value)} from a comment`;
    case 'split_from':
      return `${actor} made this ticket from a comment on ${ref(a.to_value)}`;
    case 'comment_edit':
      return `${actor} edited a comment`;
    case 'custom_fields':
      return `${actor} edited the answers`;
    case 'content_before':
    case 'content_after':
      return `${actor} edited the text change`;
    case 'page_url':
      return a.to_value ? `${actor} changed the page to ${str(a.to_value)}` : `${actor} removed the page`;
    case 'target_id':
      return `${actor} changed the page this belongs to`;
    case 'archived_at':
      if (a.to_value) return a.actor_id ? `${actor} archived this` : 'Archived automatically';
      return `${actor} brought this back from the archive`;
    case 'tag_added':
      return `${actor} added the tag “${str(a.to_value) ?? 'a tag'}”`;
    case 'tag_removed':
      return `${actor} removed the tag “${str(a.from_value) ?? 'a tag'}”`;
    default:
      return `${actor} changed ${a.action.replace(/_id$/, '').replace(/_/g, ' ')}`;
  }
}

/** One side of a text edit in the history (WordPress edition): the text and its format, or null. */
export function editSide(v: unknown): { text: string; format: 'text' | 'md' } | null {
  if (!v || typeof v !== 'object') return null;
  const o = v as Record<string, unknown>;
  if (typeof o.text !== 'string') return null;
  return { text: o.text, format: o.format === 'md' ? 'md' : 'text' };
}

/** The bell: one line per notification. */
export function describeNotification(n: Notification, names: Record<string, string>): string {
  const label = n.ticket?.project ? `${n.ticket.project.ticket_prefix}-${n.ticket.number}` : 'a ticket';
  const by = n.actor_id ? (names[n.actor_id] ?? 'Someone') : null;
  const sub = by ?? 'Someone';
  switch (n.kind) {
    case 'assigned':
      return `${sub} assigned ${label} to you`;
    case 'review_requested':
      return `${sub} asked you to review ${label}`;
    case 'mentioned':
      return `${sub} mentioned you on ${label}`;
    case 'approved':
      return `${sub} approved ${label}`;
    case 'reopened':
      return `${sub} reopened ${label}`;
    case 'new_client_ticket':
      return by ? `New feedback from ${by}: ${label}` : `New feedback: ${label}`;
    case 'comment':
      return `${sub} commented on ${label}`;
    default:
      return `Update on ${label}`;
  }
}
