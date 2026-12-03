// 0.13.3: team members get "For the team" in the feedback form (priority, who can see it, who it
// is ready for and what to do). The server checks it all again; these check the widget's side.
import { describe, expect, it } from 'vitest';
import { buildPayload, type PayloadInput } from '../src/payload';
import { teamFields } from '../src/ui';
import { parseSession, parseTeam } from '../src/wp';

const base: PayloadInput = {
  comment: 'Footer year is wrong',
  guest: null,
  wp: { formToken: '', trap: '' },
  pageHref: 'https://site.test/',
  pin: null,
  info: { browser: 'Chrome', browser_version: '142.0', os: 'Windows 10/11', device: 'desktop', screen_w: 1920, screen_h: 1080, viewport_w: 1265, viewport_h: 800, device_pixel_ratio: 1 },
  consoleErrors: [],
  screenshot: { status: 'skipped', reason: null },
};

describe('team extras in the feedback form', () => {
  it('reads the team list defensively', () => {
    const team = parseTeam({ people: [{ id: '2', name: 'Mia', you: false }, { id: 'x1', name: 'Bad id' }, { id: '7', name: 'Me', you: true }, 'junk'], actions: ['fix', 'check', 'Bad!'], columns: [{ id: 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', name: 'New', done: false }, { id: 'nope', name: 'Bad' }] });
    expect(team).toEqual({ people: [{ id: '2', name: 'Mia', you: false }, { id: '7', name: 'Me', you: true }], actions: ['fix', 'check'], columns: [{ id: 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', name: 'New' }] });
    // An older plugin sends no columns: no Status field.
    expect(parseTeam({ people: [], actions: [] })?.columns).toEqual([]);
    expect(parseTeam(undefined)).toBeNull();
    expect(parseTeam({ people: 'no' })).toBeNull();
    // Not on the team: the session has no team part.
    expect(parseSession({ logged_in: true, can_submit: true, guests_enabled: false })?.team).toBeNull();
  });

  it('shows the same fields as the ticket view; "To do" can be picked once someone is; sends who and what together', () => {
    const NEW = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
    const DOING = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';
    const t = teamFields({ people: [{ id: '2', name: 'Mia', you: false }, { id: '7', name: 'Me', you: true }], actions: ['fix', 'review', 'write'], columns: [{ id: NEW, name: 'New' }, { id: DOING, name: 'Doing' }] });
    document.body.append(t.box);
    // 0.14.3: the same labels as the ticket view, in its order.
    expect(Array.from(t.box.querySelectorAll('label')).map((l) => l.textContent)).toEqual(['Assign to', 'To do', 'Status', 'Priority', 'Due', 'Who can see it']);
    const who = t.box.querySelector('#tw') as HTMLSelectElement;
    const what = t.box.querySelector('#ta') as HTMLSelectElement;
    expect(Array.from(who.options).map((o) => o.text)).toEqual(['Nobody yet', 'Mia', 'Me (you)']);
    expect(what.disabled).toBe(true);
    expect(t.value()).toEqual({ priority: 'normal', visibility: 'client', column_id: NEW });
    who.value = '2';
    who.dispatchEvent(new Event('change'));
    expect(what.disabled).toBe(false);
    expect(Array.from(what.options).map((o) => o.value)).toEqual(['fix', 'review']); // never more than the four choices
    what.value = 'review';
    (t.box.querySelector('#tp') as HTMLSelectElement).value = 'urgent';
    (t.box.querySelector('#tv') as HTMLSelectElement).value = 'members';
    (t.box.querySelector('#tst') as HTMLSelectElement).value = DOING;
    (t.box.querySelector('#td') as HTMLInputElement).value = '2027-01-15';
    expect(t.value()).toEqual({ priority: 'urgent', visibility: 'members', assignee_id: '2', next_action: 'review', column_id: DOING, due_date: '2027-01-15' });
    t.box.remove();
  });

  it('puts the choices in the ticket (WordPress only), never a person without an action', () => {
    expect(buildPayload({ ...base, team: { priority: 'high', visibility: 'members', assignee_id: '2', next_action: 'fix' } }).team).toEqual({ priority: 'high', visibility: 'members', assignee_id: '2', next_action: 'fix' });
    expect(buildPayload({ ...base, team: { priority: 'low', visibility: 'client', assignee_id: '2' } }).team).toEqual({ priority: 'low', visibility: 'client' });
    expect(buildPayload({ ...base, team: { priority: 'low', visibility: 'client', column_id: 'c', due_date: '2027-01-15' } }).team).toEqual({ priority: 'low', visibility: 'client', column_id: 'c', due_date: '2027-01-15' });
    expect(buildPayload(base).team).toBeUndefined();
    expect(buildPayload({ ...base, wp: undefined, team: { priority: 'high', visibility: 'members' } }).team).toBeUndefined(); // hosted: never
  });
});
