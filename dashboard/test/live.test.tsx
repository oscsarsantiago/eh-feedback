import { renderHook } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { LIVE_MS, useLive } from '../src/live';

let visibility: DocumentVisibilityState = 'visible';

beforeEach(() => {
  vi.useFakeTimers();
  visibility = 'visible';
  vi.spyOn(document, 'visibilityState', 'get').mockImplementation(() => visibility);
});
afterEach(() => {
  vi.restoreAllMocks();
  vi.useRealTimers();
});

describe('useLive (board and comments update without a reload)', () => {
  it('checks every few seconds while the page is visible, and stops when unmounted', async () => {
    const check = vi.fn().mockResolvedValue(undefined);
    const { unmount } = renderHook(() => useLive(check));
    await vi.advanceTimersByTimeAsync(LIVE_MS * 3);
    expect(check).toHaveBeenCalledTimes(3);
    unmount();
    await vi.advanceTimersByTimeAsync(LIVE_MS * 3);
    expect(check).toHaveBeenCalledTimes(3);
  });

  it('does nothing in a hidden tab, and checks at once when the tab comes back', async () => {
    const check = vi.fn().mockResolvedValue(undefined);
    renderHook(() => useLive(check));
    visibility = 'hidden';
    await vi.advanceTimersByTimeAsync(LIVE_MS * 3);
    expect(check).not.toHaveBeenCalled();
    visibility = 'visible';
    document.dispatchEvent(new Event('visibilitychange'));
    await vi.advanceTimersByTimeAsync(0);
    expect(check).toHaveBeenCalledTimes(1);
  });

  it('waits while a button is held (dragging a card)', async () => {
    const check = vi.fn().mockResolvedValue(undefined);
    renderHook(() => useLive(check));
    window.dispatchEvent(new Event('pointerdown'));
    await vi.advanceTimersByTimeAsync(LIVE_MS * 2);
    expect(check).not.toHaveBeenCalled();
    window.dispatchEvent(new Event('pointerup'));
    await vi.advanceTimersByTimeAsync(LIVE_MS);
    expect(check).toHaveBeenCalledTimes(1);
  });

  it('never runs two checks at once, and keeps going after a failed one', async () => {
    let finish: () => void = () => undefined;
    const check = vi.fn(() => new Promise<void>((r) => (finish = r)));
    renderHook(() => useLive(check));
    await vi.advanceTimersByTimeAsync(LIVE_MS * 3);
    expect(check).toHaveBeenCalledTimes(1); // the first one is still running
    finish();
    await vi.advanceTimersByTimeAsync(LIVE_MS);
    expect(check).toHaveBeenCalledTimes(2);

    const failing = vi.fn().mockRejectedValue(new Error('offline'));
    renderHook(() => useLive(failing));
    await vi.advanceTimersByTimeAsync(LIVE_MS * 2);
    expect(failing).toHaveBeenCalledTimes(2);
  });

  it('is off when disabled (e.g. while saving)', async () => {
    const check = vi.fn().mockResolvedValue(undefined);
    renderHook(() => useLive(check, false));
    await vi.advanceTimersByTimeAsync(LIVE_MS * 3);
    expect(check).not.toHaveBeenCalled();
  });
});
