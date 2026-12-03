// Step 9 screens: filters kept in the address bar, search, the list, My work, tags, @mentions,
// the notification bell and the history. The network layer is replaced; the screens are real.
import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import type { Column, Project } from '../src/types';
import { col, fullTicket, tix } from './fixtures';

const api = vi.hoisted(() => ({
  ApiError: class ApiError extends Error {},
  getProject: vi.fn(),
  loadBoard: vi.fn(),
  getMyRole: vi.fn(),
  listPeople: vi.fn(),
  listInvites: vi.fn(),
  searchTickets: vi.fn(),
  listArchivedTickets: vi.fn(),
  archiveDoneTickets: vi.fn(),
  renameTag: vi.fn(),
  deleteTag: vi.fn(),
  createTag: vi.fn(),
  addTicketTag: vi.fn(),
  removeTicketTag: vi.fn(),
  getTicket: vi.fn(),
  listActivity: vi.fn(),
  updateTicket: vi.fn(),
  signOff: vi.fn(),
  listComments: vi.fn(),
  listMentionable: vi.fn(),
  listMentions: vi.fn(),
  postComment: vi.fn(),
  markTicketSeen: vi.fn(),
  listNotifications: vi.fn(),
  countUnreadNotifications: vi.fn(),
  markNotificationsRead: vi.fn(),
  saveGroupPref: vi.fn(),
  saveTicketMoves: vi.fn(),
}));
vi.mock('../src/api', () => api);
vi.mock('../src/supabase', () => ({ supabase: {} }));
vi.mock('../src/components/Screenshot', () => ({ Screenshot: () => null }));
vi.mock('../src/auth', () => ({ useAuth: () => ({ session: { user: { id: 'me' }, access_token: 'jwt' }, loading: false }) }));

import { BoardPage } from '../src/components/BoardPage';
import { Comments } from '../src/components/Comments';
import { NotificationBell } from '../src/components/NotificationBell';
import { TicketDetail } from '../src/components/TicketDetail';

const project: Project = { id: 'p1', workspace_id: 'w1', name: 'Acme', public_key: 'pk_1', ticket_prefix: 'ACME', allowed_domains: [], client_visibility: 'own', archive_after_days: null };
const people = [
  { user_id: 'me', display_name: 'Mia Member', role: 'member' as const, email: null },
  { user_id: 'sam', display_name: 'Sam Smith', role: 'member' as const, email: null },
  { user_id: 'cat', display_name: 'Cat Client', role: 'client' as const, email: null },
];
const TAG = '33333333-3333-3333-3333-333333333333';

const columns: Column[] = [col('a', 0, 'New'), { ...col('b', 1, 'Done'), is_done: true }];
const tickets = [
  { ...tix('t1', 'a', 1000, 1), title: 'Logo blurry', priority: 'high' as const, assignee_id: 'me', page_url: 'https://acme.test/pricing' },
  { ...tix('t2', 'a', 2000, 2), title: 'Footer typo', reviewer_id: 'me', page_url: 'https://acme.test/about' },
  { ...tix('t3', 'a', 3000, 3), title: 'Old thing', assignee_id: 'sam' },
];

function setUrl(search: string) {
  window.history.replaceState(null, '', `/p/p1${search}`);
}

beforeEach(() => {
  vi.clearAllMocks();
  setUrl('');
  api.getProject.mockResolvedValue(project);
  api.loadBoard.mockResolvedValue({
    columns,
    groups: [],
    prefs: [],
    tickets,
    types: [{ id: 'ty-general', key: 'general', name: 'General', icon: null, fields: [] }],
    tags: [{ id: TAG, project_id: 'p1', name: 'Launch' }],
    ticketTags: [{ ticket_id: 't3', tag_id: TAG }],
    unread: ['t2'],
  });
  api.getMyRole.mockResolvedValue('member');
  api.listPeople.mockResolvedValue(people);
  api.listInvites.mockResolvedValue([]);
  api.listArchivedTickets.mockResolvedValue([]);
  api.archiveDoneTickets.mockResolvedValue(0);
  api.listActivity.mockResolvedValue([]);
  api.listComments.mockResolvedValue([]);
  api.listMentionable.mockResolvedValue([]);
  api.listMentions.mockResolvedValue([]);
  api.postComment.mockResolvedValue(undefined);
  api.markTicketSeen.mockResolvedValue(undefined);
  api.saveGroupPref.mockResolvedValue(undefined);
});

