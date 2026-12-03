import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import { CommentList } from '../src/components/CommentList';
import { DeleteColumnDialog } from '../src/components/DeleteColumnDialog';
import { TicketCard } from '../src/components/TicketCard';
import { TicketContent } from '../src/components/TicketContent';
import { col, fullTicket, tix } from './fixtures';

const EVIL = '<img src=x onerror="alert(1)"><script>alert(2)</script><b>bold</b>';

describe('plain-text rendering (stored XSS guard)', () => {
  it('shows a hostile ticket as text and creates no elements from it', () => {
    const t = fullTicket({
      title: EVIL,
      body: EVIL,
      guest_name: EVIL,
      element_selector: EVIL,
      console_errors: [EVIL, { message: EVIL, source: 'javascript:alert(3)' }],
      page_url: 'javascript:alert(4)',
    });
    const { container } = render(<TicketContent ticket={t} prefix="ACME" />);
    expect(container.querySelector('img, script, b')).toBeNull();
    expect(container.textContent).toContain('<img src=x onerror="alert(1)">');
    expect(container.textContent).toContain('<script>alert(2)</script>');
    // A javascript: page address is not turned into a link.
    expect(container.querySelector('a[href^="javascript"]')).toBeNull();
  });

  it('opens real page links safely', () => {
    render(<TicketContent ticket={fullTicket()} prefix="ACME" />);
    const link = screen.getByRole('link', { name: 'https://example.com/' });
    expect(link.getAttribute('rel')).toContain('noopener');
    expect(link.getAttribute('target')).toBe('_blank');
  });

  it('shows hostile board cards and comments as text', () => {
    const { container } = render(
      <ul>
        <TicketCard
          ticket={{ ...tix('t1', 'a', 1), title: EVIL }}
          prefix="ACME"
          columns={[col('a', 0)]}
          onOpen={() => undefined}
          onKeyMove={() => undefined}
          onDragStart={() => undefined}
          onDragEnd={() => undefined}
        />
      </ul>,
    );
    render(
      <CommentList
        myId="me"
        comments={[{ id: 'c1', ticket_id: 't1', author_id: 'x', body: EVIL, visibility: 'members', created_at: '2026-11-29T10:00:00Z' }]}
      />,
      { container },
    );
    expect(container.querySelector('img, script, b')).toBeNull();
    expect(container.textContent).toContain('<script>alert(2)</script>');
  });

  it('labels the reader’s own comments "You" and others by their name', () => {
    const c = (id: string, author: string) => ({ id, ticket_id: 't', author_id: author, body: id, visibility: 'client' as const, created_at: '2026-11-29T10:00:00Z' });
    render(<CommentList myId="me" names={{ other: 'Mia' }} comments={[c('mine', 'me'), c('theirs', 'other'), c('x', 'gone')]} />);
    expect(screen.getByText('You')).toBeTruthy();
    expect(screen.getByText('Mia')).toBeTruthy();
    expect(screen.getByText('Someone on the project')).toBeTruthy();
  });
});

describe('ticket card', () => {
  const setup = () => {
    const h = { onOpen: vi.fn(), onKeyMove: vi.fn() };
    render(
      <ul>
        <TicketCard
          ticket={tix('t1', 'a', 1, 7)}
          prefix="ACME"
          columns={[col('a', 0, 'New'), col('b', 1, 'Done')]}
          onDragStart={() => undefined}
          onDragEnd={() => undefined}
          {...h}
        />
      </ul>,
    );
    return h;
  };

  it('shows the ticket number and opens on click', () => {
    const h = setup();
    expect(screen.getByText('ACME-7')).toBeTruthy();
    fireEvent.click(screen.getByRole('button', { name: /Ticket t1/ }));
    expect(h.onOpen).toHaveBeenCalled();
  });

  it('can be moved with the keyboard (Alt + arrows); no Move list on the card any more', () => {
    const h = setup();
    fireEvent.keyDown(screen.getByRole('button', { name: /Ticket t1/ }), { key: 'ArrowRight', altKey: true });
    expect(h.onKeyMove).toHaveBeenCalledWith('right');
    fireEvent.keyDown(screen.getByRole('button', { name: /Ticket t1/ }), { key: 'ArrowRight' }); // no Alt: ignored
    expect(h.onKeyMove).toHaveBeenCalledTimes(1);
    expect(screen.queryByLabelText('Move ACME-7 to another column')).toBeNull();
    expect(document.querySelector('select')).toBeNull();
  });
});

describe('delete column dialog', () => {
  it('asks where the tickets go and passes the choice back', () => {
    const onConfirm = vi.fn();
    render(
      <DeleteColumnDialog
        column={col('a', 0, 'New')}
        others={[col('b', 1, 'Doing'), col('c', 2, 'Done')]}
        ticketCount={3}
        busy={false}
        onCancel={() => undefined}
        onConfirm={onConfirm}
      />,
    );
    expect(screen.getByText(/3 tickets/)).toBeTruthy();
    fireEvent.change(screen.getByLabelText('Move the tickets to'), { target: { value: 'c' } });
    fireEvent.click(screen.getByRole('button', { name: 'Delete column' }));
    expect(onConfirm).toHaveBeenCalledWith('c');
  });

  it('does not ask when the column is empty', () => {
    render(
      <DeleteColumnDialog column={col('a', 0)} others={[col('b', 1)]} ticketCount={0} busy={false} onCancel={() => undefined} onConfirm={() => undefined} />,
    );
    expect(screen.queryByLabelText('Move the tickets to')).toBeNull();
  });
});
