import { NewTicketDialog } from './NewTicketDialog';
import { settingsUrl } from '../config';
import { useCallback, useEffect, useMemo, useRef, useState, type FormEvent } from 'react';
import { useLive } from '../live';
import {
  ApiError,
  archiveDoneTickets,
  createColumn,
  createGroup,
  deleteColumn,
  deleteGroup,
  deleteTag,
  getMyRole,
  getProject,
  listArchivedTickets,
  listPeople,
  loadBoard,
  renameColumn,
  renameGroup,
  renameTag,
  saveColumnMoves,
  saveGroupMoves,
  saveGroupPref,
  saveTicketMoves,
  searchTickets,
  setColumnDone,
  setColumnNoAction,
  setColumnGroup,
  updateTicket,
  type TicketPatch,
} from '../api';
import { useDragScroll } from '../drag-scroll';
import {
  applyColumnMoves,
  applyGroupMoves,
  applyTicketMoves,
  flatColumns,
  groupStats,
  groupTickets,
  isCollapsed,
  layoutBoard,
  splitStages,
  type Block,
  columnNameTaken,
  nextColumnPosition,
  nextGroupPosition,
  planColumnDelete,
  planKeyboardMove,
  planSetGroup,
  planShift,
  planTicketMove,
  sortGroups,
  type Target,
  type TicketMove,
} from '../board';
import { useAuth } from '../auth';
import { appRoot, isWp } from '../edition';
import { activeFilterCount, BOARD_SORTS, openWorkload, boardStats, browserOptions, filterTickets, filtersToSearch, pageCounts, parseFilters, sortColumn, todayString, type BoardSort, type Filters } from '../filters';
import { ticketLabel } from '../format';
import { boardPath, navigate, setSearch, ticketPath, useSearch } from '../router';
import { supabase } from '../supabase';
import { type Column, type ColumnGroup, type GroupPref, type Person, type Project, type Role, type Tag, type TicketSummary, type TicketTag, type TicketType } from '../types';
import { BoardColumn } from './BoardColumn';
import { BoardGroup } from './BoardGroup';
import { DeleteColumnDialog } from './DeleteColumnDialog';
import { ListView } from './ListView';
import { ArchiveView } from './ArchiveView';
import { NotificationBell } from './NotificationBell';
import { ProjectPeople } from './ProjectPeople';
import { CoffeeCard, FilterChips, Stats, TopBar, ViewTabs, type View } from './Shell';
import { CardInfoContext, type CommentCount } from './card-info';
import { Empty, ErrorBox, Loading } from './States';
import { TicketDetail } from './TicketDetail';

/** The notification bell is switched off for now (owner, 2026-12-02); set to true to bring it back. */
const SHOW_BELL = false;

