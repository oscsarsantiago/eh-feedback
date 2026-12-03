import { beforeEach, describe, expect, it } from 'vitest';
import { anchorPin, buildSelector, cssEscape, elementAt, isStableId } from '../src/selector';

beforeEach(() => {
  document.body.innerHTML = '';
});

describe('buildSelector', () => {
  it('uses a stable unique id', () => {
    document.body.innerHTML = '<main><div id="hero"><p>a</p><p id="x">b</p></div></main>';
    expect(buildSelector(document.getElementById('x')!)).toBe('#x');
  });

  it('builds a path from the nearest stable id, numbering same-tag siblings', () => {
    document.body.innerHTML = '<div id="hero"><p>a</p><p>b</p></div>';
    const second = document.querySelectorAll('p')[1]!;
    const sel = buildSelector(second);
    expect(sel).toBe('#hero > p:nth-of-type(2)');
    expect(document.querySelector(sel)).toBe(second);
  });

  it('ignores generated ids and falls back to a path from body', () => {
    document.body.innerHTML = '<div id=":r1:"><span>hi</span></div><div id="ember12345"></div>';
    const span = document.querySelector('span')!;
    const sel = buildSelector(span);
    expect(sel).toBe('body > div:nth-of-type(1) > span');
    expect(document.querySelector(sel)).toBe(span);
  });

  it('does not trust an id that appears twice', () => {
    document.body.innerHTML = '<p id="dup">a</p><p id="dup">b</p>';
    const second = document.querySelectorAll('p')[1]!;
    expect(document.querySelector(buildSelector(second))).toBe(second);
  });

  it('escapes odd characters in ids', () => {
    document.body.innerHTML = '<div id="a.b"><i>x</i></div>';
    const i = document.querySelector('i')!;
    expect(document.querySelector(buildSelector(i))).toBe(i);
  });

  it('keeps very deep paths under the limit', () => {
    let html = '<b>x</b>';
    for (let i = 0; i < 400; i++) html = `<div>${html}</div><div></div>`;
    document.body.innerHTML = html;
    expect(buildSelector(document.querySelector('b')!).length).toBeLessThanOrEqual(2000);
  });
});

describe('cssEscape / isStableId', () => {
  it('escapes punctuation', () => {
    expect(cssEscape('a.b')).toContain('\\.');
  });
  it('rejects ids that change per page load', () => {
    expect(isStableId('hero')).toBe(true);
    expect(isStableId(':r1:')).toBe(false);
    expect(isStableId('item-123456')).toBe(false);
    expect(isStableId('ember99')).toBe(false);
  });
});

describe('anchorPin', () => {
  it('stores the click position inside the element and in the viewport', () => {
    document.body.innerHTML = '<p id="t">hello</p>';
    const el = document.getElementById('t')!;
    el.getBoundingClientRect = () => ({ left: 100, top: 200, width: 50, height: 20, right: 150, bottom: 220, x: 100, y: 200, toJSON: () => ({}) });
    expect(anchorPin(el, 112.34, 205.06)).toEqual({
      element_selector: '#t',
      element_offset_x: 12.3,
      element_offset_y: 5.1,
      pin_x: 112.3,
      pin_y: 205.1,
    });
  });
  it('still works with no element', () => {
    expect(anchorPin(null, 10, 20)).toEqual({ element_selector: null, element_offset_x: null, element_offset_y: null, pin_x: 10, pin_y: 20 });
  });
});

describe('elementAt', () => {
  it('skips our own widget', () => {
    document.body.innerHTML = '<div id="page"></div><div id="widget"><b></b></div>';
    const widget = document.getElementById('widget')!;
    const page = document.getElementById('page')!;
    document.elementsFromPoint = () => [widget.firstElementChild!, widget, page, document.body];
    expect(elementAt(document, 1, 1, widget)).toBe(page);
  });
});
