import { useCallback, useRef } from 'react';

// Things that keep their own mouse behaviour: a press on them never pans the board.
const INTERACTIVE = 'a, button, input, textarea, select, summary, label, [draggable="true"], [contenteditable], .ticket, .rename, .menu-items';

/** How close (px) to the board's left/right edge a dragged ticket starts scrolling it. */
export const EDGE = 60;

/** Smallest height (px) the board's columns get, even on a tiny screen. */
export const MIN_HEIGHT = 320;

/**
 * Space (px) from the board's top to the bottom of the window, so the whole board,
 * including its sideways scroll bar, fits on screen when the page is scrolled to the top.
 */
export function fitHeight(el: HTMLElement): number {
  const top = el.getBoundingClientRect().top + window.scrollY;
  return Math.max(MIN_HEIGHT, Math.floor(window.innerHeight - top - 8));
}

/**
 * Lets people move the board sideways:
 * - press on empty board space (not a ticket or button) and drag left/right;
 * - while dragging a ticket, holding it near the left/right edge scrolls the board
 *   (and near the top/bottom of a long column scrolls that column);
 * - sets `--board-h` so columns fit the screen and scroll inside themselves.
 */
export function useDragScroll<T extends HTMLElement>() {
  const cleanup = useRef<(() => void) | null>(null);

  // A callback ref, so it also works when the board appears after loading or after the list view.
  return useCallback((el: T | null) => {
    cleanup.current?.();
    cleanup.current = null;
    if (!el) return;

    let pan: { id: number; x: number; left: number; moved: boolean } | null = null;

    function onPointerDown(e: PointerEvent) {
      if (e.button !== 0 || e.pointerType === 'touch') return; // touch already swipes
      const t = e.target as Element | null;
      if (!t || t.closest(INTERACTIVE)) return;
      pan = { id: e.pointerId, x: e.clientX, left: el!.scrollLeft, moved: false };
    }
    function onPointerMove(e: PointerEvent) {
      if (!pan || e.pointerId !== pan.id) return;
      const dx = e.clientX - pan.x;
      if (!pan.moved) {
        if (Math.abs(dx) < 4) return; // a plain click stays a click
        pan.moved = true;
        el!.classList.add('board-panning');
        try { el!.setPointerCapture(e.pointerId); } catch { /* jsdom */ }
      }
      el!.scrollLeft = pan.left - dx;
      e.preventDefault();
    }
    function onPointerUp(e: PointerEvent) {
      if (!pan || e.pointerId !== pan.id) return;
      pan = null;
      el!.classList.remove('board-panning');
      try { el!.releasePointerCapture(e.pointerId); } catch { /* not captured */ }
    }

    // Ticket drag (native drag and drop): scroll when near an edge.
    function onDragOver(e: DragEvent) {
      const box = el!.getBoundingClientRect();
      const fromLeft = e.clientX - box.left;
      const fromRight = box.right - e.clientX;
      if (fromLeft < EDGE) el!.scrollLeft -= Math.ceil((EDGE - fromLeft) / 3);
      else if (fromRight < EDGE) el!.scrollLeft += Math.ceil((EDGE - fromRight) / 3);
      const list = (e.target as Element | null)?.closest?.('.column-list');
      if (list instanceof HTMLElement) {
        const lb = list.getBoundingClientRect();
        const fromTop = e.clientY - lb.top;
        const fromBottom = lb.bottom - e.clientY;
        if (fromTop < EDGE) list.scrollTop -= Math.ceil((EDGE - fromTop) / 3);
        else if (fromBottom < EDGE) list.scrollTop += Math.ceil((EDGE - fromBottom) / 3);
      }
    }

    // Fit the screen: recompute when the window or the things above the board change size.
    let lastH = -1;
    function fit() {
      const h = fitHeight(el!);
      if (h === lastH) return;
      lastH = h;
      el!.style.setProperty('--board-h', `${h}px`);
    }
    fit();
    window.addEventListener('resize', fit);
    const watch = typeof ResizeObserver === 'function' ? new ResizeObserver(fit) : null;
    if (watch && el.parentElement) watch.observe(el.parentElement);

    el.addEventListener('pointerdown', onPointerDown);
    el.addEventListener('pointermove', onPointerMove);
    el.addEventListener('pointerup', onPointerUp);
    el.addEventListener('pointercancel', onPointerUp);
    el.addEventListener('dragover', onDragOver);
    cleanup.current = () => {
      el.removeEventListener('pointerdown', onPointerDown);
      el.removeEventListener('pointermove', onPointerMove);
      el.removeEventListener('pointerup', onPointerUp);
      el.removeEventListener('pointercancel', onPointerUp);
      el.removeEventListener('dragover', onDragOver);
      window.removeEventListener('resize', fit);
      watch?.disconnect();
    };
  }, []);
}
