import { act, renderHook } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';

vi.mock('../src/edition', async (orig) => ({ ...(await orig<typeof import('../src/edition')>()), isWp: true }));

import { ticketLabel } from '../src/format';
import { knownTicketId, navigate, parseRoute, setSearch, ticketPath, useSearch, usePath } from '../src/router';

afterEach(() => {
  window.history.replaceState(null, '', '/');
});

describe('the router in the WordPress build', () => {
  it('keeps its path and filters after the # and leaves WordPress’ own address alone', () => {
    window.history.replaceState(null, '', '/client-feedback/?page_id=5');
    const path = renderHook(() => usePath());
    const search = renderHook(() => useSearch());
    expect(path.result.current).toBe('/');

    act(() => navigate('/p/abc/t/def'));
    expect(window.location.pathname + window.location.search).toBe('/client-feedback/?page_id=5');
    expect(window.location.hash).toBe('#/p/abc/t/def');
    expect(path.result.current).toBe('/p/abc/t/def');

    act(() => setSearch('?view=list&mine=1'));
    expect(window.location.hash).toBe('#/p/abc/t/def?view=list&mine=1');
    expect(path.result.current).toBe('/p/abc/t/def');
    expect(search.result.current).toBe('?view=list&mine=1');
  });

  it('opens the ticket a short link points at', () => {
    const id = '33333333-3333-4333-8333-333333333331';
    const pid = '11111111-1111-4111-8111-111111111111';
    window.history.replaceState(null, '', `/wp-admin/admin.php?page=eh-feedback-board#/p/${pid}/t/${id}`);
    const path = renderHook(() => usePath());
    expect(parseRoute(path.result.current)).toEqual({ name: 'board', projectId: pid, ticketId: id });
  });

  it('uses the plain ticket number: #/t/142 and "#142"', () => {
    const id = '33333333-3333-4333-8333-333333333331';
    expect(parseRoute('/t/142')).toEqual({ name: 'ticket', number: 142 });
    for (const bad of ['/t/0', '/t/012', '/t/1x', '/t/12345678901', '/t/-1']) expect(parseRoute(bad), bad).toEqual({ name: 'notfound' });
    expect(ticketPath('p', id, 142)).toBe('/t/142');
    expect(knownTicketId(142)).toBe(id);
    expect(ticketPath('p', id, null)).toBe(`/p/p/t/${id}`); // no number known: the old address
    expect(ticketLabel('EH', 142)).toBe('#142');
  });

  it('follows the back button (hash changes)', () => {
    const path = renderHook(() => usePath());
    act(() => {
      window.location.hash = '#/p/x';
      window.dispatchEvent(new HashChangeEvent('hashchange'));
    });
    expect(path.result.current).toBe('/p/x');
  });
});
