import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import type { Project } from '../src/types';
import { col, tix } from './fixtures';

// The network layer is replaced; everything else (board logic + screens) is the real code.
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

import { BoardPage } from '../src/components/BoardPage';

const project: Project = { id: 'p1', workspace_id: 'w1', name: 'Acme', public_key: 'pk_1', ticket_prefix: 'ACME', allowed_domains: [], client_visibility: 'own', archive_after_days: null };

beforeEach(() => {
  vi.clearAllMocks();
  api.getProject.mockResolvedValue(project);
  api.loadBoard.mockResolvedValue({
    columns: [col('a', 0, 'New'), col('b', 1, 'Done')],
    groups: [],
    prefs: [],
    tags: [],
    ticketTags: [],
    unread: [],
    tickets: [tix('t1', 'a', 1000, 1), tix('t2', 'a', 2000, 2)],
    types: [],
  });
  api.saveGroupPref.mockResolvedValue(undefined);
  api.saveGroupMoves.mockResolvedValue(undefined);
  api.setColumnGroup.mockResolvedValue(undefined);
  api.saveTicketMoves.mockResolvedValue(undefined);
  api.saveColumnMoves.mockResolvedValue(undefined);
  api.deleteColumn.mockResolvedValue(undefined);
  api.getMyRole.mockResolvedValue('member');
  api.listPeople.mockResolvedValue([]);
  api.listInvites.mockResolvedValue([]);
});

const columnOf = (name: string) => screen.getByRole('region', { name: new RegExp(`^${name},`) });
const cardsIn = (name: string) => within(columnOf(name)).queryAllByRole('button', { name: /^ACME-/ });

describe('board page', () => {
  it('shows tickets in their columns', async () => {
    render(<BoardPage projectId="p1" ticketId={null} />);
    await screen.findByRole('heading', { name: 'Feedback' });
    expect(cardsIn('New')).toHaveLength(2);
    expect(cardsIn('Done')).toHaveLength(0);
  });

  it('cards have no Move list (moving: drag, Alt + arrows, or the Column list in the ticket)', async () => {
    render(<BoardPage projectId="p1" ticketId={null} />);
    await screen.findByRole('heading', { name: 'Feedback' });
    expect(screen.queryByLabelText('Move ACME-1 to another column')).toBeNull();
    expect(columnOf('New').querySelector('.column-list select')).toBeNull();
  });

  it('moves a ticket with Alt + arrow keys', async () => {
    render(<BoardPage projectId="p1" ticketId={null} />);
    await screen.findByRole('heading', { name: 'Feedback' });
    fireEvent.keyDown(cardsIn('New')[0]!, { key: 'ArrowRight', altKey: true });
    await waitFor(() => expect(cardsIn('Done')).toHaveLength(1));
    expect(api.saveTicketMoves).toHaveBeenCalledTimes(1);
  });

  it('puts the ticket back and says so when saving fails', async () => {
    api.saveTicketMoves.mockRejectedValue(new api.ApiError('Could not move the ticket.'));
    render(<BoardPage projectId="p1" ticketId={null} />);
    await screen.findByRole('heading', { name: 'Feedback' });
    fireEvent.keyDown(cardsIn('New')[0]!, { key: 'ArrowRight', altKey: true });
    await screen.findByText('Could not move the ticket.');
    await waitFor(() => expect(cardsIn('New')).toHaveLength(2));
    expect(cardsIn('Done')).toHaveLength(0);
  });

  it('reorders columns and saves the new order', async () => {
    render(<BoardPage projectId="p1" ticketId={null} />);
    await screen.findByRole('heading', { name: 'Feedback' });
    fireEvent.click(within(columnOf('New')).getByRole('button', { name: 'Move right' }));
    await waitFor(() => expect(api.saveColumnMoves).toHaveBeenCalled());
    expect(api.saveColumnMoves.mock.calls[0]![1]).toEqual([
      { id: 'b', position: 0 },
      { id: 'a', position: 1 },
    ]);
  });

  it('deleting a column moves its tickets first, then deletes it', async () => {
    render(<BoardPage projectId="p1" ticketId={null} />);
    await screen.findByRole('heading', { name: 'Feedback' });
    fireEvent.click(within(columnOf('New')).getByRole('button', { name: 'Delete…' }));
    fireEvent.click(screen.getByRole('button', { name: 'Delete column' }));
    await waitFor(() => expect(api.deleteColumn).toHaveBeenCalledWith({}, 'a'));
    expect(api.saveTicketMoves.mock.calls[0]![1]).toEqual([
      { id: 't1', column_id: 'b', position: 1000 },
      { id: 't2', column_id: 'b', position: 2000 },
    ]);
    expect(api.saveTicketMoves.mock.invocationCallOrder[0]!).toBeLessThan(api.deleteColumn.mock.invocationCallOrder[0]!);
    await waitFor(() => expect(cardsIn('Done')).toHaveLength(2));
  });

  it('shows a friendly error with a retry button when loading fails', async () => {
    api.loadBoard.mockRejectedValueOnce(new api.ApiError('Could not load the board.'));
    render(<BoardPage projectId="p1" ticketId={null} />);
    await screen.findByText('Could not load the board.');
    fireEvent.click(screen.getByRole('button', { name: 'Try again' }));
    await screen.findByRole('heading', { name: 'Feedback' });
  });
});

describe('board page as a client', () => {
  beforeEach(() => api.getMyRole.mockResolvedValue('client'));

  it('shows the tickets but no way to move them, edit columns or see the widget code', async () => {
    const { container } = render(<BoardPage projectId="p1" ticketId={null} />);
    await screen.findByRole('heading', { name: 'Feedback' });
    expect(cardsIn('New')).toHaveLength(2);
    expect(screen.queryByLabelText('Move ACME-1 to another column')).toBeNull();
    expect(screen.queryByRole('button', { name: 'Move right' })).toBeNull();
    expect(screen.queryByLabelText(/Column options/)).toBeNull();
    expect(screen.queryByRole('button', { name: '+ Add column or group' })).toBeNull();
    expect(screen.queryByText('Add the feedback button to a website')).toBeNull();
    expect(screen.queryByText('Clients and settings')).toBeNull();
    expect(container.querySelector('[draggable="true"]')).toBeNull();
  });

  it('Alt + arrow keys do nothing for a client', async () => {
    render(<BoardPage projectId="p1" ticketId={null} />);
    await screen.findByRole('heading', { name: 'Feedback' });
    fireEvent.keyDown(cardsIn('New')[0]!, { key: 'ArrowRight', altKey: true });
    expect(api.saveTicketMoves).not.toHaveBeenCalled();
    expect(cardsIn('Done')).toHaveLength(0);
  });

  it('members get the clients and settings panel and can mark a Done column', async () => {
    api.getMyRole.mockResolvedValue('member');
    api.setColumnDone.mockResolvedValue(undefined);
    render(<BoardPage projectId="p1" ticketId={null} />);
    await screen.findByRole('heading', { name: 'Feedback' });
    expect(screen.getByText('Clients and settings')).toBeTruthy();
    fireEvent.click(within(columnOf('Done')).getByRole('button', { name: /Mark as Done column/ }));
    await waitFor(() => expect(api.setColumnDone).toHaveBeenCalledWith({}, 'b', true));
  });
});
