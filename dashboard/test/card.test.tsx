// 0.9.0 board cards: assignee, comment counts (total + new to you), the quick tech line, deadlines.
import { render } from '@testing-library/react';
import { describe, expect, it } from 'vitest';
import { CardInfoContext, initials, techLine, type CardInfo } from '../src/components/card-info';
import { TicketCard } from '../src/components/TicketCard';
import type { TicketSummary } from '../src/types';
import { col, tix } from './fixtures';

const noop = () => undefined;

function card(ticket: TicketSummary, info: Partial<CardInfo> = {}, done = false) {
  const value: CardInfo = { names: {}, myId: null, comments: new Map(), ...info };
  return render(
    <CardInfoContext.Provider value={value}>
      <ul>
        <TicketCard ticket={ticket} prefix="EH" columns={[{ ...col('a', 0, 'New'), is_done: done }]} onOpen={noop} onKeyMove={noop} onDragStart={noop} onDragEnd={noop} />
      </ul>
    </CardInfoContext.Provider>,
  ).container;
}

describe('board card', () => {
  it('shows the reviewer while a ticket waits for sign-off, else the assignee', () => {
    const t = { ...tix('t1', 'a', 1, 3), assignee_id: '7', reviewer_id: '8', signoff: 'pending' as const };
    const c = card(t, { names: { '7': 'Sam Smith', '8': 'Pat Lee' } });
    expect(c.querySelector('.ticket-assignee')?.textContent).toBe('To check: Pat Lee · to check');
    expect(c.textContent).not.toContain('awaiting sign-off');
    const back = card({ ...t, signoff: null }, { names: { '7': 'Sam Smith', '8': 'Pat Lee' } });
    expect(back.querySelector('.ticket-assignee')?.textContent).toBe('Assigned to Sam Smith');
  });

  it('shows who it is assigned to by name, or nothing when nobody is', () => {
    const t = { ...tix('t1', 'a', 1, 3), assignee_id: '7' };
    const c = card(t, { names: { '7': 'Sam Smith' } });
    expect(c.querySelector('.ticket-assignee')?.textContent).toBe('Assigned to Sam Smith');
    expect(c.querySelector('.ticket-assignee')?.getAttribute('title')).toBe('Assigned to Sam Smith');
    expect(card(tix('t2', 'a', 1)).querySelector('.ticket-assignee')).toBeNull();
    expect(card({ ...t, assignee_id: '9' }, { myId: '9' }).querySelector('.ticket-assignee')?.textContent).toContain('You');
  });

  it('shows new comments as a badge and the total quietly (from the board data, no extra request)', () => {
    const t = tix('t1', 'a', 1);
    const c = card(t, { comments: new Map([['t1', { total: 5, unread: 2 }]]) });
    expect(c.querySelector('.badge-comments')?.textContent).toContain('2');
    expect(c.querySelector('.ticket-comments')?.textContent).toContain('2 new comments');
    expect(c.querySelector('.ticket-comments')?.textContent).toContain('5 comments in all');
    const read = card(t, { comments: new Map([['t1', { total: 1, unread: 0 }]]) });
    expect(read.querySelector('.badge-comments')).toBeNull();
    expect(read.querySelector('.ticket-comments')?.textContent).toContain('1 comment in all');
    expect(card(t).querySelector('.ticket-comments')).toBeNull();
  });

  it('keeps the tech line off the card; shows the page and an overdue deadline; no Move list', () => {
    const t = { ...tix('t1', 'a', 1, 3), browser: 'Safari', os: 'macOS', viewport_w: 820, viewport_h: 1180, page_url: 'https://shop.test/about/', due_date: '2020-01-02' };
    const c = card(t);
    expect(c.querySelector('.ticket-tech')).toBeNull();
    expect(c.querySelector('.ticket-page')?.textContent).toBe('/about');
    expect(c.querySelector('.pill-overdue')?.textContent).toMatch(/^Overdue · /);
    expect(c.querySelector('select')).toBeNull();
    // In a Done column a past deadline is not "overdue".
    expect(card(t, {}, true).querySelector('.pill-overdue')).toBeNull();
    // A hostile page address is not shown as a path, and nothing becomes HTML.
    const evil = card({ ...t, page_url: 'javascript:alert(1)', title: '<img src=x onerror=alert(1)>' });
    expect(evil.querySelector('.ticket-page')).toBeNull();
    expect(evil.querySelector('img')).toBeNull();
  });

  it('helpers', () => {
    expect(initials('Olive')).toBe('O');
    expect(initials('  ')).toBe('?');
    expect(initials('Ann de Vries')).toBe('AV');
    expect(techLine({ browser: 'Chrome', os: null, viewport_w: 1280, viewport_h: null })).toBe('Chrome');
    expect(techLine({})).toBe('');
  });
});
