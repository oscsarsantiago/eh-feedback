// "+ New ticket" on the board (team only, WordPress edition): only a title is needed; team only by default.
import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { NewTicketDialog } from '../src/components/NewTicketDialog';
import type { Column, Person, TicketType } from '../src/types';
import { fullTicket } from './fixtures';

const api = vi.hoisted(() => ({ ApiError: class ApiError extends Error {}, createTicket: vi.fn() }));
vi.mock('../src/api', () => api);
vi.mock('../src/supabase', () => ({ supabase: {} }));

const col = (id: string, name: string, is_done = false) => ({ id, project_id: 'p1', name, position: 0, is_done, group_id: null }) as unknown as Column;
const columns = [col('c1', 'New'), col('c2', 'In progress'), col('c9', 'Done', true)];
const people = [
  { user_id: 'u1', display_name: 'Me Myself', role: 'member' },
  { user_id: 'u2', display_name: 'Mia Member', role: 'member' },
  { user_id: 'u3', display_name: 'Cleo Client', role: 'client' },
] as Person[];
const types = [
  { id: 'ty1', key: 'general', name: 'General', icon: null, fields: [] },
  { id: 'ty2', key: 'bug', name: 'Bug', icon: null, fields: [] },
] as TicketType[];

beforeEach(() => {
  api.createTicket.mockReset();
  api.createTicket.mockResolvedValue(fullTicket({ id: 't9' }));
});

describe('new ticket from the board', () => {
  it('needs a title, then sends only what was chosen (team only by default)', async () => {
    const onCreated = vi.fn();
    render(<NewTicketDialog columns={columns} types={types} onCancel={() => undefined} onCreated={onCreated} />);
    fireEvent.click(screen.getByRole('button', { name: 'Make ticket' }));
    expect(screen.getByRole('alert').textContent).toBe('Give the ticket a short title.');
    expect(api.createTicket).not.toHaveBeenCalled();

    fireEvent.change(screen.getByLabelText('Title'), { target: { value: '  Update the footer year ' } });
    fireEvent.click(screen.getByRole('button', { name: 'Make ticket' }));
    await waitFor(() => expect(api.createTicket).toHaveBeenCalledWith(expect.anything(), { title: 'Update the footer year', priority: 'normal', visibility: 'members' }));
    expect(onCreated).toHaveBeenCalled();
  });

  it('offers kind, priority, open columns only, and who can see it', async () => {
    render(<NewTicketDialog columns={columns} types={types} onCancel={() => undefined} onCreated={() => undefined} />);
    const column = screen.getByLabelText('Column') as HTMLSelectElement;
    expect(Array.from(column.options).map((o) => o.text)).toEqual(['New', 'In progress']);
    fireEvent.change(screen.getByLabelText('Title'), { target: { value: 'Logo' } });
    fireEvent.change(screen.getByLabelText('Kind'), { target: { value: 'bug' } });
    fireEvent.change(screen.getByLabelText('Priority'), { target: { value: 'high' } });
    fireEvent.change(column, { target: { value: 'c2' } });
    fireEvent.change(screen.getByLabelText('Who can see it'), { target: { value: 'client' } });
    fireEvent.click(screen.getByRole('button', { name: 'Make ticket' }));
    await waitFor(() =>
      expect(api.createTicket).toHaveBeenCalledWith(expect.anything(), { title: 'Logo', type: 'bug', priority: 'high', visibility: 'client', column_id: 'c2' }),
    );
  });

  it('can hand it to someone on the team: "To do" shows once someone is picked', async () => {
    render(<NewTicketDialog columns={columns} types={types} people={people} myId="u1" onCancel={() => undefined} onCreated={() => undefined} />);
    const who = screen.getByLabelText('Assign to') as HTMLSelectElement;
    expect(Array.from(who.options).map((o) => o.text)).toEqual(['Nobody yet', 'Me Myself (you)', 'Mia Member']); // the team only
    expect(screen.queryByLabelText('To do')).toBeNull();
    fireEvent.change(screen.getByLabelText('Title'), { target: { value: 'Footer' } });
    fireEvent.change(who, { target: { value: 'u2' } });
    fireEvent.change(screen.getByLabelText('To do'), { target: { value: 'reply' } });
    fireEvent.click(screen.getByRole('button', { name: 'Make ticket' }));
    await waitFor(() =>
      expect(api.createTicket).toHaveBeenCalledWith(expect.anything(), { title: 'Footer', priority: 'normal', visibility: 'members', assignee_id: 'u2', next_action: 'reply' }),
    );
  });
});
