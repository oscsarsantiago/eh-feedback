// All reads and writes. They use the signed-in person's own session, so the database's
// row-level security (supabase/tests) is what decides what comes back or is allowed.
import type { SupabaseClient } from '@supabase/supabase-js';
import type { ColumnMove, TicketMove } from './board';
import type { Activity, Attachment, Column, ColumnGroup, Comment, GroupPref, Invite, Mention, Mentionable, NextAction, Notification, Person, Project, Role, Tag, Ticket, TicketSummary, TicketTag, TicketType, Workspace } from './types';

export class ApiError extends Error {}

function fail(error: { message: string } | null, fallback: string): never {
  // Show a plain message; the raw database text stays in the console for the developer.
  if (error) console.error(error.message);
  throw new ApiError(fallback);
}

const PROJECT_COLS = 'id,workspace_id,name,public_key,ticket_prefix,allowed_domains,client_visibility,archive_after_days';

const SUMMARY_COLS =
  'id,project_id,number,column_id,type_id,position,title,body,priority,assignee_id,reviewer_id,due_date,signoff,visibility,guest_name,screenshot_key,page_url,archived_at,created_at';

export async function listWorkspaces(db: SupabaseClient): Promise<Workspace[]> {
  const { data, error } = await db.from('workspaces').select('id,name').order('name');
  if (error) fail(error, 'Could not load your workspaces.');
  return data as Workspace[];
}

export async function listProjects(db: SupabaseClient, workspaceId: string): Promise<Project[]> {
  const { data, error } = await db
    .from('projects')
    .select(PROJECT_COLS)
    .eq('workspace_id', workspaceId)
    .order('name');
  if (error) fail(error, 'Could not load projects.');
  return data as Project[];
}

export async function getProject(db: SupabaseClient, projectId: string): Promise<Project | null> {
  const { data, error } = await db
    .from('projects')
    .select(PROJECT_COLS)
    .eq('id', projectId)
    .maybeSingle();
  if (error) fail(error, 'Could not load the project.');
  return data as Project | null;
}

export async function createProject(
  db: SupabaseClient,
  p: { workspace_id: string; name: string; ticket_prefix: string; allowed_domains: string[] },
): Promise<Project> {
  const { data, error } = await db
    .from('projects')
    .insert(p)
    .select(PROJECT_COLS)
    .single();
  if (error) fail(error, 'Could not create the project. Check the name, the short code (2-8 capitals/digits) and the domains.');
  return data as Project;
}

const COLUMN_COLS = 'id,project_id,group_id,name,position,is_done';
// Named columns (not *): the search index column is large and of no use on screen.
const TICKET_COLS =
  SUMMARY_COLS +
  ',reporter_id,element_selector,pin_x,pin_y,element_offset_x,element_offset_y,viewport_w,viewport_h,screen_w,screen_h,device_pixel_ratio,browser,browser_version,os,device,console_errors,capture_status,capture_reason,custom_fields,content_before,content_after,content_dynamic';
const GROUP_COLS = 'id,project_id,name,position,collapsed_default';

export type BoardData = {
  columns: Column[];
  groups: ColumnGroup[];
  prefs: GroupPref[];
  tickets: TicketSummary[];
  types: TicketType[];
  tags: Tag[];
  ticketTags: TicketTag[];
  /** Ids of tickets with activity you have not looked at yet. */
  unread: string[];
  /** WordPress build: per ticket, comments this person may read and how many are new to them. */
  comments?: { ticket_id: string; total: number; unread: number }[];
  /** WordPress build: tickets moved to Done in the last 7 days (that you may see). */
  doneWeek?: number;
  /** WordPress build: how many tickets match, and whether the board shows only the first ones. */
  total?: number;
  truncated?: boolean;
};

