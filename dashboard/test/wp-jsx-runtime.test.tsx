// The WordPress build's JSX helpers (W6): they must build the same elements as React's own runtime.
import { render } from '@testing-library/react';
import { createRef } from 'react';
import { describe, expect, it, vi } from 'vitest';
import { Fragment, jsx, jsxs } from '../src/wp-jsx-runtime';

describe('WordPress build JSX helpers', () => {
  it('builds elements, fixed and dynamic children, keys, fragments and refs like React', () => {
    const errors = vi.spyOn(console, 'error').mockImplementation(() => {});
    const ref = createRef<HTMLButtonElement>();
    const items = ['a', 'b'].map((x) => jsx('li', { children: x }, x));
    const tree = jsxs(Fragment, {
      children: [
        jsxs('p', { className: 'p', children: ['Hello ', jsx('b', { children: 'world' })] }),
        jsx('ul', { children: items }),
        jsx('button', { ref, type: 'button', children: 'Go' }),
        jsx('span', {}),
      ],
    });
    const { container } = render(tree);
    expect(Array.from(container.children, (el) => el.tagName)).toEqual(['P', 'UL', 'BUTTON', 'SPAN']);
    expect(container.querySelector('p.p')?.textContent).toBe('Hello world');
    expect(container.querySelector('p > b')?.textContent).toBe('world');
    expect(Array.from(container.querySelectorAll('ul > li'), (li) => li.textContent)).toEqual(['a', 'b']);
    expect(container.querySelector('button')?.getAttribute('type')).toBe('button');
    expect(ref.current?.textContent).toBe('Go');
    expect(jsx('li', { children: 'x' }, 'k').key).toBe('k');
    // No "each child in a list should have a unique key" warning for fixed children.
    expect(errors).not.toHaveBeenCalled();
    errors.mockRestore();
  });
});