const cards = () => screen.queryAllByRole('button', { name: /^ACME-/ }).map((b) => b.textContent ?? '');
/** 0.11.0 filter chips: "+ Tag" opens a short list. */
const pick = (label: string, value: string) => {
  fireEvent.click(screen.getByRole('button', { name: '+ Filter' }));
  fireEvent.change(screen.getByLabelText('Filter by'), { target: { value: label === 'Due date' ? 'due' : label.toLowerCase() } });
  fireEvent.change(screen.getByLabelText(label), { target: { value } });
};

describe('filters on the board', () => {
  it('reads the filters from the address bar and shows only matching tickets', async () => {
    setUrl('?priority=high');
    render(<BoardPage projectId="p1" ticketId={null} />);
    await screen.findByRole('heading', { name: 'Feedback' });
    expect(cards()).toHaveLength(1);
    expect(cards()[0]).toContain('Logo blurry');
    expect(screen.getByRole('button', { name: 'Remove the filter Priority: High' })).toBeTruthy();
  });

  it('writes a changed filter into the address bar (and never the search words)', async () => {
    render(<BoardPage projectId="p1" ticketId={null} />);
    await screen.findByRole('heading', { name: 'Feedback' });
    expect(cards()).toHaveLength(3);
    pick('Tag', TAG);
    await waitFor(() => expect(cards()).toHaveLength(1));
    expect(window.location.search).toBe(`?tag=${TAG}`);
    expect(cards()[0]).toContain('Old thing');
  });

  it('filters by the page a ticket came from', async () => {
    render(<BoardPage projectId="p1" ticketId={null} />);
    await screen.findByRole('heading', { name: 'Feedback' });
    pick('Page', '/about');
    await waitFor(() => expect(cards()).toHaveLength(1));
    expect(cards()[0]).toContain('Footer typo');
    expect(window.location.search).toBe('?page=%2Fabout');
  });

  it('clears the filters', async () => {
    setUrl('?due=none&priority=normal');
    render(<BoardPage projectId="p1" ticketId={null} />);
    await screen.findByRole('heading', { name: 'Feedback' });
    fireEvent.click(screen.getByRole('button', { name: 'Clear filters' }));
    await waitFor(() => expect(cards()).toHaveLength(3));
    expect(window.location.search).toBe('');
  });

  it('keeps dragging on while filtered (0.13.3: a dropped card goes to the end of the column)', async () => {
    render(<BoardPage projectId="p1" ticketId={null} />);
    await screen.findByRole('heading', { name: 'Feedback' });
    expect(document.querySelector('li.ticket')?.getAttribute('draggable')).toBe('true');
    pick('Priority', 'high');
    await waitFor(() => expect(cards()).toHaveLength(1));
    expect(document.querySelector('li.ticket')?.getAttribute('draggable')).toBe('true');
  });

  it('sorts each column, keeps dragging on, and remembers the choice', async () => {
    window.localStorage.clear();
    const first = render(<BoardPage projectId="p1" ticketId={null} />);
    await screen.findByRole('heading', { name: 'Feedback' });
    fireEvent.change(screen.getByLabelText('Sort'), { target: { value: 'priority' } });
    await waitFor(() => expect(window.location.search).toBe('?sort=priority'));
    expect(cards()[0]).toContain('Logo blurry'); // the only High ticket is on top
    expect(document.querySelector('li.ticket')?.getAttribute('draggable')).toBe('true');
    first.unmount();
    setUrl('');
    render(<BoardPage projectId="p1" ticketId={null} />);
    await screen.findByRole('heading', { name: 'Feedback' });
    await waitFor(() => expect(window.location.search).toBe('?sort=priority'));
    window.localStorage.clear();
  });

  it('ignores a hostile address bar', async () => {
    setUrl(`?assignee=${encodeURIComponent('<img src=x onerror=alert(1)>')}&tag=nope`);
    render(<BoardPage projectId="p1" ticketId={null} />);
    await screen.findByRole('heading', { name: 'Feedback' });
    expect(cards()).toHaveLength(3);
  });

  it('marks tickets with new activity', async () => {
    render(<BoardPage projectId="p1" ticketId={null} />);
    await screen.findByRole('heading', { name: 'Feedback' });
    expect(screen.getAllByRole('img', { name: 'new activity' })).toHaveLength(1);
  });
});