export async function loadBoard(db: SupabaseClient, projectId: string): Promise<BoardData> {
  const [cols, groups, prefs, tix, types, tags, ticketTags, unread] = await Promise.all([
    db.from('columns').select(COLUMN_COLS).eq('project_id', projectId).order('position'),
    db.from('column_groups').select(GROUP_COLS).eq('project_id', projectId).order('position'),
    // Row-level security returns only your own choices.
    db.from('column_group_prefs').select('group_id,collapsed,seen_at').eq('project_id', projectId),
    db.from('tickets').select(SUMMARY_COLS).eq('project_id', projectId).is('archived_at', null).limit(1000),
    db.from('ticket_types').select('id,key,name,icon,fields').eq('project_id', projectId),
    db.from('tags').select('id,project_id,name').eq('project_id', projectId).order('name'),
    db.from('ticket_tags').select('ticket_id,tag_id').eq('project_id', projectId),
    db.rpc('unread_tickets', { p_project: projectId }),
  ]);
  if (cols.error) fail(cols.error, 'Could not load the board.');
  if (groups.error) fail(groups.error, 'Could not load the board.');
  if (tix.error) fail(tix.error, 'Could not load the tickets.');
  if (types.error) fail(types.error, 'Could not load the board.');
  // Saved folded/unfolded choices are a nicety: the board still works without them.
  if (prefs.error) console.error(prefs.error.message);
  // Tags and unread markers are extras: the board still works without them.
  if (tags.error) console.error(tags.error.message);
  if (ticketTags.error) console.error(ticketTags.error.message);
  if (unread.error) console.error(unread.error.message);
  return {
    columns: cols.data as Column[],
    groups: groups.data as ColumnGroup[],
    prefs: (prefs.data ?? []) as GroupPref[],
    tickets: tix.data as TicketSummary[],
    types: types.data as TicketType[],
    tags: (tags.data ?? []) as Tag[],
    ticketTags: (ticketTags.data ?? []) as TicketTag[],
    unread: (unread.data ?? []) as string[],
  };
}

/** Update rows one by one. RLS silently skips rows you may not change, so check each result. */
async function updateEach(
  db: SupabaseClient,
  table: 'tickets' | 'columns' | 'column_groups' | 'projects',
  rows: { id: string; values: Record<string, unknown> }[],
  message: string,
): Promise<void> {
  const results = await Promise.all(rows.map((r) => db.from(table).update(r.values).eq('id', r.id).select('id')));
  for (const res of results) {
    if (res.error) fail(res.error, message);
    if (!res.data || res.data.length !== 1) fail(null, `${message} You may not have permission.`);
  }
}

// Moving a ticket to another column makes the database write an `activity` row (trigger).
export function saveTicketMoves(db: SupabaseClient, moves: TicketMove[]): Promise<void> {
  return updateEach(
    db,
    'tickets',
    moves.map((m) => ({ id: m.id, values: { column_id: m.column_id, position: m.position } })),
    'Could not move the ticket.',
  );
}

export function saveColumnMoves(db: SupabaseClient, moves: ColumnMove[]): Promise<void> {
  return updateEach(
    db,
    'columns',
    moves.map((m) => ({ id: m.id, values: { position: m.position } })),
    'Could not reorder the columns.',
  );
}

export async function createColumn(db: SupabaseClient, projectId: string, name: string, position: number): Promise<Column> {
  const { data, error } = await db
    .from('columns')
    .insert({ project_id: projectId, name, position })
    .select(COLUMN_COLS)
    .single();
  if (error) fail(error, 'Could not add the column.');
  return data as Column;
}

export function setColumnDone(db: SupabaseClient, id: string, isDone: boolean): Promise<void> {
  return updateEach(db, 'columns', [{ id, values: { is_done: isDone } }], 'Could not change the column.');
}

export function renameColumn(db: SupabaseClient, id: string, name: string): Promise<void> {
  return updateEach(db, 'columns', [{ id, values: { name } }], 'Could not rename the column.');
}

/** Tickets in the column must be moved out first (saveTicketMoves); the database refuses otherwise. */
export async function deleteColumn(db: SupabaseClient, id: string): Promise<void> {
  const { data, error } = await db.from('columns').delete().eq('id', id).select('id');
  if (error) fail(error, 'Could not delete the column. Move its tickets out first.');
  if (!data || data.length !== 1) fail(null, 'Could not delete the column. You may not have permission.');
}

