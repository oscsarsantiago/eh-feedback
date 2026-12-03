import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import type { Project, TicketType } from '../src/types';
import { col, fullTicket, tix } from './fixtures';

// Same approach as board-page.test.tsx: the network layer is replaced, the screens are real.
const api = vi.hoisted(() => ({
  ApiError: class ApiError extends Error {},
  getProject: vi.fn(),
  loadBoard: vi.fn(),
  saveTicketMoves: vi.fn(),
  saveColumnMoves: vi.fn(),
  createColumn: vi.fn(),
  renameColumn: vi.fn(),
  deleteColumn: vi.fn(),
  setColumnDone: vi.fn(),
  createGroup: vi.fn(),
  renameGroup: vi.fn(),
  deleteGroup: vi.fn(),
  saveGroupMoves: vi.fn(),
  saveGroupPref: vi.fn(),
  setColumnGroup: vi.fn(),
  getMyRole: vi.fn(),
  listPeople: vi.fn(),
  listInvites: vi.fn(),
  createInvite: vi.fn(),
  removeClient: vi.fn(),
  revokeInvite: vi.fn(),
  updateProjectSettings: vi.fn(),
  archiveDoneTickets: vi.fn(),
  searchTickets: vi.fn(),
  listArchivedTickets: vi.fn(),
  renameTag: vi.fn(),
  deleteTag: vi.fn(),
}));
vi.mock('../src/api', () => api);
vi.mock('../src/supabase', () => ({ supabase: {} }));
vi.mock('../src/components/TicketDetail', () => ({ TicketDetail: () => null }));
// A signed-in person, so folded/unfolded choices are saved.
vi.mock('../src/auth', () => ({ useAuth: () => ({ session: { user: { id: 'me' } }, loading: false }) }));

import { BoardPage } from '../src/components/BoardPage';
import { TicketCard } from '../src/components/TicketCard';
import { TicketContent } from '../src/components/TicketContent';

const project: Project = { id: 'p1', workspace_id: 'w1', name: 'Acme', public_key: 'pk_1', ticket_prefix: 'ACME', allowed_domains: [], client_visibility: 'own', archive_after_days: null };
const groupRow = { id: 'g1', project_id: 'p1', name: 'Review stage', position: 0, collapsed_default: false };

function board(over: Record<string, unknown> = {}) {
  api.loadBoard.mockResolvedValue({
    columns: [col('a', 0, 'New'), { ...col('b', 1, 'Checking'), group_id: 'g1' }, { ...col('c', 2, 'Done'), group_id: 'g1', is_done: true }],
    groups: [groupRow],
    prefs: [],
    tags: [],
    ticketTags: [],
    unread: [],
    tickets: [
      tix('t1', 'a', 1000, 1),
      { ...tix('t2', 'b', 1000, 2), due_date: '2020-01-01', created_at: '2020-01-01T00:00:00Z' }, // overdue and unassigned
    ],
    types: [],
    ...over,
  });
}

beforeEach(() => {
  vi.clearAllMocks();
  api.getProject.mockResolvedValue(project);
  api.getMyRole.mockResolvedValue('member');
  api.listPeople.mockResolvedValue([]);
  api.listInvites.mockResolvedValue([]);
  api.saveGroupPref.mockResolvedValue(undefined);
  api.saveGroupMoves.mockResolvedValue(undefined);
  api.saveColumnMoves.mockResolvedValue(undefined);
  api.setColumnGroup.mockResolvedValue(undefined);
  board();
});

const columnOf = (name: string) => screen.getByRole('region', { name: new RegExp(`^${name},`) });
const groupOf = (name: string) => screen.getByRole('region', { name: new RegExp(`^Group ${name},`) });
const open = async () => {
  render(<BoardPage projectId="p1" ticketId={null} />);
  await screen.findByRole('heading', { name: 'Feedback' });
};

