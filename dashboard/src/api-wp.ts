// WordPress build of api.ts: the same functions, the same order of arguments, but the data comes
// from the plugin's own REST routes on the site (wp-plugin: Eh_Feedback_Board). Chosen when
// building (vite alias, see vite.config.ts), never at run time.
//
// Every call carries the REST nonce and the login cookie. Who may see or change what is decided
// by the server on every request (Eh_Feedback_Permissions); this file only asks. Text from the
// server is shown by the screens as plain text, and error messages come from the lists below,
// never from the server's wording.
//
// The first argument of most functions is the "database handle" the hosted build needs. It is
// ignored here (kept so the screens do not change).
import type { ColumnMove, TicketMove } from './board';
import { wp } from './config-wp';
import type { Activity, Attachment, Column, ColumnGroup, Comment, GroupPref, Invite, Mention, Mentionable, NextAction, Notification, Person, Project, Role, Tag, Ticket, TicketSummary, TicketTag, Workspace } from './types';
import type { BoardData, CodeMatch, TicketFields, TicketPatch } from './api';

export type { BoardData, CodeMatch, TicketFields, TicketPatch };

export class ApiError extends Error {}

type Db = unknown;

const SERVER_CODES: Record<string, string> = {
  login_required: 'Please log in again.',
  rest_cookie_invalid_nonce: 'Your login has expired. Reload the page and try again.',
  no_permission: 'You are not allowed to do that.',
  not_found: 'Not found. It may have been deleted, or you may not have access.',
  rate_limited: 'Too many changes in a short time. Wait a few minutes and try again.',
  column_not_empty: 'Move the tickets out of this column first.',
  last_open_column: 'The board needs at least one open column for new feedback.',
  fixed_column: 'New and Ready for review are fixed stages: they can be renamed, not removed or moved.',
  last_work_column: 'In progress needs at least one column.',
  last_done_column: 'The board needs at least one Done column.',
  not_in_done_column: 'Only tickets in a Done column can be approved or reopened.',
  too_many_columns: 'That is the most columns a board can have.',
  too_many_groups: 'That is the most groups a board can have.',
  too_many_tags: 'That is the most tags there can be (or a ticket can have).',
  tag_exists: 'There is already a tag with that name (capitals do not count).',
  invalid_name: 'Use a name of 1 to 80 characters (tags: up to 40).',
  invalid_body: 'The text is empty or too long.',
  comment_required: 'Say in a few words what still needs work.',
  person_cannot_see: 'That person cannot see this ticket (it is team only).',
  invalid_person: 'Pick someone on the team, or the person who reported it.',
  invalid_title: 'Give the ticket a title (up to 200 characters).',
  invalid_column: 'New tickets go into an open column, not a Done one.',
  invalid_type: 'That kind does not exist on this board.',
  invalid_page_url: 'Use the address of a page on this website (it starts with this site’s address).',
  invalid_mention: 'Someone you mentioned cannot read this comment. Remove the mention or choose who can see the comment.',
  invalid_parent: 'That comment is no longer there, so you cannot reply to it. Reload to see the latest comments.',
  origin_not_allowed: 'This page is not allowed to make that change.',
  // Attachments (0.13.0).
  file_type_not_allowed: 'That kind of file cannot be attached. Use a picture (PNG, JPEG, WebP, GIF), a PDF or a .txt file.',
  file_too_large: 'That file is too large to attach.',
  daily_upload_limit: "You have reached today's upload limit. Please try again tomorrow.",
  empty_upload: 'That file is empty.',
  too_many_attachments: 'That is the most files one comment can have.',
  invalid_attachments: 'A file could not be added. Remove it and attach it again.',
};

const NOT_YET = 'This is not available in the WordPress edition.';

type Failure = { status: number; code: string };