// ---------------------------------------------------------------- column groups (step 8)

export async function createGroup(db: SupabaseClient, projectId: string, name: string, position: number): Promise<ColumnGroup> {
  const { data, error } = await db.from('column_groups').insert({ project_id: projectId, name, position }).select(GROUP_COLS).single();
  if (error) fail(error, 'Could not add the group.');
  return data as ColumnGroup;
}

export function renameGroup(db: SupabaseClient, id: string, name: string): Promise<void> {
  return updateEach(db, 'column_groups', [{ id, values: { name } }], 'Could not rename the group.');
}

export function saveGroupMoves(db: SupabaseClient, moves: { id: string; position: number }[]): Promise<void> {
  return updateEach(db, 'column_groups', moves.map((m) => ({ id: m.id, values: { position: m.position } })), 'Could not reorder the groups.');
}

/** Its columns are kept: the database makes them ungrouped. */
export async function deleteGroup(db: SupabaseClient, id: string): Promise<void> {
  const { data, error } = await db.from('column_groups').delete().eq('id', id).select('id');
  if (error) fail(error, 'Could not delete the group.');
  if (!data || data.length !== 1) fail(null, 'Could not delete the group. You may not have permission.');
}

export function setColumnGroup(db: SupabaseClient, columnId: string, groupId: string | null): Promise<void> {
  return updateEach(db, 'columns', [{ id: columnId, values: { group_id: groupId } }], 'Could not move the column.');
}

/**
 * Remember that this person folded or unfolded a group, and that they just looked at it.
 * Not an "upsert": that rewrites every column on conflict, and the database only lets people change
 * `collapsed` and `seen_at` (found live: it answered "permission denied"). So: update first, and
 * add the row only if there is none yet.
 */
export async function saveGroupPref(db: SupabaseClient, userId: string, group: ColumnGroup, pref: GroupPref): Promise<void> {
  const values = { collapsed: pref.collapsed, seen_at: pref.seen_at };
  const update = () =>
    db.from('column_group_prefs').update(values).eq('user_id', userId).eq('group_id', group.id).select('group_id');

  const first = await update();
  if (first.error) fail(first.error, 'Could not remember that.');
  if (first.data && first.data.length > 0) return;

  const added = await db
    .from('column_group_prefs')
    .insert({ user_id: userId, group_id: group.id, project_id: group.project_id, ...values });
  if (!added.error) return;
  if (added.error.code === '23505') {
    // Another tab added the row a moment ago: update it instead.
    const again = await update();
    if (again.error) fail(again.error, 'Could not remember that.');
    return;
  }
  fail(added.error, 'Could not remember that.');
}

export async function getTicket(db: SupabaseClient, id: string): Promise<Ticket | null> {
  const { data, error } = await db.from('tickets').select(TICKET_COLS).eq('id', id).maybeSingle();
  if (error) fail(error, 'Could not load the ticket.');
  return data as Ticket | null;
}

export async function listComments(db: SupabaseClient, ticketId: string): Promise<Comment[]> {
  const { data, error } = await db
    .from('comments')
    .select('id,ticket_id,author_id,body,visibility,created_at')
    .eq('ticket_id', ticketId)
    .order('created_at');
  if (error) fail(error, 'Could not load the comments.');
  return data as Comment[];
}

export async function addComment(
  db: SupabaseClient,
  ticketId: string,
  authorId: string,
  body: string,
  visibility: 'members' | 'client',
): Promise<Comment> {
  const { data, error } = await db
    .from('comments')
    .insert({ ticket_id: ticketId, author_id: authorId, body, visibility })
    .select('id,ticket_id,author_id,body,visibility,created_at')
    .single();
  if (error) fail(error, 'Could not post the comment.');
  return data as Comment;
}

