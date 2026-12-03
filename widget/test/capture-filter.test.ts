import { beforeEach, describe, expect, it, vi } from 'vitest';
import { foldBelowScreen, keepInCopy } from '../src/capture';

beforeEach(() => {
  document.body.innerHTML = '';
});

describe('which parts of the page go into the screenshot copy', () => {
  it('skips our own widget, scripts and hidden parts', () => {
    document.body.innerHTML = `
      <div id="host"></div>
      <script>1</script><noscript>x</noscript>
      <div id="menu" style="display:none"><img src="a.png"></div>
      <p id="text">Hello</p>
      <span id="ghost" style="visibility:hidden">still takes space</span>`;
    const host = document.getElementById('host')!;
    const $ = (s: string) => document.querySelector(s)!;
    expect(keepInCopy(host, host)).toBe(false);
    expect(keepInCopy($('script'), host)).toBe(false);
    expect(keepInCopy($('noscript'), host)).toBe(false);
    expect(keepInCopy($('#menu'), host)).toBe(false);
    expect(keepInCopy($('#text'), host)).toBe(true);
    expect(keepInCopy($('#text').firstChild!, host)).toBe(true); // text
    // Invisible but still takes up room: removing it would shift the page in the picture.
    expect(keepInCopy($('#ghost'), host)).toBe(true);
  });

  it('keeps a hidden block that holds icons drawn elsewhere', () => {
    document.body.innerHTML = `
      <div id="host"></div>
      <div id="sprite" style="display:none"><svg><symbol id="i"><path d="M0 0"/></symbol></svg></div>
      <svg id="svgsprite" style="display:none"><symbol id="j"></symbol></svg>`;
    const host = document.getElementById('host')!;
    expect(keepInCopy(document.getElementById('sprite')!, host)).toBe(true);
    expect(keepInCopy(document.getElementById('svgsprite')!, host)).toBe(true);
  });
});

describe('parts below the visible screen', () => {
  // jsdom has no layout: each element gets its position from a data-top attribute.
  const rectsFrom = () =>
    vi.spyOn(Element.prototype, 'getBoundingClientRect').mockImplementation(function (this: Element) {
      const top = Number(this.getAttribute('data-top') ?? 0);
      return { top, bottom: top + 100, left: 0, right: 300, width: 300, height: 100, x: 0, y: top, toJSON: () => ({}) } as DOMRect;
    });

  it('folds whole blocks below the screen, keeps their size, and skips their contents', () => {
    const spy = rectsFrom();
    document.body.innerHTML = `
      <div id="host"></div>
      <main data-top="0"><p id="seen" data-top="10">on screen</p>
        <section id="low" data-top="900"><img id="pic" src="a.png" data-top="950"></section>
      </main>
      <span id="inline" data-top="900">inline text</span>
      <div id="wrap" data-top="900"><div data-eh-pin="f,0,0,10,10" data-top="5">fixed bar</div></div>`;
    const host = document.getElementById('host')!;
    const undo = foldBelowScreen(host, 600);
    const $ = (s: string) => document.querySelector(s)!;

    expect($('#low').getAttribute('data-eh-fold')).toBe('300,100');
    expect($('#seen').hasAttribute('data-eh-fold')).toBe(false);
    expect($('main').hasAttribute('data-eh-fold')).toBe(false);
    expect($('#inline').hasAttribute('data-eh-fold')).toBe(false); // inline: no fixed size to keep
    expect($('#wrap').hasAttribute('data-eh-fold')).toBe(false); // holds a fixed/sticky element shown on screen
    // The folded block is copied (it keeps its room), its contents are not.
    expect(keepInCopy($('#low'), host)).toBe(true);
    expect(keepInCopy($('#pic'), host)).toBe(false);
    expect(keepInCopy($('#seen'), host)).toBe(true);

    undo();
    expect(document.querySelector('[data-eh-fold]')).toBeNull();
    spy.mockRestore();
  });
});