/** Fetches a fresh nonce for a page that was left open a long time (WordPress' own AJAX address, logged-in only). */
async function renewNonce(): Promise<boolean> {
  if (!wp.ajax) return false;
  try {
    const res = await fetch(`${wp.ajax}?action=rest-nonce`, { credentials: 'same-origin' });
    const text = (await res.text()).trim();
    if (!res.ok || !/^[A-Za-z0-9]{6,32}$/.test(text)) return false;
    wp.nonce = text;
    return true;
  } catch {
    return false;
  }
}

/**
 * The full address of a REST path. On sites without pretty permalinks the root is
 * `/index.php?rest_route=/eh-feedback/v1/`, so a path's own `?query` must join with `&`
 * (two `?` made WordPress answer 404 for mentions and picture uploads).
 */
function restUrl(root: string, path: string): string {
  return root.includes('?') ? `${root}${path.replace('?', '&')}` : `${root}${path}`;
}

async function send(method: 'GET' | 'POST', path: string, body: unknown): Promise<Response> {
  const headers: Record<string, string> = { 'X-WP-Nonce': wp.nonce };
  if (body !== undefined) headers['Content-Type'] = 'application/json';
  return fetch(restUrl(wp.root, path), {
    method,
    credentials: 'same-origin',
    headers,
    body: body === undefined ? undefined : JSON.stringify(body),
  });
}

async function failureOf(res: Response): Promise<Failure> {
  let code = '';
  try {
    const data = (await res.json()) as { code?: unknown };
    if (typeof data.code === 'string') code = data.code;
  } catch {
    // not JSON (a proxy's page): the status alone decides
  }
  return { status: res.status, code };
}

/** One call to the plugin. Errors become plain sentences; `fallback` covers anything not on the list. */
async function call<T>(method: 'GET' | 'POST', path: string, body: unknown, fallback: string, allow404 = false): Promise<T | null> {
  let res: Response;
  try {
    res = await send(method, path, body);
    if (res.status === 403) {
      const f = await failureOf(res.clone());
      if (f.code === 'rest_cookie_invalid_nonce' && (await renewNonce())) res = await send(method, path, body);
    }
  } catch {
    throw new ApiError('Could not reach the site. Check your connection and try again.');
  }
  if (res.status === 404 && allow404) return null;
  if (!res.ok) {
    const f = await failureOf(res);
    throw new ApiError(SERVER_CODES[f.code] ?? fallback);
  }
  if (res.status === 204) return null;
  try {
    return (await res.json()) as T;
  } catch {
    throw new ApiError(fallback);
  }
}

async function need<T>(method: 'GET' | 'POST', path: string, body: unknown, fallback: string): Promise<T> {
  const out = await call<T>(method, path, body, fallback);
  if (out === null) throw new ApiError(fallback);
  return out;
}

const id = encodeURIComponent;

// ---------------------------------------------------------------- the site's project

let myRole: Role = 'client';

type ProjectAnswer = { project: Project; role: Role; me: { id: string; name: string } };

async function loadProject(): Promise<ProjectAnswer | null> {
  const out = await call<ProjectAnswer>('GET', 'project', undefined, 'Could not load the project.', true);
  if (out) myRole = out.role === 'member' ? 'member' : 'client';
  return out;
}

/** One site = one project. The id given is ignored: the site decides. */
export async function getProject(_db: Db, _projectId: string): Promise<Project | null> {
  return (await loadProject())?.project ?? null;
}

export async function getMyRole(_db: Db, _project: Project): Promise<Role> {
  await loadProject().catch(() => null); // keep the last known role if this fails
  return myRole;
}

export async function listWorkspaces(_db: Db): Promise<Workspace[]> {
  return [];
}

export async function listProjects(_db: Db, _workspaceId: string): Promise<Project[]> {
  return [];
}

export async function listClientProjects(_db: Db, _userId: string): Promise<Project[]> {
  return [];
}

export async function listMyWorkspaceRoles(_db: Db, _userId: string): Promise<Record<string, string>> {
  return {};
}

export function createProject(_db: Db, _p: { workspace_id: string; name: string; ticket_prefix: string; allowed_domains: string[] }): Promise<Project> {
  return Promise.reject(new ApiError('A WordPress site has one board already.'));
}