export async function listActivity(db: SupabaseClient, ticketId: string): Promise<Activity[]> {
  const { data, error } = await db
    .from('activity')
    .select('id,ticket_id,actor_id,action,from_value,to_value,at')
    .eq('ticket_id', ticketId)
    .order('at', { ascending: false })
    .limit(100);
  if (error) fail(error, 'Could not load the history.');
  return data as Activity[];
}

/** Asks the Worker for a 5-minute link to the screenshot. The picture is never publicly reachable. */
export async function fetchScreenshotUrl(
  apiUrl: string,
  accessToken: string,
  ticketId: string,
  fetcher: typeof fetch = fetch,
): Promise<string | null> {
  let res: Response;
  try {
    res = await fetcher(`${apiUrl}/v1/tickets/${encodeURIComponent(ticketId)}/screenshot`, {
      headers: { Authorization: `Bearer ${accessToken}` },
    });
  } catch {
    throw new ApiError('Could not reach the server to load the screenshot.');
  }
  if (res.status === 404) return null;
  if (!res.ok) throw new ApiError('Could not load the screenshot.');
  const body = (await res.json()) as { url?: unknown };
  if (typeof body.url !== 'string') throw new ApiError('Could not load the screenshot.');
  // Only ever load pictures from our own API address.
  if (new URL(body.url).origin !== new URL(apiUrl).origin) throw new ApiError('Unexpected screenshot address.');
  return body.url;
}

/** Attachments exist in the WordPress edition only (0.13.0): the hosted board never offers them. */
export function uploadAttachment(_ticketId: string, _file: File): Promise<Attachment> {
  return Promise.reject(new ApiError('Attachments are not available in this version.'));
}

/** WordPress edition only: there is no address for a file here. */
export function attachmentUrl(_ticketId: string, _attachmentId: string, _download = false): string {
  return '';
}

/** WordPress edition only (the hosted version is parked). */
export function setColumnNoAction(_db: SupabaseClient, _id: string, _noAction: boolean): Promise<void> {
  return Promise.reject(new ApiError('This column setting is not available in this version.'));
}

/** WordPress edition only (the hosted version is parked). */
export function deleteAttachment(_ticketId: string, _attachmentId: string): Promise<void> {
  return Promise.reject(new ApiError('Attachments are not available in this version.'));
}

/** Screen recordings exist in the WordPress edition only (W4b): the hosted board never shows the player. */
export function recordingPlayerUrl(): string {
  return '';
}

export async function fetchRecording(_ticketId: string): Promise<ArrayBuffer> {
  throw new ApiError('Screen recordings are not available here.');
}

// ---------------------------------------------------------------- roles, people, invites (step 7)

/** 'member' if you are on the team that owns the project, else 'client'. Workspaces are readable by members only. */
export async function getMyRole(db: SupabaseClient, project: Project): Promise<Role> {
  const { data, error } = await db.from('workspaces').select('id').eq('id', project.workspace_id);
  if (error) fail(error, 'Could not load the project.');
  return data && data.length === 1 ? 'member' : 'client';
}

/** Your role in each workspace you are a member of (owners can invite team members). */
export async function listMyWorkspaceRoles(db: SupabaseClient, userId: string): Promise<Record<string, string>> {
  const { data, error } = await db.from('workspace_members').select('workspace_id,role').eq('user_id', userId);
  if (error) fail(error, 'Could not load your workspaces.');
  return Object.fromEntries((data as { workspace_id: string; role: string }[]).map((r) => [r.workspace_id, r.role]));
}

/** Projects you were invited to as a client. */
export async function listClientProjects(db: SupabaseClient, userId: string): Promise<Project[]> {
  const { data, error } = await db.from('project_clients').select('project_id').eq('user_id', userId);
  if (error) fail(error, 'Could not load your projects.');
  const ids = (data as { project_id: string }[]).map((r) => r.project_id);
  if (ids.length === 0) return [];
  const res = await db.from('projects').select(PROJECT_COLS).in('id', ids).order('name');
  if (res.error) fail(res.error, 'Could not load your projects.');
  return res.data as Project[];
}

