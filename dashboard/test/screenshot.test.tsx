import { fireEvent, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { Screenshot } from '../src/components/Screenshot';
import { TicketContent } from '../src/components/TicketContent';
import { fullTicket } from './fixtures';

const api = vi.hoisted(() => ({ fetchScreenshotUrl: vi.fn() }));
vi.mock('../src/api', () => api);
vi.mock('../src/auth', () => ({ useAuth: () => ({ session: { user: { id: 'me' }, access_token: 'jwt' }, loading: false }) }));

afterEach(() => vi.clearAllMocks());

const URL = 'https://api.example.com/files/shot.webp?sig=abc';

describe('screenshot on the ticket', () => {
  it('sits right under the comment, before the captured details', () => {
    render(<TicketContent ticket={fullTicket()} prefix="ACME" media={<p>THE PICTURE</p>} />);
    const order = Array.from(document.body.querySelectorAll('section[aria-label="Comment"], p, h3')).map((e) => e.textContent ?? '');
    const pic = order.indexOf('THE PICTURE');
    expect(pic).toBeGreaterThan(-1);
    expect(order.indexOf('Captured details')).toBeGreaterThan(pic);
  });

  it('opens full size on click and Escape closes only the full-size view', async () => {
    api.fetchScreenshotUrl.mockResolvedValue(URL);
    const ticketClose = vi.fn();
    window.addEventListener('keydown', ticketClose);
    try {
      render(<Screenshot ticket={fullTicket({ screenshot_key: 'k', pin_x: 50, pin_y: 25, viewport_w: 100, viewport_h: 100 })} />);
      const open = await screen.findByRole('button', { name: 'Show the screenshot full size' });
      fireEvent.click(open);

      const zoom = screen.getByRole('dialog', { name: 'Screenshot, full size' });
      expect(zoom.querySelector('img')?.getAttribute('src')).toBe(URL);
      expect(zoom.querySelector('.pin')).not.toBeNull();
      expect(document.activeElement?.textContent).toBe('Close');

      fireEvent.keyDown(document.activeElement!, { key: 'Escape' });
      expect(screen.queryByRole('dialog')).toBeNull();
      // The ticket panel listens on window for Escape: it must not hear this one.
      expect(ticketClose).not.toHaveBeenCalled();
      expect(document.activeElement).toBe(open);
    } finally {
      window.removeEventListener('keydown', ticketClose);
    }
  });

  it('closes when clicking the dark area but not the picture', async () => {
    api.fetchScreenshotUrl.mockResolvedValue(URL);
    render(<Screenshot ticket={fullTicket({ screenshot_key: 'k' })} />);
    fireEvent.click(await screen.findByRole('button', { name: 'Show the screenshot full size' }));
    const zoom = screen.getByRole('dialog');
    fireEvent.click(zoom.querySelector('img')!);
    expect(screen.queryByRole('dialog')).not.toBeNull();
    fireEvent.click(zoom);
    expect(screen.queryByRole('dialog')).toBeNull();
  });

  it('says so when there is no screenshot, without asking the server', () => {
    render(<Screenshot ticket={fullTicket({ screenshot_key: null })} />);
    expect(screen.getByText('No screenshot for this ticket.')).toBeTruthy();
    expect(api.fetchScreenshotUrl).not.toHaveBeenCalled();
  });
});