export function updateProjectSettings(_db: Db, _id: string, _values: Partial<Pick<Project, 'client_visibility' | 'archive_after_days'>>): Promise<void> {
  return Promise.reject(new ApiError('This setting is on the plugin’s settings page in WordPress (owners only).'));
}

// ---------------------------------------------------------------- board

export async function loadBoard(_db: Db, _projectId: string): Promise<BoardData> {
  const b = await need<Pick<BoardData, 'columns' | 'groups' | 'prefs' | 'types' | 'tickets' | 'tags' | 'unread' | 'comments' | 'total' | 'truncated'> & { ticket_tags?: TicketTag[]; done_week?: number }>(
    'GET',
    'board',
    undefined,
    'Could not load the board.',
  );
  return {
    total: b.total,
    truncated: b.truncated === true,
    columns: b.columns,
    groups: b.groups,
    prefs: b.prefs ?? [],
    tickets: b.tickets,
    types: b.types,
    tags: b.tags ?? [],
    ticketTags: b.ticket_tags ?? [],
    unread: b.unread ?? [],
    comments: Array.isArray(b.comments) ? b.comments : [],
    doneWeek: typeof b.done_week === 'number' ? b.done_week : undefined,
  };
}

export async function saveTicketMoves(_db: Db, moves: TicketMove[]): Promise<void> {
  await need('POST', 'ticket-moves', { moves: moves.map((m) => ({ id: m.id, column_id: m.column_id, position: m.position })) }, 'Could not move the ticket.');
}

export async function saveColumnMoves(_db: Db, moves: ColumnMove[]): Promise<void> {
  await need('POST', 'column-moves', { moves: moves.map((m) => ({ id: m.id, position: m.position })) }, 'Could not reorder the columns.');
}

export function createColumn(_db: Db, _projectId: string, name: string, position: number): Promise<Column> {
  return need<Column>('POST', 'columns/create', { name, position }, 'Could not add the column.');
}

export async function setColumnDone(_db: Db, columnId: string, isDone: boolean): Promise<void> {
  await need('POST', `columns/${id(columnId)}/update`, { is_done: isDone }, 'Could not change the column.');
}

/** 0.13.5: a column for things that need nothing done ("Resources"): Next step is hidden there. */
export async function setColumnNoAction(_db: Db, columnId: string, noAction: boolean): Promise<void> {
  await need('POST', `columns/${id(columnId)}/update`, { no_action: noAction }, 'Could not change the column.');
}

export async function renameColumn(_db: Db, columnId: string, name: string): Promise<void> {
  await need('POST', `columns/${id(columnId)}/update`, { name }, 'Could not rename the column.');
}

export async function deleteColumn(_db: Db, columnId: string): Promise<void> {
  await need('POST', `columns/${id(columnId)}/delete`, {}, 'Could not delete the column. Move its tickets out first.');
}

// ---------------------------------------------------------------- column groups (team manage, everyone folds their own)

export function createGroup(_db: Db, _projectId: string, name: string, position: number): Promise<ColumnGroup> {
  return need<ColumnGroup>('POST', 'groups/create', { name, position }, 'Could not add the group.');
}

export async function renameGroup(_db: Db, groupId: string, name: string): Promise<void> {
  await need('POST', `groups/${id(groupId)}/update`, { name }, 'Could not rename the group.');
}

export async function saveGroupMoves(_db: Db, moves: { id: string; position: number }[]): Promise<void> {
  await need('POST', 'group-moves', { moves: moves.map((m) => ({ id: m.id, position: m.position })) }, 'Could not reorder the groups.');
}

/** Its columns are kept: the server makes them ungrouped. */
export async function deleteGroup(_db: Db, groupId: string): Promise<void> {
  await need('POST', `groups/${id(groupId)}/delete`, {}, 'Could not delete the group.');
}

export async function setColumnGroup(_db: Db, columnId: string, groupId: string | null): Promise<void> {
  await need('POST', `columns/${id(columnId)}/group`, { group_id: groupId }, 'Could not move the column.');
}

