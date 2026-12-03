import { useEffect, useRef } from 'react';

/**
 * A ⋯ menu (`<details className="menu">`) closes when you click or tap outside it, press Escape,
 * or pick one of its buttons. Listens on the menu's own root (the WordPress board lives in a
 * Shadow DOM, where a listener on window only sees the host element).
 */
export function useMenuClose() {
  const ref = useRef<HTMLDetailsElement>(null);
  useEffect(() => {
    const el = ref.current;
    if (!el) return;
    const root = el.getRootNode() as Document | ShadowRoot;
    const onDown = (e: Event) => {
      if (el.open && !e.composedPath().includes(el)) el.open = false;
    };
    const onKey = (e: Event) => {
      if (el.open && (e as KeyboardEvent).key === 'Escape') el.open = false;
    };
    const onPick = (e: Event) => {
      if ((e.target as Element | null)?.closest?.('.menu-items button')) el.open = false;
    };
    root.addEventListener('pointerdown', onDown);
    root.addEventListener('keydown', onKey);
    el.addEventListener('click', onPick);
    return () => {
      root.removeEventListener('pointerdown', onDown);
      root.removeEventListener('keydown', onKey);
      el.removeEventListener('click', onPick);
    };
  });
  return ref;
}
