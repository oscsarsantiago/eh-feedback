// The "Next step" box on a ticket (0.12.0 handoffs): "Ready for action by Mia: fix it", with
// Done / Looks good / Needs changes for the person it waits on and Hand off / Close for the team.
// The server decides who gets which button (step_actions) and checks again.
import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { NextStep, stepNotice } from '../src/components/NextStep';
import { CommentList } from '../src/components/CommentList';
import { threads } from '../src/comment-threads';
import type { Comment, Person, Ticket } from '../src/types';
import { fullTicket } from './fixtures';

const api = vi.hoisted(() => ({ ApiError: class ApiError extends Error {}, stepTicket: vi.fn() }));
vi.mock('../src/api', () => api);
vi.mock('../src/supabase', () => ({ supabase: {} }));

const people: Person[] = [
  { user_id: 'm1', display_name: 'Mia Member', role: 'member' },
  { user_id: 'm2', display_name: 'Ryan Owner', role: 'member' },
  { user_id: 'c1', display_name: 'Casey Client', role: 'client' },
] as Person[];

function box(over: Partial<Ticket>, opts: { isMember?: boolean; myId?: string; closed?: boolean; handoffs?: boolean } = {}) {
  const onStepped = vi.fn();
  const onSave = vi.fn();
  const view = render(
    <NextStep
      ticket={fullTicket(over)}
      isMember={opts.isMember ?? true}
      people={people}
      handoffChoices={people}
      myId={opts.myId ?? 'm2'}
      closed={opts.closed ?? false}
      handoffs={opts.handoffs ?? true}
      onSave={onSave}
      onStepped={onStepped}
    />,
  );
  return { c: view.container, onStepped, onSave };
}

beforeEach(() => {
  api.stepTicket.mockReset();
  api.stepTicket.mockResolvedValue(fullTicket({}));
});