/** Folded or not is this person's own choice (and counts as "looked at it" for the new badge). */
export async function saveGroupPref(_db: Db, _userId: string, group: ColumnGroup, pref: GroupPref): Promise<void> {
  await need('POST', `groups/${id(group.id)}/pref`, { collapsed: pref.collapsed }, 'Could not remember that.');
}

// ---------------------------------------------------------------- tickets and comments

export function getTicket(_db: Db, ticketId: string): Promise<Ticket | null> {
  return call<Ticket>('GET', `tickets/${id(ticketId)}`, undefined, 'Could not load the ticket.', true);
}

export function listComments(_db: Db, ticketId: string): Promise<Comment[]> {
  return need<Comment[]>('GET', `tickets/${id(ticketId)}/comments`, undefined, 'Could not load the comments.');
}

export async function listActivity(_db: Db, ticketId: string): Promise<Activity[]> {
  return need<Activity[]>('GET', `tickets/${id(ticketId)}/activity`, undefined, 'Could not load the history.');
}

export function addComment(_db: Db, ticketId: string, _authorId: string, body: string, visibility: 'members' | 'client'): Promise<Comment> {
  return need<Comment>('POST', `tickets/${id(ticketId)}/comments/add`, { body, visibility }, 'Could not post the comment.');
}

/**
 * The comment and its @mentions are saved together; the server refuses anyone who could not read the comment.
 * `parentId` makes it a reply (0.14.0): the server hangs it under the top comment and never makes it
 * more visible than the comment it answers.
 */
export async function postComment(_db: Db, ticketId: string, body: string, visibility: 'members' | 'client', mentions: string[], format: 'text' | 'md' = 'text', attachments: string[] = [], parentId?: string): Promise<void> {
  const data: Record<string, unknown> = { body, visibility, mentions, format };
  if (attachments.length > 0) data.attachments = attachments;
  if (parentId) data.parent_id = parentId;
  await need('POST', `tickets/${id(ticketId)}/comments/add`, data, 'Could not post the comment.');
}

/** The ticket's text. The team may edit any ticket's text, a client only their own (the server decides). */
export function editTicketText(_db: Db, ticketId: string, body: string, format: 'text' | 'md', attachments: string[] = []): Promise<Ticket> {
  return need<Ticket>('POST', `tickets/${id(ticketId)}/text`, attachments.length > 0 ? { body, format, attachments } : { body, format }, 'Could not save the text.');
}

/** The ticket's title (one plain line; empty = the board shows the first line of the text). */
export function editTicketTitle(_db: Db, ticketId: string, title: string): Promise<Ticket> {
  return need<Ticket>('POST', `tickets/${id(ticketId)}/title`, { title }, 'Could not save the title.');
}

/** The review buttons (0.11.0): the server moves the ticket and uses the same sign-off as Approve/Reopen. */
export function reviewTicket(_db: Db, ticketId: string, decision: 'ready' | 'approve' | 'rework', comment?: string): Promise<Ticket> {
  return need<Ticket>('POST', `tickets/${id(ticketId)}/review`, comment === undefined ? { decision } : { decision, comment }, 'Could not save that. Reload and try again.');
}

/**
 * A handoff step (0.12.0): hand off (who + what), done, needs changes (note required) or close.
 * The server checks it is this person's step and leaves a marker in the conversation.
 */
export function stepTicket(
  _db: Db,
  ticketId: string,
  step: { decision: 'handoff'; assignee_id: string; next_action: NextAction; comment?: string } | { decision: 'done' | 'changes' | 'close'; comment?: string },
): Promise<Ticket> {
  const body: Record<string, unknown> = { ...step };
  if (!body.comment) delete body.comment;
  return need<Ticket>('POST', `tickets/${id(ticketId)}/review`, body, 'Could not save that. Reload and try again.');
}

