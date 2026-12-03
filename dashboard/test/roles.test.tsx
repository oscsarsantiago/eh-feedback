// Role-based screens (step 7). The UI only hides what the database already refuses
// (supabase/tests/roles.test.sql); these tests make sure clients are not offered member controls
// and that share links and invites behave.
import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import type { Column, Person } from '../src/types';
import { fullTicket } from './fixtures';

const api = vi.hoisted(() => ({
  ApiError: class ApiError extends Error {},
  getTicket: vi.fn(),
  listActivity: vi.fn(),
  updateTicket: vi.fn(),
  signOff: vi.fn(),
  listComments: vi.fn(),
  postComment: vi.fn(),
  listMentionable: vi.fn(),
  listMentions: vi.fn(),
  markTicketSeen: vi.fn(),
  addTicketTag: vi.fn(),
  removeTicketTag: vi.fn(),
  createTag: vi.fn(),
  findTicketsByCode: vi.fn(),
  startInvite: vi.fn(),
  acceptInvite: vi.fn(),
}));
vi.mock('../src/api', () => api);
vi.mock('../src/supabase', () => ({ supabase: { auth: { signInWithOtp: vi.fn().mockResolvedValue({ error: null }) } } }));
vi.mock('../src/components/Screenshot', () => ({ Screenshot: () => null }));
const session = vi.hoisted(() => ({ current: { user: { id: 'me' }, access_token: 'jwt' } as unknown }));
vi.mock('../src/auth', () => ({ useAuth: () => ({ session: session.current, loading: false }) }));

import { Comments } from '../src/components/Comments';
import { InvitePage } from '../src/components/InvitePage';
import { SharePage } from '../src/components/SharePage';
import { TicketDetail } from '../src/components/TicketDetail';
import { parseRoute } from '../src/router';

const columns: Column[] = [
  { id: 'c1', project_id: 'p1', group_id: null, name: 'New', position: 0, is_done: false },
  { id: 'c9', project_id: 'p1', group_id: null, name: 'Done', position: 1, is_done: true },
];
const people: Person[] = [
  { user_id: 'm1', display_name: 'Mia Member', role: 'member', email: 'mia@agency.test' },
  { user_id: 'me', display_name: 'Casey Client', role: 'client', email: null },
];

function detail(role: 'member' | 'client', columnId: string) {
  const h = { onClose: vi.fn(), onMove: vi.fn(), onChanged: vi.fn(), onSignedOff: vi.fn() };
  render(<TicketDetail ticketId="t1" prefix="ACME" columns={columns} columnId={columnId} role={role} people={people} {...h} />);
  return h;
}

beforeEach(() => {
  vi.clearAllMocks();
  session.current = { user: { id: 'me' }, access_token: 'jwt' };
  api.listActivity.mockResolvedValue([]);
  api.listComments.mockResolvedValue([]);
  api.listMentionable.mockResolvedValue([]);
  api.listMentions.mockResolvedValue([]);
  api.postComment.mockResolvedValue(undefined);
  api.markTicketSeen.mockResolvedValue(undefined);
  api.updateTicket.mockResolvedValue(undefined);
  api.signOff.mockResolvedValue(undefined);
  window.localStorage.clear();
});