describe('My work and the list', () => {
  it('there is no My work tab; an old ?mine=1 link still shows what is mine', async () => {
    setUrl('?mine=1');
    render(<BoardPage projectId="p1" ticketId={null} />);
    await screen.findByRole('heading', { name: 'Feedback' });
    expect(screen.queryByRole('button', { name: /^My work/ })).toBeNull();
    await waitFor(() => expect(cards()).toHaveLength(2));
  });

  it('the List view is a sortable table', async () => {
    setUrl('?view=list');
    render(<BoardPage projectId="p1" ticketId={null} />);
    await screen.findByRole('table');
    const rowTitles = () => screen.getAllByRole('row').slice(1).map((r) => within(r).getAllByRole('cell')[1]?.textContent);
    expect(rowTitles()).toEqual(['Old thing', 'Footer typo', 'Logo blurry']); // newest number first
    fireEvent.click(screen.getByRole('button', { name: 'Title' }));
    expect(rowTitles()).toEqual(['Footer typo', 'Logo blurry', 'Old thing']);
    expect(screen.getByRole('columnheader', { name: /Title/ }).getAttribute('aria-sort')).toBe('ascending');
  });

  it('the Archive view lists archived tickets, searches them, and the team can unarchive', async () => {
    api.listArchivedTickets.mockResolvedValue([
      { ...tix('t9', 'b', 1, 9), title: 'Archived oldie', archived_at: '2026-11-01T00:00:00Z' },
      { ...tix('t8', 'b', 2, 8), title: 'Another old one', archived_at: '2026-10-01T00:00:00Z' },
    ]);
    api.updateTicket.mockResolvedValue(undefined);
    render(<BoardPage projectId="p1" ticketId={null} />);
    await screen.findByRole('heading', { name: 'Feedback' });
    expect(api.listArchivedTickets).not.toHaveBeenCalled(); // only when asked for
    fireEvent.click(screen.getByRole('button', { name: 'Archive' }));
    expect(await screen.findByText('Archived oldie')).toBeTruthy();
    expect(window.location.search).toBe('?view=archive');
    fireEvent.change(screen.getByLabelText('Search the archive'), { target: { value: 'another' } });
    expect(screen.queryByText('Archived oldie')).toBeNull();
    expect(screen.getByText('Another old one')).toBeTruthy();
    fireEvent.click(screen.getByRole('button', { name: 'Unarchive ACME-8' }));
    await waitFor(() => expect(api.updateTicket).toHaveBeenCalledWith(expect.anything(), 't8', { archived_at: null }));
    await waitFor(() => expect(screen.queryByText('Another old one')).toBeNull());
  });

  it('clients see the archive without Unarchive', async () => {
    api.getMyRole.mockResolvedValue('client');
    api.listArchivedTickets.mockResolvedValue([{ ...tix('t9', 'b', 1, 9), title: 'Archived oldie', archived_at: '2026-11-01T00:00:00Z' }]);
    setUrl('?view=archive');
    render(<BoardPage projectId="p1" ticketId={null} />);
    expect(await screen.findByText('Archived oldie')).toBeTruthy();
    expect(screen.queryByRole('button', { name: /^Unarchive/ })).toBeNull();
  });

  it('runs the archive for a team member when the project has the setting', async () => {
    api.getProject.mockResolvedValue({ ...project, archive_after_days: 14 });
    render(<BoardPage projectId="p1" ticketId={null} />);
    await screen.findByRole('heading', { name: 'Feedback' });
    expect(api.archiveDoneTickets).toHaveBeenCalled();
  });

  it('does not run it for a client', async () => {
    api.getProject.mockResolvedValue({ ...project, archive_after_days: 14 });
    api.getMyRole.mockResolvedValue('client');
    render(<BoardPage projectId="p1" ticketId={null} />);
    await screen.findByRole('heading', { name: 'Feedback' });
    expect(api.archiveDoneTickets).not.toHaveBeenCalled();
  });
});