/** "+ New ticket" on the board (team only; the server checks): no screenshot, team only unless asked otherwise. */
export function createTicket(_db: Db, fields: { title: string; body?: string; format?: 'text' | 'md'; type?: string; priority?: Ticket['priority']; visibility?: Ticket['visibility']; column_id?: string; assignee_id?: string; next_action?: NextAction }): Promise<Ticket> {
  return need<Ticket>('POST', 'tickets/create', fields, 'Could not make the ticket.');
}

/** "Make a new ticket from this": the server makes it (first column, same page, you as the reporter) and links both. */
export function splitComment(_db: Db, ticketId: string, commentId: string): Promise<Ticket> {
  return need<Ticket>('POST', `tickets/${id(ticketId)}/comments/${id(commentId)}/split`, {}, 'Could not make the new ticket.');
}

/** A comment's text (not who can see it). Your own comments; owners: any (the server decides). */
export function editComment(_db: Db, ticketId: string, commentId: string, body: string, format: 'text' | 'md', attachments: string[] = []): Promise<Comment> {
  return need<Comment>('POST', `tickets/${id(ticketId)}/comments/${id(commentId)}/update`, attachments.length > 0 ? { body, format, attachments } : { body, format }, 'Could not save the comment.');
}

/** Deletes a comment for good, with its files (0.13.4). The people who may edit it; never step markers. */
export async function deleteComment(_db: Db, ticketId: string, commentId: string): Promise<void> {
  await need<{ ok: boolean }>('POST', `tickets/${id(ticketId)}/comments/${id(commentId)}/delete`, {}, 'Could not delete the comment.');
}

/** Who may be mentioned in a comment with this visibility (no suggestions if it fails: commenting still works). */
export async function listMentionable(_db: Db, ticketId: string, visibility: 'members' | 'client'): Promise<Mentionable[]> {
  const out = await call<Mentionable[]>('GET', `tickets/${id(ticketId)}/mentionable?visibility=${visibility}`, undefined, 'Could not load the people.').catch(() => null);
  return out ?? [];
}

export async function listMentions(_db: Db, commentIds: string[]): Promise<Mention[]> {
  if (commentIds.length === 0) return [];
  const out = await call<Mention[]>('GET', `mentions?ids=${commentIds.slice(0, 100).map(id).join(',')}`, undefined, 'Could not load the mentions.').catch(() => null);
  return out ?? [];
}

const shotAsked = new Map<string, number>();

/**
 * The picture comes from the protected route, which checks the login and "may this person see this
 * ticket" before sending a byte. The address carries the nonce because an <img> cannot send headers.
 * Always the CURRENT nonce (the one given by the screen may be older than a renewal). If the screen
 * asks again for the same picture within a minute, the first address did not work (most likely an
 * expired nonce on a page left open overnight): a fresh nonce is fetched before building the next one.
 */
export async function fetchScreenshotUrl(apiUrl: string, _nonce: string, ticketId: string, _fetcher?: typeof fetch): Promise<string | null> {
  let url: URL;
  try {
    url = new URL(`${apiUrl.replace(/\/+$/, '')}/tickets/${id(ticketId)}/screenshot`, window.location.href);
  } catch {
    throw new ApiError('Could not load the screenshot.');
  }
  if (url.origin !== window.location.origin) throw new ApiError('Unexpected screenshot address.'); // only ever this site
  const last = shotAsked.get(ticketId) ?? 0;
  shotAsked.set(ticketId, Date.now());
  if (Date.now() - last < 60_000) await renewNonce();
  url.searchParams.set('_wpnonce', wp.nonce);
  return url.toString();
}

/**
 * The recording player page (W4b). It is shown in a frame sandboxed WITHOUT allow-same-origin, so it
 * cannot read this page or the nonce; the nonce in its address only lets WordPress check the login
 * before sending the (data-free) player page. Only ever this site.
 */
export function recordingPlayerUrl(): string {
  let url: URL;
  try {
    url = new URL(`${wp.root.replace(/\/+$/, '')}/player`, window.location.href);
  } catch {
    return '';
  }
  if (url.origin !== window.location.origin) return '';
  url.searchParams.set('_wpnonce', wp.nonce);
  return url.toString();
}