describe('ticket detail by role', () => {
  it('a client sees assignee and deadline as text, with no controls to change them', async () => {
    api.getTicket.mockResolvedValue(fullTicket({ column_id: 'c1', assignee_id: 'm1', due_date: '2030-01-31' }));
    detail('client', 'c1');
    await screen.findByText('Mia Member');
    expect(screen.getByText('Jan 31, 2030')).toBeTruthy(); // a friendly date, not 2030-01-31
    for (const label of ['Column', 'Who does it', 'Who checks it', 'Deadline', 'Who can see it', 'Priority']) {
      expect(screen.queryByLabelText(label)).toBeNull();
    }
    expect(screen.queryByRole('button', { name: 'Approve' })).toBeNull(); // not in a Done column
  });

  it('a click next to the panel closes it; a click inside does not (0.13.1)', async () => {
    api.getTicket.mockResolvedValue(fullTicket({ column_id: 'c1' }));
    const h = detail('member', 'c1');
    await screen.findByLabelText('Priority');
    fireEvent.pointerDown(screen.getByLabelText('Priority'), { button: 0 });
    expect(h.onClose).not.toHaveBeenCalled();
    fireEvent.pointerDown(document.body, { button: 2 }); // not the main button
    expect(h.onClose).not.toHaveBeenCalled();
    fireEvent.pointerDown(document.body, { button: 0 });
    expect(h.onClose).toHaveBeenCalledTimes(1);
  });

  it('a member sets who does it in Next step, deadline and visibility on the pills', async () => {
    api.getTicket.mockResolvedValue(fullTicket({ column_id: 'c1' }));
    const h = detail('member', 'c1');
    await screen.findByLabelText('Who does it');
    fireEvent.change(screen.getByLabelText('Who does it'), { target: { value: 'm1' } });
    await waitFor(() => expect(api.updateTicket).toHaveBeenCalledWith(expect.anything(), 't1', { assignee_id: 'm1' }));
    expect(screen.queryByLabelText('Deadline')).toBeNull(); // no deadline yet: "+ Deadline" opens one
    fireEvent.click(screen.getByRole('button', { name: '+ Deadline' }));
    fireEvent.change(screen.getByLabelText('Deadline'), { target: { value: '2030-02-01' } });
    fireEvent.change(screen.getByLabelText('Who can see it'), { target: { value: 'members' } });
    await waitFor(() => expect(api.updateTicket).toHaveBeenCalledTimes(3));
    expect(api.updateTicket).toHaveBeenCalledWith(expect.anything(), 't1', { visibility: 'members' });
    expect(h.onChanged).toHaveBeenCalledWith('t1', { due_date: '2030-02-01' });
    // Only team members can be assignees.
    const options = Array.from((screen.getByLabelText('Who does it') as HTMLSelectElement).options).map((o) => o.text);
    expect(options).toEqual(['Nobody', 'Mia Member']);
  });

  it('a client can approve or reopen a ticket in a Done column', async () => {
    api.getTicket.mockResolvedValue(fullTicket({ column_id: 'c9', signoff: 'pending' }));
    const h = detail('client', 'c9');
    fireEvent.click(await screen.findByRole('button', { name: 'Approve' }));
    await waitFor(() => expect(api.signOff).toHaveBeenCalledWith(expect.anything(), 't1', 'approved'));
    expect(h.onSignedOff).toHaveBeenCalled();
    fireEvent.click(screen.getByRole('button', { name: 'Reopen' }));
    await waitFor(() => expect(api.signOff).toHaveBeenCalledWith(expect.anything(), 't1', 'reopened'));
  });

  it('members see the sign-off state but do not sign off for the client', async () => {
    api.getTicket.mockResolvedValue(fullTicket({ column_id: 'c9', signoff: 'pending' }));
    detail('member', 'c9');
    await screen.findByText('Waiting for the client to approve or reopen.');
    expect(screen.queryByRole('button', { name: 'Approve' })).toBeNull();
  });

  it('shows a share link for the ticket', async () => {
    api.getTicket.mockResolvedValue(fullTicket({ column_id: 'c1', number: 142 }));
    detail('client', 'c1');
    expect(await screen.findByText('/t/ACME-142')).toBeTruthy();
  });
});

describe('comments by role', () => {
  it('a client always posts comments the team and client can see, with no team-only choice', async () => {
    render(<Comments ticketId="t1" role="client" />);
    expect(screen.queryByLabelText('Who can see this comment')).toBeNull();
    fireEvent.change(await screen.findByLabelText('Add a comment'), { target: { value: 'hi' } });
    fireEvent.click(screen.getByRole('button', { name: 'Post comment' }));
    await waitFor(() => expect(api.postComment).toHaveBeenCalledWith(expect.anything(), 't1', 'hi', 'client', [], 'text'));
  });

  it('a member chooses, and the safe default is team only', async () => {
    render(<Comments ticketId="t1" role="member" />);
    expect((screen.getByLabelText('Who can see this comment') as HTMLSelectElement).value).toBe('members');
    fireEvent.change(screen.getByLabelText('Add a comment'), { target: { value: 'x' } });
    fireEvent.click(screen.getByRole('button', { name: 'Post comment' }));
    await waitFor(() => expect(api.postComment).toHaveBeenCalledWith(expect.anything(), 't1', 'x', 'members', [], 'text'));
  });
});