describe('next step (handoffs)', () => {
  it('says who it is ready for and what to do (no "handed over by" line)', () => {
    const { c } = box({ assignee_id: 'm1', next_action: 'fix', step_by: 'm2', step_actions: ['handoff', 'close'] });
    expect(c.querySelector('.next-who')?.textContent).toBe('Mia Member');
    expect(c.querySelector('.next-what')?.textContent).toBe('Fix');
    expect(c.textContent).not.toContain('Handed over');
    expect(screen.getByRole('button', { name: 'Reassign…' })).toBeTruthy();
  });

  it('the person it waits on presses Ready for review (note optional); it goes to the server', async () => {
    const { onStepped } = box({ assignee_id: 'm1', next_action: 'fix', step_by: 'm2', step_actions: ['handoff', 'done', 'changes', 'close'] }, { myId: 'm1' });
    fireEvent.click(screen.getByRole('button', { name: 'Ready for review' }));
    fireEvent.change(screen.getByLabelText('Note (optional)'), { target: { value: 'Fixed on all posts' } });
    fireEvent.click(screen.getByRole('button', { name: 'Ready for review' }));
    await waitFor(() => expect(api.stepTicket).toHaveBeenCalledWith(expect.anything(), 't1', { decision: 'done', comment: 'Fixed on all posts' }));
    expect(onStepped).toHaveBeenCalled();
  });

  it('a client gets Looks good, or Needs changes with a note that cannot be empty', async () => {
    box({ assignee_id: 'c1', next_action: 'review', step_by: 'm2', step_actions: ['done', 'changes'] }, { isMember: false, myId: 'c1' });
    expect(screen.queryByRole('button', { name: /assign…/i })).toBeNull();
    expect(screen.queryByRole('button', { name: 'Close ticket' })).toBeNull();
    fireEvent.click(screen.getByRole('button', { name: 'Needs changes…' }));
    fireEvent.click(screen.getByRole('button', { name: 'Needs changes' }));
    expect(screen.getByRole('alert').textContent).toContain('what still needs changing');
    expect(api.stepTicket).not.toHaveBeenCalled();
    fireEvent.change(screen.getByLabelText('What still needs changing?'), { target: { value: 'Logo is blurry' } });
    fireEvent.click(screen.getByRole('button', { name: 'Needs changes' }));
    await waitFor(() => expect(api.stepTicket).toHaveBeenCalledWith(expect.anything(), 't1', { decision: 'changes', comment: 'Logo is blurry' }));
  });

  it('a client says Looks good in one click', async () => {
    box({ assignee_id: 'c1', next_action: 'review', step_actions: ['done', 'changes'] }, { isMember: false, myId: 'c1' });
    fireEvent.click(screen.getByRole('button', { name: 'Looks good ✓' }));
    await waitFor(() => expect(api.stepTicket).toHaveBeenCalledWith(expect.anything(), 't1', { decision: 'done' }));
  });

  it('finished work back with the manager ("review", set by them): close or reassign; no Done', async () => {
    box({ assignee_id: 'm2', next_action: 'review', step_by: 'm2', step_actions: ['handoff', 'done', 'changes', 'close'] });
    expect(screen.queryByRole('button', { name: 'Done ✓' })).toBeNull();
    expect(screen.getByRole('button', { name: 'Reassign…' })).toBeTruthy();
  });

  it('back with the manager ("decide"): hand it on with who and what, or close it; no Done', async () => {
    box({ assignee_id: 'm2', next_action: 'decide', step_by: 'm2', step_actions: ['handoff', 'done', 'changes', 'close'] });
    expect(screen.queryByRole('button', { name: 'Done ✓' })).toBeNull();
    fireEvent.click(screen.getByRole('button', { name: 'Reassign…' }));
    // Starts from who has it now and what for.
    expect((screen.getByLabelText('Assign to') as HTMLSelectElement).value).toBe('m2');
    fireEvent.change(screen.getByLabelText('Assign to'), { target: { value: '' } });
    const what = screen.getByLabelText('To do') as HTMLSelectElement;
    expect(Array.from(what.options).map((o) => o.value)).toEqual(['fix', 'reply', 'review', 'decide']);
    fireEvent.click(screen.getByRole('button', { name: 'Assign' }));
    expect(screen.getByRole('alert').textContent).toBe('Pick who it goes to.');
    fireEvent.change(screen.getByLabelText('Assign to'), { target: { value: 'c1' } });
    fireEvent.change(what, { target: { value: 'review' } });
    fireEvent.click(screen.getByRole('button', { name: 'Assign' }));
    await waitFor(() => expect(api.stepTicket).toHaveBeenCalledWith(expect.anything(), 't1', { decision: 'handoff', assignee_id: 'c1', next_action: 'review', comment: undefined }));
  });

  it('Remove takes it off them, so nobody has it (0.13.6); an older action still shows in the list', () => {
    const { onSave } = box({ assignee_id: 'm2', next_action: 'write', step_actions: ['handoff', 'close'] });
    fireEvent.click(screen.getByRole('button', { name: 'Reassign…' }));
    expect(Array.from((screen.getByLabelText('To do') as HTMLSelectElement).options).map((o) => o.value)).toEqual(['fix', 'reply', 'review', 'decide', 'write']);
    fireEvent.click(screen.getByRole('button', { name: /^Remove / }));
    expect(onSave).toHaveBeenCalledWith({ assignee_id: null, next_action: null });
    expect(api.stepTicket).not.toHaveBeenCalled();
  });

  it('no Remove when nobody has it yet', () => {
    box({ assignee_id: null, next_action: null, step_actions: ['handoff'] });
    fireEvent.click(screen.getByRole('button', { name: 'Assign…' }));
    expect(screen.queryByRole('button', { name: /^Remove / })).toBeNull();
  });

  it('closes a ticket', async () => {
    box({ assignee_id: 'm2', next_action: 'decide', step_actions: ['handoff', 'close'] });
    // One click, no "are you sure" (owner, 2026-12-02).
    fireEvent.click(screen.getByRole('button', { name: 'Close ticket' }));
    await waitFor(() => expect(api.stepTicket).toHaveBeenCalledWith(expect.anything(), 't1', { decision: 'close' }));
  });

  it('a team-only ticket cannot be handed to the client', () => {
    box({ visibility: 'members', step_actions: ['handoff'] });
    fireEvent.click(screen.getByRole('button', { name: 'Assign…' }));
    const options = Array.from((screen.getByLabelText('Assign to') as HTMLSelectElement).options).map((o) => o.text);
    expect(options).toEqual(['Pick someone…', 'Mia Member', 'Ryan Owner (you)']);
  });

  it('closed: says so, and offers only to reopen by handing it off', () => {
    const { c } = box({ assignee_id: null, step_actions: ['handoff'] }, { closed: true });
    expect(c.querySelector('.next-line')?.textContent).toBe('Closed. Nothing left to do.');
    expect(screen.getByRole('button', { name: 'Reopen and assign…' })).toBeTruthy();
  });

  it('nobody has it yet; a client just waits', () => {
    expect(box({ assignee_id: null, step_actions: ['handoff', 'close'] }).c.textContent).toContain('Nobody has this yet. Assign it to someone.');
    const client = box({ assignee_id: null, step_actions: [] }, { isMember: false, myId: 'c1' }).c;
    expect(client.textContent).toContain('Waiting for the team to pick it up');
    expect(client.querySelector('button')).toBeNull();
  });

  it('hosted edition: only who does it', () => {
    const { c, onSave } = box({ assignee_id: 'm1', next_action: 'fix', step_actions: ['handoff'] }, { handoffs: false });
    expect(c.querySelector('.next-line')?.textContent).toBe('Mia Member has this');
    expect(screen.queryByRole('button', { name: /assign…/i })).toBeNull();
    fireEvent.change(screen.getByLabelText('Who does it'), { target: { value: '' } });
    expect(onSave).toHaveBeenCalledWith({ assignee_id: null });
  });
});