describe('column groups on the board', () => {
  it('shows the group with its columns inside, and loose columns outside', async () => {
    await open();
    const group = groupOf('Review stage');
    expect(within(group).getByRole('region', { name: /^Checking,/ })).toBeTruthy();
    expect(within(group).queryByRole('region', { name: /^New,/ })).toBeNull();
    expect(columnOf('New')).toBeTruthy();
  });

  it('a folded group still shows its ticket count and the overdue and unassigned badges', async () => {
    board({ groups: [{ ...groupRow, collapsed_default: true }] });
    await open();
    const group = groupOf('Review stage');
    expect(group.getAttribute('aria-label')).toContain('1 tickets');
    expect(within(group).queryByRole('region', { name: /^Checking,/ })).toBeNull();
    expect(within(group).getByText(/1 overdue/)).toBeTruthy();
    expect(within(group).getByText(/1 unassigned/)).toBeTruthy();
    expect(within(group).queryByText(/new/)).toBeNull(); // made in 2020, long before this person looked
  });

  it('shows the blue "new" badge for tickets made since the person last looked', async () => {
    board({
      groups: [{ ...groupRow, collapsed_default: true }],
      prefs: [{ group_id: 'g1', collapsed: true, seen_at: '2019-01-01T00:00:00Z' }],
    });
    await open();
    expect(within(groupOf('Review stage')).getByText(/1 new/)).toBeTruthy();
  });

  it('unfolding is remembered for this person and counts as having looked', async () => {
    board({ groups: [{ ...groupRow, collapsed_default: true }] });
    await open();
    fireEvent.click(within(groupOf('Review stage')).getByRole('button', { name: /Review stage/ }));
    await screen.findByRole('region', { name: /^Checking,/ });
    expect(api.saveGroupPref).toHaveBeenCalledTimes(1);
    const [, userId, group, pref] = api.saveGroupPref.mock.calls[0]!;
    expect(userId).toBe('me');
    expect(group.id).toBe('g1');
    expect(pref).toMatchObject({ group_id: 'g1', collapsed: false });
  });

  it('a saved choice beats the group default', async () => {
    board({ groups: [{ ...groupRow, collapsed_default: true }], prefs: [{ group_id: 'g1', collapsed: false, seen_at: '2026-01-01T00:00:00Z' }] });
    await open();
    expect(screen.getByRole('region', { name: /^Checking,/ })).toBeTruthy();
  });

  it('puts the fold back and says so when the choice cannot be saved', async () => {
    api.saveGroupPref.mockRejectedValue(new api.ApiError('Could not remember that.'));
    await open();
    fireEvent.click(within(groupOf('Review stage')).getByRole('button', { name: /Review stage/ }));
    await screen.findByText('Could not remember that.');
    await waitFor(() => expect(screen.getByRole('button', { name: /Review stage/ }).getAttribute('aria-expanded')).toBe('true'));
  });

  it('members can add a group, nest a column, rename and delete the group (columns stay)', async () => {
    api.createGroup.mockResolvedValue({ ...groupRow, id: 'g2', name: 'Launch', position: 1 });
    api.renameGroup.mockResolvedValue(undefined);
    api.deleteGroup.mockResolvedValue(undefined);
    vi.spyOn(window, 'confirm').mockReturnValue(true);
    await open();

    fireEvent.click(screen.getByRole('button', { name: '+ Add column or group' }));
    fireEvent.change(screen.getByLabelText('Name'), { target: { value: 'Launch' } });
    fireEvent.click(screen.getByRole('button', { name: 'Add group' }));
    await waitFor(() => expect(api.createGroup).toHaveBeenCalledWith({}, 'p1', 'Launch', 1));
    await screen.findByRole('region', { name: /^Group Launch/ });

    fireEvent.change(within(columnOf('New')).getByLabelText('Group'), { target: { value: 'g1' } });
    await waitFor(() => expect(api.setColumnGroup).toHaveBeenCalledWith({}, 'a', 'g1'));
    expect(within(groupOf('Review stage')).getByRole('region', { name: /^New,/ })).toBeTruthy();

    const menu = screen.getByLabelText('Group options for Review stage').closest('details')!;
    fireEvent.click(within(menu).getByRole('button', { name: 'Rename' }));
    fireEvent.change(screen.getByLabelText('Group name'), { target: { value: 'QA' } });
    fireEvent.click(screen.getByRole('button', { name: 'Save' }));
    await waitFor(() => expect(api.renameGroup).toHaveBeenCalledWith({}, 'g1', 'QA'));

    const qaMenu = screen.getByLabelText('Group options for QA').closest('details')!;
    fireEvent.click(within(qaMenu).getByRole('button', { name: /Delete group/ }));
    await waitFor(() => expect(api.deleteGroup).toHaveBeenCalledWith({}, 'g1'));
    expect(screen.queryByRole('region', { name: /^Group QA/ })).toBeNull();
    expect(screen.getByRole('region', { name: /^Checking,/ })).toBeTruthy(); // the columns stay on the board
  });

  it('reorders a group and saves the new order of columns and groups', async () => {
    board({ groups: [groupRow, { ...groupRow, id: 'g2', name: 'Empty one', position: 1 }] });
    await open();
    // "Review stage" sits after the loose New column: move it left, past New.
    const menu = screen.getByLabelText('Group options for Review stage').closest('details')!;
    fireEvent.click(within(menu).getByRole('button', { name: 'Move left' }));
    await waitFor(() => expect(api.saveColumnMoves).toHaveBeenCalled());
    expect(api.saveColumnMoves.mock.calls[0]![1]).toEqual([
      { id: 'b', position: 0 },
      { id: 'c', position: 1 },
      { id: 'a', position: 2 },
    ]);
  });

  it('puts things back and says so when a group change cannot be saved', async () => {
    api.setColumnGroup.mockRejectedValue(new api.ApiError('Could not move the column.'));
    await open();
    fireEvent.change(within(columnOf('New')).getByLabelText('Group'), { target: { value: 'g1' } });
    await screen.findByText('Could not move the column.');
    await waitFor(() => expect(within(groupOf('Review stage')).queryByRole('region', { name: /^New,/ })).toBeNull());
  });

  it('clients see groups read-only: no menus, no add-group form, no unassigned badge', async () => {
    board({ groups: [{ ...groupRow, collapsed_default: true }] });
    api.getMyRole.mockResolvedValue('client');
    await open();
    const group = groupOf('Review stage');
    expect(within(group).getByText(/1 overdue/)).toBeTruthy();
    expect(within(group).queryByText(/unassigned/)).toBeNull();
    expect(screen.queryByLabelText(/Group options/)).toBeNull();
    expect(screen.queryByRole('button', { name: '+ Add column or group' })).toBeNull();
    expect(within(group).getByRole('button', { name: /Review stage/ })).toBeTruthy(); // they can still fold it for themselves
  });
});