/** Names of the people on a project. The database leaves out what you may not see (emails, other clients). */
export async function listPeople(db: SupabaseClient, projectId: string): Promise<Person[]> {
  const { data, error } = await db.rpc('project_people', { p_project: projectId });
  if (error) fail(error, 'Could not load the people on this project.');
  return data as Person[];
}

export type TicketFields = Partial<Pick<Ticket, 'visibility' | 'assignee_id' | 'reviewer_id' | 'next_action' | 'due_date' | 'priority' | 'archived_at'>>;

/** What the board copies onto a card after a change in the ticket panel (fields, or an edited text). */
export type TicketPatch = TicketFields & Partial<Pick<Ticket, 'title' | 'body' | 'body_format' | 'type_id' | 'page_url'>>;

/** WordPress edition only (0.13.3): change the kind or the page of a ticket. */
export function changeTicketKindOrPage(_db: SupabaseClient, _ticketId: string, _values: { type?: string; page_url?: string }): Promise<void> {
  return Promise.reject(new ApiError('Changing the kind or page is not available in this version.'));
}

/** Members only (the database refuses everyone else). */
export function updateTicket(db: SupabaseClient, id: string, values: TicketFields): Promise<void> {
  return updateEach(db, 'tickets', [{ id, values }], 'Could not save the change.');
}

export function updateProjectSettings(db: SupabaseClient, id: string, values: Partial<Pick<Project, 'client_visibility' | 'archive_after_days'>>): Promise<void> {
  return updateEach(db, 'projects', [{ id, values }], 'Could not save the setting.');
}

/** Approve or reopen a ticket in a Done column. The only change a client can make to a ticket. */
export async function signOff(db: SupabaseClient, ticketId: string, decision: 'approved' | 'reopened'): Promise<void> {
  const { error } = await db.rpc('sign_off_ticket', { p_ticket: ticketId, p_decision: decision });
  if (error) fail(error, decision === 'approved' ? 'Could not approve the ticket.' : 'Could not reopen the ticket.');
}

/** WordPress build only (the hosted dashboard deletes through the Worker, which has no button here yet). */
export function deleteTicket(_db: SupabaseClient, _ticketId: string): Promise<void> {
  return Promise.reject(new ApiError('Deleting tickets is not available in this version.'));
}

export type CodeMatch = { ticket_id: string; project_id: string; project_name: string };

/** Share links. No access and "does not exist" both give an empty list. */
export async function findTicketsByCode(db: SupabaseClient, code: string): Promise<CodeMatch[]> {
  const { data, error } = await db.rpc('find_tickets_by_code', { p_code: code });
  if (error) fail(error, 'Could not open the link.');
  return data as CodeMatch[];
}

export async function acceptInvite(
  db: SupabaseClient,
  token: string,
  displayName: string,
): Promise<{ role: Role; workspace_id: string; project_id: string | null }> {
  const { data, error } = await db.rpc('accept_invite', { p_token: token, p_display_name: displayName || null });
  if (error) {
    console.error(error.message);
    throw new ApiError(
      error.message.includes('invite_wrong_email')
        ? 'This invite was sent to a different email address. Sign out and sign in with the address the invite went to.'
        : 'This invite link has already been used, has expired or was cancelled. Ask for a new one.',
    );
  }
  return data as { role: Role; workspace_id: string; project_id: string | null };
}

export async function listInvites(db: SupabaseClient, projectId: string): Promise<Invite[]> {
  const { data, error } = await db
    .from('invites')
    .select('id,email,role,created_at,expires_at')
    .eq('project_id', projectId)
    .is('accepted_at', null)
    .is('revoked_at', null)
    .gt('expires_at', new Date().toISOString())
    .order('created_at', { ascending: false });
  if (error) fail(error, 'Could not load the invites.');
  return data as Invite[];
}

export async function revokeInvite(db: SupabaseClient, id: string): Promise<void> {
  const { data, error } = await db.from('invites').update({ revoked_at: new Date().toISOString() }).eq('id', id).select('id');
  if (error) fail(error, 'Could not cancel the invite.');
  if (!data || data.length !== 1) fail(null, 'Could not cancel the invite. You may not have permission.');
}