/**
 * The recording file (gzip bytes), from the protected route: the server checks the login, the nonce
 * and "may this person see this ticket" first. The bytes are never looked at here: they go straight
 * to the sandboxed player.
 */
export async function fetchRecording(ticketId: string): Promise<ArrayBuffer> {
  const path = `tickets/${id(ticketId)}/recording`;
  const target = new URL(restUrl(wp.root, path), window.location.href);
  if (target.origin !== window.location.origin) throw new ApiError('Unexpected recording address.');
  let res: Response;
  try {
    res = await send('GET', path, undefined);
    if (res.status === 403 && (await failureOf(res.clone())).code === 'rest_cookie_invalid_nonce' && (await renewNonce())) res = await send('GET', path, undefined);
  } catch {
    throw new ApiError('Could not reach the site. Check your connection and try again.');
  }
  if (!res.ok) throw new ApiError(res.status === 404 ? 'This recording is no longer there.' : 'Could not load the recording.');
  return res.arrayBuffer();
}

// ---------------------------------------------------------------- attachments (0.13.0)

/** What may be attached: the server checks the real bytes again (Eh_Feedback_Attachments). */
export const ATTACHMENT_TYPES: Record<string, string> = {
  png: 'image/png',
  jpg: 'image/jpeg',
  jpeg: 'image/jpeg',
  webp: 'image/webp',
  gif: 'image/gif',
  pdf: 'application/pdf',
  txt: 'text/plain',
};

/** Largest file (Eh_Feedback_Attachments::MAX_BYTES; a site may allow less). */
export const MAX_ATTACHMENT_BYTES = 5 * 1024 * 1024;

/** The type to send for a file: the browser's when it is one we take, else from the name's ending. */
export function attachmentType(file: { name: string; type: string }): string | null {
  const allowed = new Set(Object.values(ATTACHMENT_TYPES));
  if (allowed.has(file.type)) return file.type;
  const ext = /\.([a-z0-9]{1,5})$/i.exec(file.name)?.[1]?.toLowerCase() ?? '';
  return ATTACHMENT_TYPES[ext] ?? null;
}

/**
 * Uploads one file to a ticket. It waits ("pending", only you can see it) until the comment or the
 * text it is for is saved with its ID. The server checks who you are, the nonce, that you may
 * comment on this ticket, and the file's real type and size.
 */
export async function uploadAttachment(ticketId: string, file: File): Promise<Attachment> {
  const type = attachmentType(file);
  if (!type) throw new ApiError(SERVER_CODES.file_type_not_allowed as string);
  if (file.size === 0) throw new ApiError(SERVER_CODES.empty_upload as string);
  if (file.size > MAX_ATTACHMENT_BYTES) throw new ApiError('That file is too large to attach (at most 5 MB).');
  const path = `tickets/${id(ticketId)}/attachments?name=${encodeURIComponent(file.name.slice(0, 200))}`;
  const target = new URL(restUrl(wp.root, path), window.location.href);
  if (target.origin !== window.location.origin) throw new ApiError('Unexpected upload address.');
  const go = () => fetch(target.toString(), { method: 'POST', credentials: 'same-origin', headers: { 'X-WP-Nonce': wp.nonce, 'Content-Type': type }, body: file });
  let res: Response;
  try {
    res = await go();
    if (res.status === 403 && (await failureOf(res.clone())).code === 'rest_cookie_invalid_nonce' && (await renewNonce())) res = await go();
  } catch {
    throw new ApiError('Could not reach the site. Check your connection and try again.');
  }
  if (!res.ok) {
    const f = await failureOf(res);
    throw new ApiError(SERVER_CODES[f.code] ?? (res.status === 413 ? (SERVER_CODES.file_too_large as string) : 'Could not attach the file.'));
  }
  try {
    return (await res.json()) as Attachment;
  } catch {
    throw new ApiError('Could not attach the file.');
  }
}