describe('share links', () => {
  it('parses /t/CODE links (any case) and invite pages', () => {
    expect(parseRoute('/t/acme-142')).toEqual({ name: 'share', code: 'ACME-142' });
    expect(parseRoute('/t/ACME-142/')).toEqual({ name: 'share', code: 'ACME-142' });
    expect(parseRoute('/t/ACME')).toEqual({ name: 'notfound' });
    expect(parseRoute('/t/<script>-1')).toEqual({ name: 'notfound' });
    expect(parseRoute('/invite')).toEqual({ name: 'invite' });
  });

  it('opens the ticket when exactly one is visible', async () => {
    api.findTicketsByCode.mockResolvedValue([{ ticket_id: '11111111-1111-1111-1111-111111111111', project_id: '22222222-2222-2222-2222-222222222222', project_name: 'Acme' }]);
    render(<SharePage code="ACME-1" />);
    await waitFor(() =>
      expect(window.location.pathname).toBe('/p/22222222-2222-2222-2222-222222222222/t/11111111-1111-1111-1111-111111111111'),
    );
  });

  it('no access looks exactly like "does not exist"', async () => {
    api.findTicketsByCode.mockResolvedValue([]);
    const a = render(<SharePage code="ACME-1" />);
    await screen.findByText('Not found');
    const noAccess = a.container.textContent;
    a.unmount();
    const b = render(<SharePage code="ACME-1" />);
    await screen.findByText('Not found');
    expect(b.container.textContent).toBe(noAccess);
    expect(b.container.textContent).not.toMatch(/permission|access denied|exists/i);
  });
});

describe('invite page', () => {
  const token = 'a'.repeat(64);

  it('signed out: checks the link, then offers a magic link to the invited email; token leaves the address bar', async () => {
    session.current = null;
    window.history.replaceState(null, '', `/invite#${token}`);
    api.startInvite.mockResolvedValue('new@client.test');
    render(<InvitePage />);
    expect(await screen.findByText('new@client.test')).toBeTruthy();
    expect(window.location.hash).toBe('');
    expect(api.startInvite).toHaveBeenCalledWith(expect.any(String), token);
  });

  it('signed out with a used or expired link: a plain "not valid" message', async () => {
    session.current = null;
    window.history.replaceState(null, '', `/invite#${token}`);
    api.startInvite.mockResolvedValue(null);
    render(<InvitePage />);
    expect(await screen.findByText('Invite not valid')).toBeTruthy();
  });

  it('signed in: accepts once with the saved token and opens the project', async () => {
    window.localStorage.setItem('eh-invite-token', token);
    window.history.replaceState(null, '', '/invite');
    api.acceptInvite.mockResolvedValue({ role: 'client', workspace_id: 'w', project_id: '33333333-3333-3333-3333-333333333333' });
    render(<InvitePage />);
    fireEvent.change(screen.getByLabelText(/Your name/), { target: { value: 'Casey' } });
    fireEvent.click(screen.getByRole('button', { name: 'Accept invite' }));
    await waitFor(() => expect(window.location.pathname).toBe('/p/33333333-3333-3333-3333-333333333333'));
    expect(api.acceptInvite).toHaveBeenCalledWith(expect.anything(), token, 'Casey');
    expect(window.localStorage.getItem('eh-invite-token')).toBeNull();
  });

  it('a wrong or used invite shows the reason and keeps you on the page', async () => {
    window.localStorage.setItem('eh-invite-token', token);
    api.acceptInvite.mockRejectedValue(new api.ApiError('This invite was sent to a different email address.'));
    render(<InvitePage />);
    fireEvent.click(screen.getByRole('button', { name: 'Accept invite' }));
    expect(await screen.findByText('This invite was sent to a different email address.')).toBeTruthy();
  });
});