describe('ticket types on cards and in the ticket', () => {
  const bug: TicketType = { id: 'ty-bug', key: 'bug', name: 'Bug', icon: '🐞', fields: [{ key: 'what_happened', label: 'What happened?' }] };
  const general: TicketType = { id: 'ty-general', key: 'general', name: 'General', icon: '💬', fields: [] };
  const noop = () => undefined;
  const card = (type?: TicketType) =>
    render(
      <ul>
        <TicketCard ticket={tix('t1', 'a', 1)} prefix="ACME" columns={[col('a', 0)]} type={type} onOpen={noop} onKeyMove={noop} onDragStart={noop} onDragEnd={noop} />
      </ul>,
    );

  it('shows the type on the card, except plain General', () => {
    card(bug);
    expect(screen.getByText(/Bug/)).toBeTruthy();
    card(general);
    expect(screen.queryByText(/General/)).toBeNull();
  });

  it('shows the type and the answers in the questions own words', () => {
    render(<TicketContent ticket={fullTicket({ type_id: 'ty-bug', custom_fields: { what_happened: 'The menu is stuck' } })} prefix="ACME" type={bug} />);
    expect(screen.getByText('Type').nextSibling?.textContent).toContain('Bug');
    expect(screen.getByText('What happened?')).toBeTruthy();
    expect(screen.getByText('The menu is stuck')).toBeTruthy();
  });

  it('shows a highlighted before and after, as plain text only', () => {
    const evil = '<img src=x onerror=alert(1)>';
    const { container } = render(
      <TicketContent
        ticket={fullTicket({ content_before: 'Welcome to our shop', content_after: `Welcome to my shop ${evil}`, content_dynamic: true })}
        prefix="ACME"
      />,
    );
    expect(container.querySelector('del')?.textContent).toBe('our');
    expect(Array.from(container.querySelectorAll('ins')).map((n) => n.textContent).join('')).toContain('my');
    expect(container.querySelector('img, script')).toBeNull();
    expect(container.textContent).toContain(evil);
    expect(screen.getByText(/changed by itself/)).toBeTruthy();
  });

  it('shows hostile answers as text', () => {
    const evil = '<script>alert(1)</script>';
    const { container } = render(<TicketContent ticket={fullTicket({ custom_fields: { what_happened: evil, '<b>x</b>': evil } })} prefix="ACME" type={bug} />);
    expect(container.querySelector('script, b')).toBeNull();
    expect(container.textContent).toContain(evil);
  });
});