/**
 * The address of a file on the protected route (only ever this site). It carries the current nonce
 * because an <img> or a download link cannot send headers; the server checks the login and who may
 * see the comment or ticket the file belongs to before sending a byte. '' if it cannot be made.
 */
export function attachmentUrl(ticketId: string, attachmentId: string, download = false): string {
  let url: URL;
  try {
    url = new URL(`${wp.root.replace(/\/+$/, '')}/tickets/${id(ticketId)}/attachments/${id(attachmentId)}`, window.location.href);
  } catch {
    return '';
  }
  if (url.origin !== window.location.origin) return '';
  url.searchParams.set('_wpnonce', wp.nonce);
  if (download) url.searchParams.set('download', '1');
  return url.toString();
}

/** Removes a file: your own, or (team) any you can see. The server decides. */
export async function deleteAttachment(ticketId: string, attachmentId: string): Promise<void> {
  await need('POST', `tickets/${id(ticketId)}/attachments/${id(attachmentId)}/delete`, {}, 'Could not remove the file.');
}

/** Names for the pickers and "who wrote this". Never emails. */
export function listPeople(_db: Db, _projectId: string): Promise<Person[]> {
  return need<Person[]>('GET', 'people', undefined, 'Could not load the people on this board.');
}

const FIELD_KEYS = ['visibility', 'priority', 'assignee_id', 'reviewer_id', 'next_action', 'due_date'] as const;

/** Team only (the server refuses everyone else). Only the five fields the board edits are sent. */
/** The kind (a type key) or the page a ticket is about (a page of this site, or '' for none). Team only (0.13.3). */
export async function changeTicketKindOrPage(_db: Db, ticketId: string, values: { type?: string; page_url?: string }): Promise<void> {
  await need('POST', `tickets/${id(ticketId)}/update`, values, 'Could not save the change.');
}

export async function updateTicket(_db: Db, ticketId: string, values: TicketFields): Promise<void> {
  const body: Record<string, unknown> = {};
  for (const key of FIELD_KEYS) if (key in values) body[key] = values[key] ?? null;
  if (Object.keys(body).length > 0) await need('POST', `tickets/${id(ticketId)}/update`, body, 'Could not save the change.');
  // Archive / bring back has its own route (and its own history line).
  if ('archived_at' in values) await need('POST', `tickets/${id(ticketId)}/archive`, { archived: values.archived_at != null }, 'Could not archive the ticket.');
}

/** Team only. Removes the ticket, its comments, history and screenshot file. */
export async function deleteTicket(_db: Db, ticketId: string): Promise<void> {
  await need('POST', `tickets/${id(ticketId)}/delete`, {}, 'Could not delete the ticket.');
}

/** Approve or reopen a ticket in a Done column. */
export async function signOff(_db: Db, ticketId: string, decision: 'approved' | 'reopened'): Promise<void> {
  await need('POST', `tickets/${id(ticketId)}/signoff`, { decision }, decision === 'approved' ? 'Could not approve the ticket.' : 'Could not reopen the ticket.');
}

// ---------------------------------------------------------------- not in this version (W4 and later)

/** The board's address #/t/142: which ticket has this number. No access and "does not exist" both give []. */
export async function findTicketsByCode(_db: Db, code: string): Promise<CodeMatch[]> {
  const m = /^#?([1-9][0-9]{0,9})$/.exec(code.trim());
  if (!m) return [];
  const t = await call<{ id: string; project_id: string }>('GET', `tickets/number/${m[1]}`, undefined, 'Could not open the link.', true);
  return t ? [{ ticket_id: t.id, project_id: t.project_id, project_name: '' }] : [];
}

export function acceptInvite(_db: Db, _token: string, _displayName: string): Promise<{ role: Role; workspace_id: string; project_id: string | null }> {
  return Promise.reject(new ApiError('WordPress accounts replace invites: give the person a role in WordPress.'));
}