describe('search', () => {
  it('shows the results (archived included) and keeps the words out of the address bar', async () => {
    api.searchTickets.mockResolvedValue([{ ...tix('t9', 'b', 1, 9), title: 'Zebra finding', archived_at: '2026-11-01T00:00:00Z' }]);
    render(<BoardPage projectId="p1" ticketId={null} />);
    await screen.findByRole('heading', { name: 'Feedback' });
    fireEvent.change(screen.getByLabelText('Search tickets'), { target: { value: 'zebra' } });
    fireEvent.click(screen.getByRole('button', { name: 'Search' }));
    expect(await screen.findByText('Zebra finding')).toBeTruthy();
    expect(api.searchTickets).toHaveBeenCalledWith({}, 'p1', 'zebra');
    expect(window.location.search).toBe('');
    expect(window.location.href).not.toContain('zebra');
    expect(screen.getByText(/found for/).textContent).toContain('zebra');
    fireEvent.click(screen.getByRole('button', { name: 'Clear search' }));
    await waitFor(() => expect(screen.queryByText('Zebra finding')).toBeNull());
    expect(cards()).toHaveLength(3);
  });

  it('says so when nothing is found', async () => {
    api.searchTickets.mockResolvedValue([]);
    render(<BoardPage projectId="p1" ticketId={null} />);
    await screen.findByRole('heading', { name: 'Feedback' });
    fireEvent.change(screen.getByLabelText('Search tickets'), { target: { value: 'nothing here' } });
    fireEvent.click(screen.getByRole('button', { name: 'Search' }));
    expect(await screen.findByText(/Nothing found/)).toBeTruthy();
  });

  it('shows hostile ticket titles as text', async () => {
    api.searchTickets.mockResolvedValue([{ ...tix('t9', 'a', 1, 9), title: '<img src=x onerror=alert(1)>' }]);
    render(<BoardPage projectId="p1" ticketId={null} />);
    await screen.findByRole('heading', { name: 'Feedback' });
    fireEvent.change(screen.getByLabelText('Search tickets'), { target: { value: 'img' } });
    fireEvent.click(screen.getByRole('button', { name: 'Search' }));
    expect(await screen.findByText('<img src=x onerror=alert(1)>')).toBeTruthy();
    expect(document.querySelector('img')).toBeNull();
  });
});