describe('markers in the conversation', () => {
  const names = { m1: 'Mia Member', m2: 'Ryan Owner', c1: 'Casey Client' };

  it('makes each step a main post with the later comments under it', () => {
    const c = (id: string, m?: Comment['marker']) => ({ id, ticket_id: 't1', author_id: 'm1', body: id, visibility: 'client', created_at: '', marker: m ?? null }) as Comment;
    const list = [c('early'), c('assign', { kind: 'handoff', to: 'm1', action: 'fix' }), c('on it'), c('thanks'), c('done', { kind: 'done', to: 'm2', action: 'fix' }), c('good')];
    expect(threads(list).map((t) => [t.lead?.id ?? null, t.replies.map((r) => r.id)])).toEqual([
      [null, ['early']],
      ['assign', ['on it', 'thanks']],
      ['done', ['good']],
    ]);
    const { container } = render(<CommentList myId="m2" names={names} comments={list} />);
    const replies = container.querySelectorAll('.thread .thread-replies');
    expect(replies).toHaveLength(2);
    expect(replies[0]?.textContent).toContain('on it');
    expect(replies[0]?.textContent).not.toContain('good');
  });
});

// 0.14.3: after a step, the box says where the ticket went.
describe('stepNotice', () => {
  const name = (id: string | null | undefined) => (id ? ({ m1: 'Olive', me: 'You' } as Record<string, string>)[id] ?? 'Someone' : null);
  const t = (assignee_id: string | null, next_action: 'decide' | 'fix' | null) => fullTicket({ assignee_id, next_action });
  it('names the person and the task', () => {
    expect(stepNotice('done', t('m1', 'decide'), name)).toBe('Sent to Olive: Decide.');
    expect(stepNotice('changes', t('me', 'fix'), name)).toBe('Back to you: Fix.');
    expect(stepNotice('close', t(null, null), name)).toBe('Closed.');
    expect(stepNotice('handoff', t('m1', 'fix'), name)).toBeNull();
  });
});