/** Takes effect at once: the database checks access on every request. */
export async function removeClient(db: SupabaseClient, projectId: string, userId: string): Promise<void> {
  const { data, error } = await db
    .from('project_clients')
    .delete()
    .eq('project_id', projectId)
    .eq('user_id', userId)
    .select('user_id');
  if (error) fail(error, 'Could not remove the client.');
  if (!data || data.length !== 1) fail(null, 'Could not remove the client. You may not have permission.');
}

async function postWorker(apiUrl: string, path: string, body: unknown, accessToken: string | null, fetcher: typeof fetch) {
  const headers: Record<string, string> = { 'Content-Type': 'application/json' };
  if (accessToken) headers.Authorization = `Bearer ${accessToken}`;
  try {
    return await fetcher(`${apiUrl}${path}`, { method: 'POST', headers, body: JSON.stringify(body) });
  } catch {
    throw new ApiError('Could not reach the server. Check your connection and try again.');
  }
}

/** Invite by email (through the Worker, which emails it when email is set up). Always returns the link. */
export async function createInvite(
  apiUrl: string,
  accessToken: string,
  target: { email: string; project_id: string } | { email: string; workspace_id: string },
  fetcher: typeof fetch = fetch,
): Promise<{ link: string; emailed: boolean }> {
  const res = await postWorker(apiUrl, '/v1/invites', target, accessToken, fetcher);
  if (res.status === 409) throw new ApiError('That person already has access.');
  if (res.status === 400) throw new ApiError('Check the email address.');
  if (res.status === 403) throw new ApiError('You are not allowed to send this invite.');
  if (res.status === 429) throw new ApiError('Too many invites. Try again later.');
  if (!res.ok) throw new ApiError('Could not create the invite.');
  const body = (await res.json()) as { link?: unknown; emailed?: unknown };
  if (typeof body.link !== 'string' || !body.link.startsWith(`${window.location.origin}/invite#`)) {
    throw new ApiError('Could not create the invite.');
  }
  return { link: body.link, emailed: body.emailed === true };
}

/** Before signing in: which email the invite is for (the Worker also makes sure the account exists). */
export async function startInvite(apiUrl: string, token: string, fetcher: typeof fetch = fetch): Promise<string | null> {
  const res = await postWorker(apiUrl, '/v1/invites/start', { token }, null, fetcher);
  if (res.status === 404) return null;
  if (!res.ok) throw new ApiError('Could not check the invite. Try again in a minute.');
  const body = (await res.json()) as { email?: unknown };
  return typeof body.email === 'string' ? body.email : null;
}

// ---------------------------------------------------------------- search, tags, mentions, notifications (step 9)

/** Done tickets past the project's "archive after" time leave the board. Team members only; others get a refusal we ignore. */
export async function archiveDoneTickets(db: SupabaseClient, projectId: string): Promise<number> {
  const { data, error } = await db.rpc('archive_done_tickets', { p_project: projectId });
  if (error) {
    console.error(error.message);
    return 0;
  }
  return typeof data === 'number' ? data : 0;
}

/**
 * Full-text search over titles, text, answers and comments. The database runs it with YOUR rights,
 * so it only ever finds what you may see. Archived tickets are included.
 */
export async function searchTickets(db: SupabaseClient, projectId: string, query: string): Promise<TicketSummary[]> {
  const q = query.trim();
  if (!q) return [];
  const { data, error } = await db.rpc('search_tickets', { p_project: projectId, p_query: q });
  if (error) fail(error, 'Could not search.');
  const hits = data as { ticket_id: string; score: number }[];
  if (hits.length === 0) return [];
  const res = await db.from('tickets').select(SUMMARY_COLS).in('id', hits.map((h) => h.ticket_id));
  if (res.error) fail(res.error, 'Could not search.');
  const rows = new Map((res.data as TicketSummary[]).map((t) => [t.id, t]));
  // Best match first.
  return hits.flatMap((h) => {
    const t = rows.get(h.ticket_id);
    return t ? [t] : [];
  });
}