export function BoardPage({ projectId, ticketId }: { projectId: string; ticketId: string | null }) {
  const [project, setProject] = useState<Project | null | undefined>(undefined);
  // Decides what the screen offers. The database enforces the same rules on every request.
  const [role, setRole] = useState<Role>('client');
  const [people, setPeople] = useState<Person[]>([]);
  const [columns, setColumns] = useState<Column[]>([]);
  const [groups, setGroups] = useState<ColumnGroup[]>([]);
  const [prefs, setPrefs] = useState<Record<string, GroupPref>>({}); // this person's folded/unfolded choices
  const [types, setTypes] = useState<TicketType[]>([]);
  const [making, setMaking] = useState(false);
  const userId = useAuth().session?.user.id ?? null;
  const [tickets, setTickets] = useState<TicketSummary[]>([]);
  const [tags, setTags] = useState<Tag[]>([]);
  const [ticketTags, setTicketTags] = useState<TicketTag[]>([]);
  const [unread, setUnread] = useState<Set<string>>(new Set());
  const [commentCounts, setCommentCounts] = useState<Map<string, CommentCount>>(new Map());
  const [cutOff, setCutOff] = useState<{ shown: number; total: number } | null>(null);
  const [archiveLoading, setArchiveLoading] = useState(false);
  const [archived, setArchived] = useState<TicketSummary[]>([]);
  const [searchText, setSearchText] = useState<string | null>(null); // not in the address bar (see filters.ts)
  const [searchResults, setSearchResults] = useState<TicketSummary[] | null>(null);
  const search = useSearch();
  const filters = useMemo(() => parseFilters(search), [search]);
  const [loaded, setLoaded] = useState(false);
  const [loadError, setLoadError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null); // problems after loading
  const [announce, setAnnounce] = useState('');
  const [deleting, setDeleting] = useState<Column | null>(null);
  const [busy, setBusy] = useState(false);

  const applyBoard = useCallback((b: Awaited<ReturnType<typeof loadBoard>>) => {
    setColumns(b.columns);
    setGroups(b.groups);
    setPrefs(Object.fromEntries(b.prefs.map((x) => [x.group_id, x])));
    setTypes(b.types);
    setTickets(b.tickets);
    setTags(b.tags);
    setTicketTags(b.ticketTags);
    setUnread(new Set(b.unread));
    setCommentCounts(new Map((b.comments ?? []).map((c) => [c.ticket_id, { total: c.total, unread: c.unread }])));
    setCutOff(b.truncated && b.total ? { shown: b.tickets.length, total: b.total } : null);
  }, []);

  // Live updates: other people's new tickets, moves and comment counts appear without a reload.
  // An answer is dropped if this person changed something meanwhile (or a save is still on its
  // way), so it can never undo what they just did; the next round brings it in.
  const edits = useRef(0); // bumped when a change starts and when it ends
  const saving = useRef(0); // changes still being saved
  const refreshQuietly = useCallback(async () => {
    const before = edits.current;
    if (saving.current > 0) return;
    const b = await loadBoard(supabase, projectId);
    if (edits.current !== before || saving.current > 0) return;
    applyBoard(b);
  }, [projectId, applyBoard]);

  const load = useCallback(() => {
    setLoadError(null);
    getProject(supabase, projectId)
      .then(async (p) => {
        let r: Role = 'client';
        let ppl: Person[] = [];
        if (p) {
          [r, ppl] = await Promise.all([getMyRole(supabase, p), listPeople(supabase, p.id).catch(() => [])]);
          // Done tickets past the project's "archive after" time leave the board (team members run it).
          // WordPress: the same call also deletes recordings past the owner's "delete after N months" (W4b).
          if (r === 'member' && (p.archive_after_days || isWp)) await archiveDoneTickets(supabase, p.id);
        }
        return [p, r, ppl, await loadBoard(supabase, projectId)] as const;
      })
      .then(([p, r, ppl, b]) => {
        setRole(r);
        setPeople(ppl);
        setProject(p);
        applyBoard(b);
        setLoaded(true);
      })
      .catch((e: Error) => setLoadError(e.message));
  }, [projectId, applyBoard]);
  useEffect(load, [load]);
  useLive(refreshQuietly, loaded && !loadError && !busy && !deleting);

  const blocks = useMemo(() => layoutBoard(groups, columns), [groups, columns]);
  const sorted = useMemo(() => flatColumns(blocks), [blocks]); // columns in the order shown
  const staged = useMemo(() => splitStages(blocks), [blocks]); // 0.15.0: New | In progress | review, Done
  const ordered = useMemo(() => sorted.map((c, i) => ({ ...c, position: i })), [sorted]);
  const grouped = useMemo(() => groupTickets(sorted, tickets), [sorted, tickets]);
  const typeById = useMemo(() => new Map(types.map((t) => [t.id, t])), [types]);
  const sortedGroups = useMemo(() => sortGroups(groups), [groups]);
  const prefix = project?.ticket_prefix ?? 'PRJ';
  const names = useMemo(() => Object.fromEntries(people.map((p) => [p.user_id, p.display_name])), [people]);
  const cardInfo = useMemo(() => ({ names, myId: userId, comments: commentCounts }), [names, userId, commentCounts]);
  const tagIds = useMemo(() => {
    const m = new Map<string, Set<string>>();
    for (const x of ticketTags) m.set(x.ticket_id, (m.get(x.ticket_id) ?? new Set<string>()).add(x.tag_id));
    return m;
  }, [ticketTags]);
  const tagsById = useMemo(() => new Map(tags.map((t) => [t.id, t])), [tags]);
  const filterCtx = useMemo(
    () => ({ me: userId, today: todayString(), columns, types, tagIds }),
    [userId, columns, types, tagIds],
  );
  // What the board shows: the filters narrow the open tickets. A search or "include archived" shows the list.
  const boardTickets = useMemo(() => filterTickets(tickets, filters, filterCtx), [tickets, filters, filterCtx]);
  const boardGrouped = useMemo(() => {
    const grouped = groupTickets(sorted, boardTickets);
    if (filters.sort === 'manual') return grouped;
    const nameOf = (id: string) => names[id] ?? '';
    return new Map([...grouped].map(([col, list]) => [col, sortColumn(list, filters.sort, nameOf)]));
  }, [sorted, boardTickets, filters.sort, names]);
  const listTickets = useMemo(
    () => filterTickets(searchResults ?? (filters.archived ? [...tickets, ...archived] : tickets), filters, filterCtx),
    [searchResults, filters, tickets, archived, filterCtx],
  );
  const pageList = useMemo(() => pageCounts(tickets), [tickets]);
  const browsers = useMemo(() => browserOptions(tickets), [tickets]);
  const stats = useMemo(() => boardStats(tickets, columns, todayString()), [tickets, columns]);
  // 0.14.2: who has how many open tickets ("You 30", "Mia 20"): the buttons at the top of the board.
  // Open = not in a "done" column. Me first, then most tickets first.
  const workload = useMemo(() => openWorkload(tickets, columns, userId), [tickets, columns, userId]);
  const view: View = filters.view === 'archive' ? 'archive' : filters.mine ? 'mine' : filters.view;
  const boardRef = useDragScroll<HTMLDivElement>();
  const showArchive = filters.view === 'archive' && searchResults === null;
  const showList = !showArchive && (filters.view === 'list' || filters.archived || searchResults !== null);
  const narrowed = activeFilterCount(filters) > 0;

  // Archived tickets are only fetched when asked for (the Archive view, or "include archived").
  const wantArchive = filters.archived || filters.view === 'archive';
  const loadArchive = useCallback(() => {
    setArchiveLoading(true);
    listArchivedTickets(supabase, projectId)
      .then(setArchived)
      .catch((e: Error) => setNotice(e.message))
      .finally(() => setArchiveLoading(false));
  }, [projectId]);
  useEffect(() => {
    if (wantArchive) loadArchive();
  }, [wantArchive, loadArchive]);

  function changeView(v: View) {
    if (searchText !== null) clearSearch();
    if (v === 'mine') changeFilters({ ...filters, view: 'board', mine: true, assignee: null, archived: false });
    else changeFilters({ ...filters, view: v, mine: false, archived: false });
  }

  async function unarchive(id: string) {
    setNotice(null);
    try {
      await updateTicket(supabase, id, { archived_at: null });
      setArchived((cur) => cur.filter((t) => t.id !== id));
      load();
    } catch (e) {
      setNotice(e instanceof ApiError ? e.message : 'Could not bring the ticket back.');
    }
  }

  function changeFilters(next: Filters) {
    if (next.sort !== filters.sort) rememberSort(projectId, next.sort);
    setSearch(filtersToSearch(next));
  }

  // The sort is remembered per person and project (this browser), so the board opens the way you left it.
  const askedSort = new URLSearchParams(search).has('sort');
  useEffect(() => {
    if (askedSort) return;
    const saved = savedSort(projectId);
    if (saved !== 'manual') setSearch(filtersToSearch({ ...filters, sort: saved }));
    // Only when the board opens (or the project changes): later changes go through changeFilters.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [projectId]);

  async function runSearch(text: string) {
    setNotice(null);
    try {
      setSearchResults(await searchTickets(supabase, projectId, text));
      setSearchText(text);
    } catch (e) {
      setNotice(e instanceof ApiError ? e.message : 'Could not search.');
    }
  }

  function clearSearch() {
    setSearchText(null);
    setSearchResults(null);
  }

  const markSeen = useCallback((id: string) => {
    setCommentCounts((cur) => {
      const c = cur.get(id);
      if (!c || c.unread === 0) return cur;
      return new Map(cur).set(id, { ...c, unread: 0 });
    });
    setUnread((cur) => {
      if (!cur.has(id)) return cur;
      const next = new Set(cur);
      next.delete(id);
      return next;
    });
  }, []);

  function ticketTagsChanged(id: string, ids: string[], newTag?: Tag) {
    if (newTag) setTags((cur) => [...cur, newTag].sort((a, b) => a.name.localeCompare(b.name)));
    setTicketTags((cur) => [...cur.filter((x) => x.ticket_id !== id), ...ids.map((tag_id) => ({ ticket_id: id, tag_id }))]);
  }

  async function renameTagTo(tag: Tag, name: string) {
    setNotice(null);
    try {
      await renameTag(supabase, tag.id, name);
      setTags((cur) => cur.map((t) => (t.id === tag.id ? { ...t, name } : t)).sort((a, b) => a.name.localeCompare(b.name)));
    } catch (e) {
      setNotice(e instanceof ApiError ? e.message : 'Could not rename the tag.');
    }
  }

  async function deleteTagNow(tag: Tag) {
    setNotice(null);
    try {
      await deleteTag(supabase, tag.id);
      setTags((cur) => cur.filter((t) => t.id !== tag.id));
      setTicketTags((cur) => cur.filter((x) => x.tag_id !== tag.id));
      if (filters.tag === tag.id) changeFilters({ ...filters, tag: null });
    } catch (e) {
      setNotice(e instanceof ApiError ? e.message : 'Could not delete the tag.');
    }
  }

  /** Show the change at once, save it, and put things back if saving fails. */
  async function optimistic(apply: () => void, rollback: () => void, save: () => Promise<void>) {
    setNotice(null);
    edits.current++;
    saving.current++;
    apply();
    try {
      await save();
    } catch (e) {
      rollback();
      setNotice(e instanceof ApiError ? e.message : 'Something went wrong. Your change was not saved.');
    } finally {
      saving.current--;
      edits.current++;
    }
  }

  function moveTickets(moves: TicketMove[], ticketIdToFocus?: string) {
    if (moves.length === 0) return;
    const before = tickets;
    const first = moves[0];
    const t = first && tickets.find((x) => x.id === first.id);
    const dest = first && columns.find((c) => c.id === first.column_id);
    void optimistic(
      () => setTickets((cur) => applyTicketMoves(cur, moves)),
      () => setTickets(before),
      () => saveTicketMoves(supabase, moves),
    );
    if (t && dest) setAnnounce(`Moved ${ticketLabel(prefix, t.number)} to ${dest.name}`);
    if (ticketIdToFocus) {
      requestAnimationFrame(() =>
        appRoot().querySelector<HTMLElement>(`[data-ticket-open="${CSS.escape(ticketIdToFocus)}"]`)?.focus(),
      );
    }
  }

  /** One step left or right: a column inside its group, or a whole group / loose column on the board. */
  function shift(target: Target, delta: -1 | 1) {
    const plan = planShift(blocks, target, delta);
    if (!plan) return;
    const beforeColumns = columns;
    const beforeGroups = groups;
    void optimistic(
      () => {
        setColumns((cur) => applyColumnMoves(cur, plan.columns));
        setGroups((cur) => applyGroupMoves(cur, plan.groups));
      },
      () => {
        setColumns(beforeColumns);
        setGroups(beforeGroups);
      },
      async () => {
        await Promise.all([
          plan.columns.length > 0 ? saveColumnMoves(supabase, plan.columns) : undefined,
          plan.groups.length > 0 ? saveGroupMoves(supabase, plan.groups) : undefined,
        ]);
      },
    );
  }

  function setGroupOf(col: Column, groupId: string | null) {
    const plan = planSetGroup(blocks, col.id, groupId);
    if (!plan) return;
    const beforeColumns = columns;
    const beforeGroups = groups;
    void optimistic(
      () => {
        setColumns((cur) => applyColumnMoves(cur, plan.moves.columns).map((c) => (c.id === col.id ? { ...c, group_id: groupId } : c)));
        setGroups((cur) => applyGroupMoves(cur, plan.moves.groups));
      },
      () => {
        setColumns(beforeColumns);
        setGroups(beforeGroups);
      },
      async () => {
        await setColumnGroup(supabase, col.id, groupId);
        await Promise.all([
          plan.moves.columns.length > 0 ? saveColumnMoves(supabase, plan.moves.columns) : undefined,
          plan.moves.groups.length > 0 ? saveGroupMoves(supabase, plan.moves.groups) : undefined,
        ]);
      },
    );
  }

  async function addGroup(name: string) {
    setNotice(null);
    try {
      const g = await createGroup(supabase, projectId, name, nextGroupPosition(groups));
      setGroups((cur) => [...cur, g]);
    } catch (e) {
      setNotice(e instanceof ApiError ? e.message : 'Could not add the group.');
    }
  }

  function renameGroupTo(group: ColumnGroup, name: string) {
    const before = groups;
    void optimistic(
      () => setGroups((cur) => cur.map((g) => (g.id === group.id ? { ...g, name } : g))),
      () => setGroups(before),
      () => renameGroup(supabase, group.id, name),
    );
  }

  function removeGroup(group: ColumnGroup) {
    if (!window.confirm(`Delete the group "${group.name}"? Its columns stay on the board, just not grouped.`)) return;
    const beforeColumns = columns;
    const beforeGroups = groups;
    void optimistic(
      () => {
        setGroups((cur) => cur.filter((g) => g.id !== group.id));
        setColumns((cur) => cur.map((c) => (c.group_id === group.id ? { ...c, group_id: null } : c)));
      },
      () => {
        setGroups(beforeGroups);
        setColumns(beforeColumns);
      },
      () => deleteGroup(supabase, group.id),
    );
  }

  /** Fold or unfold for this person only. Remembered, and counts as "looked at it" for the new badge. */
  function toggleGroup(group: ColumnGroup) {
    const next: GroupPref = { group_id: group.id, collapsed: !isCollapsed(group, prefs[group.id]), seen_at: new Date().toISOString() };
    const before = prefs;
    void optimistic(
      () => setPrefs((cur) => ({ ...cur, [group.id]: next })),
      () => setPrefs(before),
      async () => {
        if (userId) await saveGroupPref(supabase, userId, group, next);
      },
    );
  }

  function rename(col: Column, name: string) {
    if (columnNameTaken(columns, name, col.id)) {
      setNotice(`There is already a column called “${name.trim()}”. Pick a different name.`);
      return;
    }
    setNotice(null);
    const before = columns;
    void optimistic(
      () => setColumns((cur) => cur.map((c) => (c.id === col.id ? { ...c, name } : c))),
      () => setColumns(before),
      () => renameColumn(supabase, col.id, name),
    );
  }

  async function confirmDelete(col: Column, destId: string) {
    setBusy(true);
    setNotice(null);
    try {
      const moves = planColumnDelete(columns, tickets, col.id, destId);
      if (moves.length > 0) await saveTicketMoves(supabase, moves);
      await deleteColumn(supabase, col.id);
      setTickets((cur) => applyTicketMoves(cur, moves));
      setColumns((cur) => cur.filter((c) => c.id !== col.id));
      setDeleting(null);
    } catch (e) {
      setNotice(e instanceof ApiError ? e.message : 'Could not delete the column.');
      load(); // some tickets may already have moved: show the truth
      setDeleting(null);
    } finally {
      setBusy(false);
    }
  }

  function toggleDone(col: Column) {
    const before = columns;
    void optimistic(
      () =>
        setColumns((cur) =>
          cur.map((c) => (c.id === col.id ? { ...c, is_done: !c.is_done, ...(c.stage ? { stage: c.is_done ? ('work' as const) : ('done' as const) } : {}) } : c)),
        ),
      () => setColumns(before),
      async () => {
        await setColumnDone(supabase, col.id, !col.is_done);
        if (col.stage) load(); // 0.15.0: it changed stage, so it moved on the board
      },
    );
  }

  function toggleNoAction(col: Column) {
    const before = columns;
    void optimistic(
      () =>
        setColumns((cur) =>
          cur.map((c) =>
            c.id !== col.id
              ? c
              : // 0.15.1: an In progress column moves to Notes & resources (out of its group) and back.
                { ...c, no_action: !c.no_action, ...(c.stage === 'work' || c.stage === 'notes' ? { stage: c.no_action ? ('work' as const) : ('notes' as const), group_id: null } : {}) },
          ),
        ),
      () => setColumns(before),
      async () => {
        await setColumnNoAction(supabase, col.id, !col.no_action);
        if (col.stage) load(); // 0.15.1: the server put it in its area and renumbered the board
      },
    );
  }

  function patchTicket(id: string, fields: TicketPatch) {
    edits.current++;
    setTickets((cur) => cur.map((t) => (t.id === id ? { ...t, ...fields } : t)));
    if ('archived_at' in fields) load(); // brought back from the archive: show it on the board again
  }

  async function addColumn(name: string) {
    setNotice(null);
    if (columnNameTaken(columns, name)) {
      setNotice(`There is already a column called “${name.trim()}”. Pick a different name.`);
      return;
    }
    try {
      const col = await createColumn(supabase, projectId, name, nextColumnPosition(columns));
      setColumns((cur) => [...cur, col]);
      if (col.stage) load(); // 0.15.0: the server put it in In progress and renumbered the board
    } catch (e) {
      setNotice(e instanceof ApiError ? e.message : 'Could not add the column.');
    }
  }

  const renderColumn = (col: Column) => {
    const target: Target = { kind: 'column', id: col.id };
    return (
      <BoardColumn
        key={col.id}
        column={col}
        count={sorted.length}
        canShiftLeft={planShift(blocks, target, -1) !== null}
        canShiftRight={planShift(blocks, target, 1) !== null}
        groups={sortedGroups}
        types={typeById}
        tickets={boardGrouped.get(col.id) ?? []}
        progress={(sorted.findIndex((c) => c.id === col.id) + 1) / Math.max(1, sorted.length)}
        // With a filter on, a dragged card still moves; it goes to the end of the column (0.13.3).
        unread={unread}
        tagIds={tagIds}
        tagsById={tagsById}
        allColumns={sorted}
        prefix={prefix}
        canEdit={role === 'member'}
        onOpenTicket={(id) => navigate(pathOf(id) + search)}
        onKeyMove={(id, dir) => moveTickets(planKeyboardMove(ordered, tickets, id, dir), id)}
        // While sorted, the stack order is the sort's: a dropped ticket just joins the column.
        onDropTicket={(id, index) => moveTickets(planTicketMove(tickets, id, col.id, filters.sort === 'manual' && !narrowed ? index : Number.MAX_SAFE_INTEGER), id)}
        onRename={(name) => rename(col, name)}
        onShift={(d) => shift(target, d)}
        onSetGroup={(g) => setGroupOf(col, g)}
        onDelete={() => setDeleting(col)}
        onToggleDone={() => toggleDone(col)}
        onToggleNoAction={isWp ? () => toggleNoAction(col) : undefined}
      />
    );
  };

  const renderBlock = (b: Block) => {
    if (b.kind === 'column') return renderColumn(b.column);
    const pref = prefs[b.group.id];
    const collapsed = isCollapsed(b.group, pref);
    const target: Target = { kind: 'group', id: b.group.id };
    return (
      <BoardGroup
        key={b.group.id}
        group={b.group}
        stats={groupStats(b.columns, tickets, pref?.seen_at ?? null)}
        collapsed={collapsed}
        canEdit={isMember}
        showUnassigned={isMember}
        canShiftLeft={planShift(blocks, target, -1) !== null}
        canShiftRight={planShift(blocks, target, 1) !== null}
        onToggle={() => toggleGroup(b.group)}
        onRename={(name) => renameGroupTo(b.group, name)}
        onShift={(d) => shift(target, d)}
        onDelete={() => removeGroup(b.group)}
      >
        {b.columns.map(renderColumn)}
      </BoardGroup>
    );
  };

  /** Address of an open ticket: #/t/<number> in the WordPress build (see ticketPath). */
  const pathOf = (id: string | null) => (id ? ticketPath(projectId, id, tickets.find((t) => t.id === id)?.number) : boardPath(projectId));

  if (loadError) return <ErrorBox message={loadError} onRetry={load} />;
  if (!loaded) return <Loading what="Loading the board" />;
  if (!project) return <Empty title="Project not found">It may have been removed, or you may not have access.</Empty>;

  const openTicket = (id: string | null) => navigate(pathOf(id) + search);
  const isMember = role === 'member';
  const widgetSnippet = `<script src="YOUR-WIDGET-ADDRESS/widget.js" data-project="${project.public_key}" data-turnstile-site-key="YOUR-TURNSTILE-SITE-KEY" async></script>`;

  return (
    <CardInfoContext.Provider value={cardInfo}>
    <div className="eh-shell">
    <div className="board-page eh-main">
      <TopBar
        project={project.name}
        searchText={searchText}
        onSearch={(t) => void runSearch(t)}
        onClearSearch={clearSearch}
        tabs={<ViewTabs view={view} onView={changeView} />}
        right={
          <>
            <button type="button" className="btn btn-small btn-icon" onClick={load} aria-label="Refresh" title="Refresh">
              <svg aria-hidden="true" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
                <path d="M20 11a8 8 0 1 0-2.3 5.7M20 4v7h-7" />
              </svg>
            </button>
            {!isWp && (
              <a
                className="btn btn-small"
                href="/"
                onClick={(e) => {
                  e.preventDefault();
                  navigate('/');
                }}
              >
                All projects
              </a>
            )}
            {isWp && isMember && (
              <button type="button" className="btn btn-small btn-primary" onClick={() => setMaking(true)}>
                + New<span className="btn-label-long"> ticket</span>
              </button>
            )}
            {settingsUrl() && (
              <a className="btn btn-small btn-settings" href={settingsUrl() ?? undefined} title="Settings">
                <svg aria-hidden="true" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
                  <circle cx="12" cy="12" r="3" />
                  <path d="M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z" />
                </svg>
                <span className="btn-label-long">Settings</span>
              </a>
            )}
            {isWp && SHOW_BELL && <NotificationBell />}
          </>
        }
      />
      <div className="title-row">
        <div className="title-text">
          {isMember && workload.length > 0 ? (
            <>
              <h1 className="sr-only">Feedback</h1>
              <div className="task-buttons" role="group" aria-label="Who has what">
                {workload.map(([uid, n]) => {
                  const me = uid === userId;
                  const key = me ? 'me' : uid;
                  const name = me ? 'You' : (names[uid] ?? 'Someone');
                  const on = !filters.mine && filters.assignee === key;
                  return (
                    <button
                      key={uid}
                      type="button"
                      className="task-button"
                      aria-pressed={on}
                      onClick={() => changeFilters(on ? { ...filters, assignee: null } : { ...filters, view: filters.view === 'archive' ? 'board' : filters.view, mine: false, assignee: key, archived: false })}
                      title={on ? 'Show everyone again' : me ? 'Show only the tickets assigned to you' : `Show only the tickets assigned to ${name}`}
                    >
                      {name} <span className="task-count">{n}</span>
                    </button>
                  );
                })}
              </div>
            </>
          ) : (
            <h1>Feedback</h1>
          )}
          {!isMember && (
            <p className="muted small">
              {project.client_visibility === 'all_clients' ? 'You can see feedback from everyone invited to this project.' : 'You can see the feedback you sent.'} When a ticket is ready, you check it and press “Done”.
            </p>
          )}
        </div>
        <Stats open={stats.open} overdue={stats.overdue} awaiting={stats.awaiting} />
      </div>
      {isMember && !isWp && (
        <>
          <details className="panel small">
            <summary>Add the feedback button to a website</summary>
            <p>Paste this into the website’s page (it is not a secret, but only the allowed domains can send feedback):</p>
            <pre className="code">{widgetSnippet}</pre>
          </details>
          <ProjectPeople
            project={project}
            people={people}
            onProjectChanged={setProject}
            onPeopleChanged={() => listPeople(supabase, project.id).then(setPeople).catch(() => undefined)}
          />
        </>
      )}
      {!showArchive && (
        <FilterChips
          filters={filters}
          onChange={changeFilters}
          people={people}
          tags={tags}
          types={types}
          browsers={browsers}
          pages={pageList}
          right={
            <>
            {!showList && (
              <label className="sort-pick">
                <span>Sort</span>
                <select value={filters.sort} onChange={(e) => changeFilters({ ...filters, sort: e.target.value as BoardSort })}>
                  {BOARD_SORTS.map((s) => (
                    <option key={s.value} value={s.value}>
                      {s.label}
                    </option>
                  ))}
                </select>
              </label>
            )}
            </>
          }
        />
      )}
      {filters.mine && !showArchive && <p className="muted small hint">My work: tickets assigned to you, or waiting for your review, that are not Done yet.</p>}

      {cutOff && (
        <p className="state state-error" role="status">
          Showing {cutOff.shown} of {cutOff.total} tickets. The rest are not on the board yet: archive or delete finished ones.
        </p>
      )}
      {notice && (
        <div className="state state-error" role="alert">
          <p>{notice}</p>
          <button type="button" className="btn btn-small" onClick={() => setNotice(null)}>
            Dismiss
          </button>
        </div>
      )}
      <p className="sr-only" role="status" aria-live="polite">
        {announce}
      </p>

      {searchResults !== null && (
        <p className="muted small hint" role="status">
          {searchResults.length === 0 ? 'Nothing found' : `${listTickets.length} of ${searchResults.length} found`} for “{searchText}”, archived tickets included.
          {listTickets.length < searchResults.length && ' Your filters are hiding the rest (see “Clear filters”).'}
        </p>
      )}
      {showArchive ? (
        <ArchiveView tickets={archived} loading={archiveLoading} prefix={prefix} canUnarchive={isMember} onOpen={(id) => openTicket(id)} onUnarchive={unarchive} />
      ) : showList ? (
        <div className="list-wrap">
          <ListView
            tickets={listTickets}
            prefix={prefix}
            columns={sorted}
            types={types}
            names={names}
            tags={tags}
            tagIds={tagIds}
            unread={unread}
            onOpen={openTicket}
          />
        </div>
      ) : (
      <div className="board" role="group" aria-label="Board" ref={boardRef}>
        {staged ? (
          <>
            {staged.before.map(renderBlock)}
            {/* 0.15.0: the fixed In progress stage holds the team's own columns and groups. */}
            <section className="stage-work" aria-label="In progress">
              <h2 className="stage-head">In progress</h2>
              <div className="stage-body">{staged.work.map(renderBlock)}</div>
            </section>
            {staged.after.map(renderBlock)}
            {/* 0.15.1: "No action needed" columns (e.g. Resources) sit in their own area after Done. */}
            {staged.notes.length > 0 && (
              <section className="stage-work stage-notes" aria-label="Notes">
                <h2 className="stage-head">Notes</h2>
                <div className="stage-body">{staged.notes.map(renderBlock)}</div>
              </section>
            )}
          </>
        ) : (
          blocks.map(renderBlock)
        )}
        {isMember && <AddToBoard onAddColumn={addColumn} onAddGroup={addGroup} />}
      </div>
      )}
      {isMember && !showList && !showArchive && (
        <p className="muted small hint">
          Drag a ticket to move it (hold it near the edge to scroll). Drag empty board space to slide the board sideways. With the keyboard: focus a ticket and press Alt + arrow keys.
        </p>
      )}
      {tickets.length === 0 && !showArchive && <Empty title="No tickets yet">Feedback sent from your website will show up in the first column.</Empty>}

      {making && (
        <NewTicketDialog
          columns={sorted}
          types={types}
          people={people}
          myId={userId}
          onCancel={() => setMaking(false)}
          onCreated={(t) => {
            setMaking(false);
            load();
            // The new ticket is not in the board's list yet, so pass its number along (#/t/22).
            navigate(ticketPath(projectId, t.id, t.number) + search);
          }}
        />
      )}

      {deleting && (
        <DeleteColumnDialog
          column={deleting}
          others={sorted.filter((c) => c.id !== deleting.id)}
          ticketCount={(grouped.get(deleting.id) ?? []).length}
          busy={busy}
          onCancel={() => setDeleting(null)}
          onConfirm={(dest) => void confirmDelete(deleting, dest)}
        />
      )}

      {ticketId && (
        <TicketDetail
          key={ticketId}
          ticketId={ticketId}
          prefix={prefix}
          columns={sorted}
          role={role}
          people={people}
          types={types}
          tags={tags}
          tagIds={[...(tagIds.get(ticketId) ?? [])]}
          onTagsChanged={ticketTagsChanged}
          onRenameTag={renameTagTo}
          onDeleteTag={deleteTagNow}
          onSeen={markSeen}
          onDeleted={(id) => {
            setTickets((cur) => cur.filter((t) => t.id !== id));
            setArchived((cur) => cur.filter((t) => t.id !== id));
            setSearchResults((cur) => (cur ? cur.filter((t) => t.id !== id) : cur));
            openTicket(null);
          }}
          onChanged={patchTicket}
          onSignedOff={load}
          onCreated={load}
          onClose={() => openTicket(null)}
          onMove={(cid) => moveTickets(planTicketMove(tickets, ticketId, cid, Number.MAX_SAFE_INTEGER))}
          columnId={tickets.find((t) => t.id === ticketId)?.column_id ?? null}
        />
      )}
      <div className="board-foot">
        <CoffeeCard />
      </div>
    </div>
    </div>
    </CardInfoContext.Provider>
  );
}

/**
 * One quiet "+ Add column or group" at the end of the board. Opened: a name, then "Add column"
 * or "Add group" (a new group is filled from a column's ⋯ menu).
 */
function AddToBoard({ onAddColumn, onAddGroup }: { onAddColumn: (name: string) => Promise<void>; onAddGroup: (name: string) => Promise<void> }) {
  const [open, setOpen] = useState(false);
  const [name, setName] = useState('');
  const [busy, setBusy] = useState(false);
  const [made, setMade] = useState<string | null>(null);
  async function add(kind: 'column' | 'group') {
    const n = name.trim();
    if (!n) return;
    setBusy(true);
    await (kind === 'column' ? onAddColumn(n) : onAddGroup(n));
    setName('');
    setBusy(false);
    setMade(kind === 'group' ? 'Group added. Use a column’s ⋯ menu to put it in the group.' : null);
    if (kind === 'column') setOpen(false);
  }
  if (!open)
    return (
      <div className="column-add column-add-closed">
        <button type="button" className="btn btn-small add-board-btn" onClick={() => setOpen(true)}>
          + Add column or group
        </button>
      </div>
    );
  return (
    <form
      className="column column-add"
      onSubmit={(e: FormEvent) => {
        e.preventDefault();
        void add('column');
      }}
    >
      <label htmlFor="new-col">Name</label>
      <input id="new-col" maxLength={80} autoFocus value={name} onChange={(e) => setName(e.target.value)} placeholder="e.g. Blocked" />
      <div className="row">
        <button type="submit" className="btn btn-small btn-primary" disabled={busy || !name.trim()}>
          Add column
        </button>
        <button type="button" className="btn btn-small" disabled={busy || !name.trim()} onClick={() => void add('group')}>
          Add group
        </button>
        <button type="button" className="btn btn-small btn-link" onClick={() => setOpen(false)}>
          Cancel
        </button>
      </div>
      {made && <p className="muted small">{made}</p>}
    </form>
  );
}

const SORT_KEY = (projectId: string) => `eh-board-sort:${projectId}`;

/** The sort this browser last used on this project ('manual' when none or unreadable). */
function savedSort(projectId: string): BoardSort {
  try {
    const v = window.localStorage.getItem(SORT_KEY(projectId));
    return BOARD_SORTS.some((s) => s.value === v) ? (v as BoardSort) : 'manual';
  } catch {
    return 'manual';
  }
}

function rememberSort(projectId: string, sort: BoardSort) {
  try {
    if (sort === 'manual') window.localStorage.removeItem(SORT_KEY(projectId));
    else window.localStorage.setItem(SORT_KEY(projectId), sort);
  } catch {
    // Private mode or storage full: the sort still works, it is just not remembered.
  }
}