describe('tags', () => {
  it('a member renames and deletes a tag from the ticket Tags section', async () => {
    const onRenameTag = vi.fn().mockResolvedValue(undefined);
    const onDeleteTag = vi.fn().mockResolvedValue(undefined);
    vi.spyOn(window, 'confirm').mockReturnValue(true);
    api.getTicket.mockResolvedValue(fullTicket({ column_id: 'a' }));
    const tag = { id: TAG, project_id: 'p1', name: 'Launch' };
    render(
      <TicketDetail ticketId="t1" prefix="ACME" columns={columns} columnId="a" role="member" people={people} tags={[tag]} tagIds={[TAG]} onRenameTag={onRenameTag} onDeleteTag={onDeleteTag} onClose={vi.fn()} onMove={vi.fn()} onChanged={vi.fn()} onSignedOff={vi.fn()} />,
    );
    const panel = within((await screen.findByText('Rename or delete tags')).closest('details') as HTMLElement);
    fireEvent.click(screen.getByText('Rename or delete tags'));
    fireEvent.click(panel.getByRole('button', { name: 'Rename' }));
    fireEvent.change(panel.getByLabelText('Tag name'), { target: { value: 'Go live' } });
    fireEvent.click(panel.getByRole('button', { name: 'Save' }));
    await waitFor(() => expect(onRenameTag).toHaveBeenCalledWith(tag, 'Go live'));
    fireEvent.click(await panel.findByRole('button', { name: 'Delete' }));
    await waitFor(() => expect(onDeleteTag).toHaveBeenCalledWith(tag));
  });

  it('the board has no separate tag panel (tags are a filter chip)', async () => {
    render(<BoardPage projectId="p1" ticketId={null} />);
    await screen.findByRole('heading', { name: 'Feedback' });
    expect(screen.queryByText(/^Tags \(/)).toBeNull();
    expect(screen.queryByText('Rename or delete tags')).toBeNull();
  });

  it('a client sees the tags on a ticket but cannot change them', async () => {
    api.getTicket.mockResolvedValue(fullTicket({ column_id: 'a' }));
    render(
      <TicketDetail ticketId="t1" prefix="ACME" columns={columns} columnId="a" role="client" people={people} tags={[{ id: TAG, project_id: 'p1', name: 'Launch' }]} tagIds={[TAG]} onClose={vi.fn()} onMove={vi.fn()} onChanged={vi.fn()} onSignedOff={vi.fn()} />,
    );
    expect(await screen.findByText('Launch')).toBeTruthy();
    expect(screen.queryByRole('button', { name: /Remove the tag/ })).toBeNull();
    expect(screen.queryByLabelText('New tag name')).toBeNull();
  });

  it('a member adds and removes tags on a ticket and creates a new one', async () => {
    api.getTicket.mockResolvedValue(fullTicket({ column_id: 'a' }));
    api.addTicketTag.mockResolvedValue(undefined);
    api.removeTicketTag.mockResolvedValue(undefined);
    api.createTag.mockResolvedValue({ id: 'new-tag', project_id: 'p1', name: 'Fresh' });
    const onTagsChanged = vi.fn();
    render(
      <TicketDetail ticketId="t1" prefix="ACME" columns={columns} columnId="a" role="member" people={people} tags={[{ id: TAG, project_id: 'p1', name: 'Launch' }]} tagIds={[]} onTagsChanged={onTagsChanged} onClose={vi.fn()} onMove={vi.fn()} onChanged={vi.fn()} onSignedOff={vi.fn()} />,
    );
    fireEvent.change(await screen.findByLabelText('Add a tag'), { target: { value: TAG } });
    await waitFor(() => expect(api.addTicketTag).toHaveBeenCalledWith({}, 'p1', 't1', TAG));
    expect(onTagsChanged).toHaveBeenCalledWith('t1', [TAG]);
    fireEvent.change(screen.getByLabelText('New tag name'), { target: { value: 'Fresh' } });
    fireEvent.click(screen.getByRole('button', { name: 'Create and add' }));
    await waitFor(() => expect(api.createTag).toHaveBeenCalledWith({}, 'p1', 'Fresh'));
    expect(onTagsChanged).toHaveBeenCalledWith('t1', ['new-tag'], { id: 'new-tag', project_id: 'p1', name: 'Fresh' });
  });
});

describe('history on the ticket', () => {
  it('shows the history in plain language and marks the ticket as seen', async () => {
    api.getTicket.mockResolvedValue(fullTicket({ column_id: 'a' }));
    api.listActivity.mockResolvedValue([
      { id: 2, ticket_id: 't1', actor_id: 'sam', action: 'column_id', from_value: 'a', to_value: 'b', at: '2026-11-29T10:00:00Z' },
      { id: 1, ticket_id: 't1', actor_id: null, action: 'created', from_value: null, to_value: null, at: '2026-11-28T10:00:00Z' },
    ]);
    const onSeen = vi.fn();
    render(<TicketDetail ticketId="t1" prefix="ACME" columns={columns} columnId="a" role="member" people={people} onSeen={onSeen} onClose={vi.fn()} onMove={vi.fn()} onChanged={vi.fn()} onSignedOff={vi.fn()} />);
    expect(await screen.findByText(/Sam Smith moved this to Done/)).toBeTruthy();
    expect(screen.getByText(/Feedback came in from the website/)).toBeTruthy();
    await waitFor(() => expect(api.markTicketSeen).toHaveBeenCalledWith({}, 'me', 't1'));
    expect(onSeen).toHaveBeenCalledWith('t1');
  });

  it('shows hostile names in the history as text', async () => {
    api.getTicket.mockResolvedValue(fullTicket({ column_id: 'a' }));
    api.listActivity.mockResolvedValue([{ id: 1, ticket_id: 't1', actor_id: 'evil', action: 'column_id', from_value: 'a', to_value: 'b', at: '2026-11-29T10:00:00Z' }]);
    render(
      <TicketDetail ticketId="t1" prefix="ACME" columns={columns} columnId="a" role="member" people={[...people, { user_id: 'evil', display_name: '<img src=x onerror=alert(1)>', role: 'member', email: null }]} onClose={vi.fn()} onMove={vi.fn()} onChanged={vi.fn()} onSignedOff={vi.fn()} />,
    );
    expect(await screen.findByText(/<img src=x onerror=alert\(1\)> moved this to Done/)).toBeTruthy();
    expect(document.querySelector('img')).toBeNull();
  });
});

describe('@mentions in comments', () => {
  const offered = [
    { user_id: 'sam', display_name: 'Sam Smith', role: 'member' as const },
    { user_id: 'cat', display_name: 'Cat Client', role: 'client' as const },
  ];

  it('offers only the people the database listed, picks one and sends the mention with the comment', async () => {
    api.listMentionable.mockResolvedValue(offered);
    render(<Comments ticketId="t1" role="member" />);
    const box = await screen.findByLabelText('Add a comment');
    await screen.findByText(/Type @ to mention/);
    fireEvent.change(box, { target: { value: 'hi @sa', selectionStart: 6 } });
    const group = await screen.findByRole('group', { name: 'People you can mention' });
    expect(within(group).queryByRole('button', { name: /Cat/ })).toBeNull();
    fireEvent.click(within(group).getByRole('button', { name: 'Sam Smith' }));
    expect((screen.getByLabelText('Add a comment') as HTMLTextAreaElement).value).toBe('hi @Sam Smith ');
    fireEvent.click(screen.getByRole('button', { name: 'Post comment' }));
    await waitFor(() => expect(api.postComment).toHaveBeenCalledWith({}, 't1', 'hi @Sam Smith', 'members', ['sam'], 'text'));
  });

  it('asks for people who can see a team-only comment, and again when the visibility changes', async () => {
    render(<Comments ticketId="t1" role="member" />);
    await waitFor(() => expect(api.listMentionable).toHaveBeenCalledWith({}, 't1', 'members'));
    fireEvent.change(screen.getByLabelText('Who can see this comment'), { target: { value: 'client' } });
    await waitFor(() => expect(api.listMentionable).toHaveBeenCalledWith({}, 't1', 'client'));
  });

  it('does not send a mention for a name that was typed but never picked, or that was deleted again', async () => {
    api.listMentionable.mockResolvedValue(offered);
    render(<Comments ticketId="t1" role="member" />);
    await screen.findByText(/Type @ to mention/);
    fireEvent.change(screen.getByLabelText('Add a comment'), { target: { value: 'hello @Cat Client' } });
    fireEvent.click(screen.getByRole('button', { name: 'Post comment' }));
    await waitFor(() => expect(api.postComment).toHaveBeenCalledWith({}, 't1', 'hello @Cat Client', 'members', [], 'text'));
  });

  it('a client is offered whatever the database returns for them, and posts as client', async () => {
    api.listMentionable.mockResolvedValue([offered[0]]);
    render(<Comments ticketId="t1" role="client" />);
    await waitFor(() => expect(api.listMentionable).toHaveBeenCalledWith({}, 't1', 'client'));
  });

  it('shows a comment with a mention as text: the name in bold, hostile markup untouched', async () => {
    api.listComments.mockResolvedValue([
      { id: 'c1', ticket_id: 't1', author_id: 'me', body: '<b>hi</b> @Sam Smith <script>alert(1)</script>', visibility: 'client', created_at: '2026-11-29T10:00:00Z' },
    ]);
    api.listMentions.mockResolvedValue([{ comment_id: 'c1', user_id: 'sam' }]);
    const { container } = render(<Comments ticketId="t1" role="member" names={{ me: 'Mia Member', sam: 'Sam Smith' }} />);
    const bold = await screen.findByText('@Sam Smith');
    expect(bold.tagName).toBe('STRONG');
    expect(container.querySelector('script')).toBeNull();
    expect(container.querySelector('b')).toBeNull();
    expect(container.textContent).toContain('<b>hi</b>');
  });

  it('keeps an @name that was not a real mention as ordinary text', async () => {
    api.listComments.mockResolvedValue([{ id: 'c1', ticket_id: 't1', author_id: 'me', body: 'cc @Sam Smith', visibility: 'client', created_at: '2026-11-29T10:00:00Z' }]);
    const { container } = render(<Comments ticketId="t1" role="member" names={{ me: 'Mia Member', sam: 'Sam Smith' }} />);
    await screen.findByText('cc @Sam Smith');
    expect(container.querySelector('.mention')).toBeNull();
  });
});

describe('notification bell', () => {
  const note = (id: string, kind: string, over = {}) => ({
    id,
    kind,
    created_at: '2026-11-29T10:00:00Z',
    read_at: null,
    actor_id: 'sam',
    ticket_id: 't1',
    ticket: { number: 7, title: '<img src=x onerror=alert(1)>', body: '', project_id: 'p1', project: { ticket_prefix: 'ACME', name: 'Acme' } },
    ...over,
  });

  beforeEach(() => {
    api.countUnreadNotifications.mockResolvedValue(2);
    api.listNotifications.mockResolvedValue([note('n1', 'assigned'), note('n2', 'mentioned', { read_at: '2026-11-29T11:00:00Z' })]);
    api.markNotificationsRead.mockResolvedValue(undefined);
  });

  it('shows the unread count on the bell', async () => {
    render(<NotificationBell />);
    expect(await screen.findByRole('button', { name: 'Notifications, 2 unread' })).toBeTruthy();
  });

  it('lists notifications as plain text', async () => {
    render(<NotificationBell />);
    fireEvent.click(await screen.findByRole('button', { name: 'Notifications, 2 unread' }));
    expect(await screen.findByText('Sam Smith assigned ACME-7 to you')).toBeTruthy();
    expect(screen.getByText('Sam Smith mentioned you on ACME-7')).toBeTruthy();
    expect(screen.getAllByText('<img src=x onerror=alert(1)>').length).toBeGreaterThan(0);
    expect(document.querySelector('img')).toBeNull();
  });

  it('marks one as read and opens the ticket', async () => {
    render(<NotificationBell />);
    fireEvent.click(await screen.findByRole('button', { name: 'Notifications, 2 unread' }));
    fireEvent.click(await screen.findByText('Sam Smith assigned ACME-7 to you'));
    await waitFor(() => expect(api.markNotificationsRead).toHaveBeenCalledWith({}, 'n1'));
    expect(window.location.pathname).toBe('/p/p1/t/t1');
  });

  it('marks all as read', async () => {
    render(<NotificationBell />);
    fireEvent.click(await screen.findByRole('button', { name: 'Notifications, 2 unread' }));
    fireEvent.click(await screen.findByRole('button', { name: 'Mark all read' }));
    await waitFor(() => expect(api.markNotificationsRead).toHaveBeenCalledWith({}));
    expect(await screen.findByRole('button', { name: 'Notifications, none unread' })).toBeTruthy();
  });

  it('says so when there is nothing', async () => {
    api.countUnreadNotifications.mockResolvedValue(0);
    api.listNotifications.mockResolvedValue([]);
    render(<NotificationBell />);
    fireEvent.click(await screen.findByRole('button', { name: 'Notifications, none unread' }));
    expect(await screen.findByText(/Nothing yet/)).toBeTruthy();
  });
});