export async function listArchivedTickets(db: SupabaseClient, projectId: string): Promise<TicketSummary[]> {
  const { data, error } = await db
    .from('tickets')
    .select(SUMMARY_COLS)
    .eq('project_id', projectId)
    .not('archived_at', 'is', null)
    .order('archived_at', { ascending: false })
    .limit(500);
  if (error) fail(error, 'Could not load the archived tickets.');
  return data as TicketSummary[];
}

/** Opening a ticket counts as looking at it: the "new activity" marker goes away. */
export async function markTicketSeen(db: SupabaseClient, userId: string, ticketId: string): Promise<void> {
  const { error } = await db
    .from('ticket_reads')
    .upsert({ user_id: userId, ticket_id: ticketId, seen_at: new Date().toISOString() }, { onConflict: 'user_id,ticket_id' });
  if (error) console.error(error.message); // a nicety: never block the ticket on it
}

// Tags: team members create, rename, delete and attach; clients only read (the database enforces it).
export async function createTag(db: SupabaseClient, projectId: string, name: string): Promise<Tag> {
  const { data, error } = await db.from('tags').insert({ project_id: projectId, name }).select('id,project_id,name').single();
  if (error) fail(error, 'Could not create the tag. Tag names must be different from each other (capitals do not count).');
  return data as Tag;
}

export function renameTag(db: SupabaseClient, id: string, name: string): Promise<void> {
  return updateEachTags(db, id, name);
}

async function updateEachTags(db: SupabaseClient, id: string, name: string): Promise<void> {
  const { data, error } = await db.from('tags').update({ name }).eq('id', id).select('id');
  if (error) fail(error, 'Could not rename the tag. Tag names must be different from each other.');
  if (!data || data.length !== 1) fail(null, 'Could not rename the tag. You may not have permission.');
}

export async function deleteTag(db: SupabaseClient, id: string): Promise<void> {
  const { data, error } = await db.from('tags').delete().eq('id', id).select('id');
  if (error) fail(error, 'Could not delete the tag.');
  if (!data || data.length !== 1) fail(null, 'Could not delete the tag. You may not have permission.');
}

export async function addTicketTag(db: SupabaseClient, projectId: string, ticketId: string, tagId: string): Promise<void> {
  const { error } = await db.from('ticket_tags').insert({ project_id: projectId, ticket_id: ticketId, tag_id: tagId });
  if (error && error.code !== '23505') fail(error, 'Could not add the tag.'); // already there is fine
}

export async function removeTicketTag(db: SupabaseClient, ticketId: string, tagId: string): Promise<void> {
  const { error } = await db.from('ticket_tags').delete().eq('ticket_id', ticketId).eq('tag_id', tagId);
  if (error) fail(error, 'Could not remove the tag.');
}

// Mentions
/** Who can be mentioned in a comment with this visibility: only people who can see the ticket (and the comment). */
export async function listMentionable(db: SupabaseClient, ticketId: string, visibility: 'members' | 'client'): Promise<Mentionable[]> {
  const { data, error } = await db.rpc('mentionable_people', { p_ticket: ticketId, p_visibility: visibility });
  if (error) {
    console.error(error.message);
    return []; // no suggestions; commenting still works
  }
  return data as Mentionable[];
}

/** Saves the comment and its mentions together (all or nothing). */
export async function postComment(
  db: SupabaseClient,
  ticketId: string,
  body: string,
  visibility: 'members' | 'client',
  mentions: string[],
  _format: 'text' | 'md' = 'text', // Hosted comments are plain text (the rich-text editor is WordPress only).
  _attachments?: string[], // WordPress edition only.
  parentId?: string, // WordPress edition only (replies, 0.14.0).
): Promise<void> {
  if (parentId) throw new ApiError('Replies are not available in this version.');
  const { error } = await db.rpc('post_comment', { p_ticket: ticketId, p_body: body, p_visibility: visibility, p_mentions: mentions });
  if (error) fail(error, 'Could not post the comment. If you mentioned someone, they may not be able to see this ticket.');
}