export async function listInvites(_db: Db, _projectId: string): Promise<Invite[]> {
  return [];
}

export function revokeInvite(_db: Db, _id: string): Promise<void> {
  return Promise.reject(new ApiError(NOT_YET));
}

export function removeClient(_db: Db, _projectId: string, _userId: string): Promise<void> {
  return Promise.reject(new ApiError(NOT_YET));
}

export function createInvite(
  _apiUrl: string,
  _accessToken: string,
  _target: { email: string; project_id: string } | { email: string; workspace_id: string },
  _fetcher?: typeof fetch,
): Promise<{ link: string; emailed: boolean }> {
  return Promise.reject(new ApiError('WordPress accounts replace invites: give the person a role in WordPress.'));
}

export async function startInvite(_apiUrl: string, _token: string, _fetcher?: typeof fetch): Promise<string | null> {
  return null;
}

/** Done tickets past the owner's "archive after" time leave the board. Team only; anyone else gets a refusal we ignore. */
export async function archiveDoneTickets(_db: Db, _projectId: string): Promise<number> {
  const out = await call<{ archived?: number }>('POST', 'archive-done', {}, 'Could not archive.').catch(() => null);
  return typeof out?.archived === 'number' ? out.archived : 0;
}

/** Title, text, answers and the comments you may read (the server decides), archived tickets included. */
export async function searchTickets(_db: Db, _projectId: string, query: string): Promise<TicketSummary[]> {
  const q = query.trim().slice(0, 200);
  if (!q) return [];
  return need<TicketSummary[]>('GET', `search?q=${encodeURIComponent(q)}`, undefined, 'Could not search.');
}

export function listArchivedTickets(_db: Db, _projectId: string): Promise<TicketSummary[]> {
  return need<TicketSummary[]>('GET', 'archived', undefined, 'Could not load the archived tickets.');
}

/** Opening a ticket counts as looking at it: the blue dot goes away. A nicety: never blocks the ticket. */
export async function markTicketSeen(_db: Db, _userId: string, ticketId: string): Promise<void> {
  await call('POST', `tickets/${id(ticketId)}/seen`, {}, 'Could not remember that.').catch(() => null);
}

// Tags: the team creates, renames, deletes and attaches; clients only read (the server enforces it).
export function createTag(_db: Db, _projectId: string, name: string): Promise<Tag> {
  return need<Tag>('POST', 'tags/create', { name }, 'Could not create the tag.');
}

export async function renameTag(_db: Db, tagId: string, name: string): Promise<void> {
  await need('POST', `tags/${id(tagId)}/update`, { name }, 'Could not rename the tag.');
}

export async function deleteTag(_db: Db, tagId: string): Promise<void> {
  await need('POST', `tags/${id(tagId)}/delete`, {}, 'Could not delete the tag.');
}

export async function addTicketTag(_db: Db, _projectId: string, ticketId: string, tagId: string): Promise<void> {
  await need('POST', `tickets/${id(ticketId)}/tags/add`, { tag_id: tagId }, 'Could not add the tag.');
}

export async function removeTicketTag(_db: Db, ticketId: string, tagId: string): Promise<void> {
  await need('POST', `tickets/${id(ticketId)}/tags/remove`, { tag_id: tagId }, 'Could not remove the tag.');
}

// Notifications: only yours, and only for tickets you can still see (the server hides the rest).
export function listNotifications(_db: Db): Promise<Notification[]> {
  return need<Notification[]>('GET', 'notifications', undefined, 'Could not load your notifications.');
}

export async function countUnreadNotifications(_db: Db): Promise<number> {
  const out = await need<{ count?: number }>('GET', 'notifications/count', undefined, 'Could not load your notifications.');
  return typeof out.count === 'number' ? out.count : 0;
}

/** One notification, or every unread one when no id is given. */
export async function markNotificationsRead(_db: Db, notificationId?: string): Promise<void> {
  await need('POST', 'notifications/read', notificationId ? { id: notificationId } : {}, 'Could not mark as read.');
}
