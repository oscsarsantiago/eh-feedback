import { describe, expect, it } from 'vitest';
import { fireEvent, render } from '@testing-library/react';
import { fitHeight, MIN_HEIGHT, useDragScroll } from '../src/drag-scroll';

function Board() {
  const ref = useDragScroll<HTMLDivElement>();
  return (
    <div data-testid="board" ref={ref}>
      <div data-testid="space">empty</div>
      <ul><li className="ticket" draggable data-testid="ticket"><button type="button">EH-1</button></li></ul>
    </div>
  );
}

function setup() {
  const r = render(<Board />);
  const board = r.getByTestId('board');
  let left = 100; // jsdom does not scroll: keep our own value
  Object.defineProperty(board, 'scrollLeft', { get: () => left, set: (v: number) => { left = v; }, configurable: true });
  return { ...r, board, left: () => left };
}

describe('drag to slide the board sideways', () => {
  it('dragging empty space scrolls the board', () => {
    const { board, getByTestId, left } = setup();
    fireEvent.pointerDown(getByTestId('space'), { button: 0, pointerId: 1, clientX: 300, pointerType: 'mouse' });
    fireEvent.pointerMove(board, { pointerId: 1, clientX: 240, pointerType: 'mouse' });
    expect(left()).toBe(160);
    expect(board.classList.contains('board-panning')).toBe(true);
    fireEvent.pointerUp(board, { pointerId: 1, pointerType: 'mouse' });
    expect(board.classList.contains('board-panning')).toBe(false);
  });

  it('a press on a ticket never pans (the ticket keeps its own drag)', () => {
    const { board, getByText, left } = setup();
    fireEvent.pointerDown(getByText('EH-1'), { button: 0, pointerId: 1, clientX: 300, pointerType: 'mouse' });
    fireEvent.pointerMove(board, { pointerId: 1, clientX: 200, pointerType: 'mouse' });
    expect(left()).toBe(100);
  });

  it('a tiny move stays a click', () => {
    const { board, getByTestId, left } = setup();
    fireEvent.pointerDown(getByTestId('space'), { button: 0, pointerId: 1, clientX: 300, pointerType: 'mouse' });
    fireEvent.pointerMove(board, { pointerId: 1, clientX: 298, pointerType: 'mouse' });
    expect(left()).toBe(100);
  });

  it('holding a dragged ticket near the right edge scrolls right', () => {
    const { board, left } = setup();
    board.getBoundingClientRect = () => ({ left: 0, right: 800, top: 0, bottom: 400, width: 800, height: 400, x: 0, y: 0, toJSON() {} });
    board.dispatchEvent(new MouseEvent('dragover', { clientX: 790, bubbles: true })); // jsdom has no DragEvent
    expect(left()).toBeGreaterThan(100);
  });

  it('columns fit the screen: height = window bottom minus board top', () => {
    const { board } = setup();
    const rect = (top: number) => () => ({ left: 0, right: 800, top, bottom: top + 400, width: 800, height: 400, x: 0, y: top, toJSON() {} });
    window.innerHeight = 900;
    board.getBoundingClientRect = rect(200);
    expect(fitHeight(board)).toBe(692);
    board.getBoundingClientRect = rect(800); // tiny window: never squashed
    expect(fitHeight(board)).toBe(MIN_HEIGHT);
  });

  it('sets --board-h on the board', () => {
    const { board } = setup();
    expect(board.style.getPropertyValue('--board-h')).toMatch(/^\d+px$/);
  });
});