/** WordPress edition only (the hosted version is parked). */
export function editTicketText(_db: SupabaseClient, _ticketId: string, _body: string, _format: 'text' | 'md', _attachments?: string[]): Promise<Ticket> {
  return Promise.reject(new ApiError('Editing the text is not available in this version.'));
}

/** WordPress edition only (the hosted version is parked). */
export function editTicketTitle(_db: SupabaseClient, _ticketId: string, _title: string): Promise<Ticket> {
  return Promise.reject(new ApiError('Editing the title is not available in this version.'));
}

/** WordPress edition only (the hosted version is parked). */
export function reviewTicket(_db: SupabaseClient, _ticketId: string, _decision: 'ready' | 'approve' | 'rework', _comment?: string): Promise<Ticket> {
  return Promise.reject(new ApiError('The review buttons are not available in this version.'));
}

/** WordPress edition only (the hosted version is parked). */
export function createTicket(_db: SupabaseClient, _fields: { title: string; body?: string; format?: 'text' | 'md'; type?: string; priority?: Ticket['priority']; visibility?: Ticket['visibility']; column_id?: string; assignee_id?: string; next_action?: NextAction }): Promise<Ticket> {
  return Promise.reject(new ApiError('Making a ticket on the board is not available in this version.'));
}

/** WordPress edition only (the hosted version is parked). */
export function stepTicket(
  _db: SupabaseClient,
  _ticketId: string,
  _step: { decision: 'handoff'; assignee_id: string; next_action: NextAction; comment?: string } | { decision: 'done' | 'changes' | 'close'; comment?: string },
): Promise<Ticket> {
  return Promise.reject(new ApiError('Handoffs are not available in this version.'));
}

/** WordPress edition only (the hosted version is parked). */
export function splitComment(_db: SupabaseClient, _ticketId: string, _commentId: string): Promise<Ticket> {
  return Promise.reject(new ApiError('Making a ticket from a comment is not available in this version.'));
}

/** WordPress edition only (the hosted version is parked). */
export function editComment(_db: SupabaseClient, _ticketId: string, _commentId: string, _body: string, _format: 'text' | 'md', _attachments?: string[]): Promise<Comment> {
  return Promise.reject(new ApiError('Editing comments is not available in this version.'));
}

/** WordPress edition only (the hosted version is parked). */
export function deleteComment(_db: SupabaseClient, _ticketId: string, _commentId: string): Promise<void> {
  return Promise.reject(new ApiError('Deleting comments is not available in this version.'));
}

export async function listMentions(db: SupabaseClient, commentIds: string[]): Promise<Mention[]> {
  if (commentIds.length === 0) return [];
  const { data, error } = await db.from('mentions').select('comment_id,user_id').in('comment_id', commentIds);
  if (error) {
    console.error(error.message);
    return [];
  }
  return data as Mention[];
}

// Notifications: only yours (the database hides everyone else's).
const NOTIFICATION_COLS = 'id,kind,created_at,read_at,actor_id,ticket_id,ticket:tickets(number,title,body,project_id,project:projects(ticket_prefix,name))';

export async function listNotifications(db: SupabaseClient): Promise<Notification[]> {
  const { data, error } = await db.from('notifications').select(NOTIFICATION_COLS).order('created_at', { ascending: false }).limit(30);
  if (error) fail(error, 'Could not load your notifications.');
  return data as unknown as Notification[];
}

export async function countUnreadNotifications(db: SupabaseClient): Promise<number> {
  const { count, error } = await db.from('notifications').select('id', { count: 'exact', head: true }).is('read_at', null);
  if (error) fail(error, 'Could not load your notifications.');
  return count ?? 0;
}

/** One notification, or every unread one when no id is given. */
export async function markNotificationsRead(db: SupabaseClient, id?: string): Promise<void> {
  let q = db.from('notifications').update({ read_at: new Date().toISOString() }).is('read_at', null);
  if (id) q = q.eq('id', id);
  const { error } = await q;
  if (error) fail(error, 'Could not mark as read.');
}
