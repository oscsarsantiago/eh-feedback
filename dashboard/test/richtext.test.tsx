// 0.9.0: rich text for ticket texts and comments. Stored as a tiny Markdown subset, shown only
// through React elements. These tests are about stored XSS: nothing from a stored text may ever
// become live HTML, a script, an event handler or a javascript: link.
import { render } from '@testing-library/react';
import { describe, expect, it } from 'vitest';
import { RichText } from '../src/components/RichText';
import { ticketTitle } from '../src/format';
import { blocksToDom, domToBlocks, parseInline, parseMarkdown, plainText, safeLink, toBlocks, toMarkdown } from '../src/richtext';

const PAYLOADS = [
  '<script>alert(1)</script>',
  '<img src=x onerror=alert(1)>',
  '<svg onload=alert(1)>',
  '<a href="javascript:alert(1)">x</a>',
  '[click](javascript:alert(1))',
  '[click](JaVaScRiPt:alert(1))',
  '[click](java\tscript:alert(1))',
  '[click](data:text/html,<script>alert(1)</script>)',
  '[click](vbscript:msgbox(1))',
  '[click](//evil.test/x)',
  '[click](/relative)',
  '**<b onmouseover=alert(1)>bold</b>**',
  '`<script>alert(1)</script>`',
  '_<iframe src=javascript:alert(1)>_',
];

function show(body: string, format: 'text' | 'md' = 'md') {
  return render(<RichText body={body} format={format} />).container;
}

describe('safe links', () => {
  it('only http, https and mailto addresses', () => {
    expect(safeLink('https://example.com/a?b=1')).toBe('https://example.com/a?b=1');
    expect(safeLink('http://example.com')).toBe('http://example.com/');
    expect(safeLink('mailto:pat@example.com')).toBe('mailto:pat@example.com');
    for (const bad of ['javascript:alert(1)', ' JAVASCRIPT:alert(1)', 'java\nscript:alert(1)', 'data:text/html,x', 'vbscript:x', 'file:///etc/passwd', '//evil.test', '/x', 'x', '', 'https://', 'https://a b.test']) {
      expect(safeLink(bad), bad).toBeNull();
    }
  });
});

describe('showing rich text', () => {
  it.each(PAYLOADS)('never turns %s into live HTML', (payload) => {
    const c = show(`${payload}\n- ${payload}\n1. ${payload}`);
    expect(c.querySelector('script, img, svg, iframe, object, embed, b[onmouseover]')).toBeNull();
    for (const el of Array.from(c.querySelectorAll('*'))) {
      for (const attr of Array.from(el.attributes)) {
        expect(attr.name.startsWith('on'), `${el.tagName} ${attr.name}`).toBe(false);
      }
    }
    for (const a of Array.from(c.querySelectorAll('a'))) {
      expect(a.getAttribute('href')).toMatch(/^(https?|mailto):/);
    }
  });

  it('shows the words of a refused link without the link', () => {
    const c = show('[click me](javascript:alert(1))');
    expect(c.querySelector('a')).toBeNull();
    expect(c.textContent).toContain('click me');
  });

  it('shows bold, italic, code, lists and safe links, with rel="noopener noreferrer nofollow"', () => {
    const c = show('Hello **bold** and _it_ and `code`\n- one\n- two\n1. first\n[site](https://example.com)');
    expect(c.querySelector('strong')?.textContent).toBe('bold');
    expect(c.querySelector('em')?.textContent).toBe('it');
    expect(c.querySelector('code')?.textContent).toBe('code');
    expect(c.querySelectorAll('ul li')).toHaveLength(2);
    expect(c.querySelectorAll('ol li')).toHaveLength(1);
    const a = c.querySelector('a')!;
    expect(a.getAttribute('href')).toBe('https://example.com/');
    expect(a.getAttribute('rel')).toBe('noopener noreferrer nofollow');
    expect(a.getAttribute('target')).toBe('_blank');
  });

  it('old plain-text tickets and comments stay exactly as typed', () => {
    const old = 'Price is 5 * 3 = **15**? see _this_ [x](https://e.test)\n- not a list\n<b>hi</b>';
    const c = show(old, 'text');
    expect(c.querySelector('strong, em, a, ul, code, b')).toBeNull();
    expect(c.textContent).toBe(old);
    expect(plainText(old, 'text')).toBe(old);
  });

  it('highlights only real @mentions, as text', () => {
    const c = render(<RichText body={'**hi** @Sam Smith and @Nobody'} format="md" mentioned={['Sam Smith']} />).container;
    expect(Array.from(c.querySelectorAll('.mention'), (m) => m.textContent)).toEqual(['@Sam Smith']);
  });
});

describe('the format', () => {
  it('reads unmatched markers as plain words', () => {
    expect(parseInline('a ** b _ c ` d [e')).toEqual([{ t: 'text', v: 'a ** b _ c ` d [e' }]);
    expect(parseInline('**a _b** c_')).toEqual([{ t: 'b', c: [{ t: 'text', v: 'a _b' }] }, { t: 'text', v: ' c_' }]);
  });

  it('keeps balanced parentheses in link addresses', () => {
    const [link] = parseInline('[Foo](https://en.wikipedia.org/wiki/Foo_(bar))');
    expect(link).toEqual({ t: 'link', href: 'https://en.wikipedia.org/wiki/Foo_(bar)', c: [{ t: 'text', v: 'Foo' }] });
    expect(parseInline('see [x](https://e.test/a_(b)_c) now').map((n) => n.t)).toEqual(['text', 'link', 'text']);
    // Unbalanced: the link ends at the first lone ")", the rest stays words.
    expect(parseInline('[x](https://e.test/a)b)')).toEqual([{ t: 'link', href: 'https://e.test/a', c: [{ t: 'text', v: 'x' }] }, { t: 'text', v: 'b)' }]);
    // Written and read back the same way.
    const md = toMarkdown([{ t: 'p', c: [link!] }]);
    expect(parseInline(md)).toEqual([link]);
  });

  it('is fast on hostile input (no runaway matching)', () => {
    const started = Date.now();
    parseMarkdown(`[a](${'('.repeat(1000)}${'x'.repeat(900)}`.repeat(10));
    parseMarkdown(`[a](${'(b)'.repeat(600)}`.repeat(10));
    parseMarkdown('**_['.repeat(20_000));
    parseMarkdown('*'.repeat(40_000));
    parseMarkdown(`[${'a'.repeat(30_000)}`);
    expect(Date.now() - started).toBeLessThan(2000);
  });

  it('writes what it reads (round trip), escaping characters that would mean something', () => {
    const blocks = toBlocks('Total: 5 * 3_000 = `x` [y] \\ end\n- 1. not a number\n2) list\n\n**b** _i_', 'md');
    const md = toMarkdown(blocks);
    expect(toMarkdown(parseMarkdown(md))).toBe(md);
    const literal = toMarkdown(toBlocks('5 * 3_000 [a](b) `c`\n- dash\n1. one', 'text'));
    expect(plainText(literal, 'md')).toBe('5 * 3_000 [a](b) `c`\n- dash\n1. one');
    expect(parseMarkdown(literal).every((b) => b.t === 'p')).toBe(true);
  });

  it('highlight (==words==) reads, shows and writes back; a lone "=" stays as typed', () => {
    expect(parseInline('a ==hi== b')).toEqual([{ t: 'text', v: 'a ' }, { t: 'mark', c: [{ t: 'text', v: 'hi' }] }, { t: 'text', v: ' b' }]);
    expect(show('==**both**==').querySelector('mark > strong')?.textContent).toBe('both');
    expect(toMarkdown(parseMarkdown('x = 1 and ==y=='))).toBe('x = 1 and ==y==');
    // Words that hold "==" or touch a highlight are escaped, so they never turn into one by accident.
    const tricky = toMarkdown([{ t: 'p', c: [{ t: 'text', v: 'a==b x=' }, { t: 'mark', c: [{ t: 'text', v: '=y' }] }] }]);
    expect(toMarkdown(parseMarkdown(tricky))).toBe(tricky);
    expect(plainText(tricky, 'md')).toBe('a==b x==y');
    expect(show('==<script>alert(1)</script>==').querySelector('script')).toBeNull();
  });

  it('cards and titles show the words, not the markers', () => {
    expect(ticketTitle({ title: '', body: '**Checkout** is _broken_\nmore', body_format: 'md' })).toBe('Checkout is broken');
    expect(ticketTitle({ title: '', body: '**Checkout**', body_format: 'text' })).toBe('**Checkout**');
  });
});

describe('the editor content (what a browser puts in the box)', () => {
  const read = (html: string) => {
    // Test input only: a browser's contenteditable produces markup like this. Parsed into an inert
    // document (nothing runs, nothing loads). The board itself never builds the box from HTML.
    const box = new DOMParser().parseFromString(`<div>${html}</div>`, 'text/html').body.firstElementChild!;
    return toMarkdown(domToBlocks(box));
  };

  it('keeps only bold, italic, code, lists, lines and safe links', () => {
    expect(read('Hi <b>there</b><div><i>new</i> line</div><div><br></div><div>end</div>')).toBe('Hi **there**\n_new_ line\n\nend');
    expect(read('<ul><li>a</li><li><strong>b</strong></li></ul><ol><li>c</li></ol>')).toBe('- a\n- **b**\n1. c');
    expect(read('<a href="https://e.test/x">site</a> <a href="javascript:alert(1)">bad</a>')).toBe('[site](https://e.test/x) bad');
    expect(read('<code>x*y</code> <span style="font-weight:700">heavy</span>')).toBe('`x*y` **heavy**');
    expect(read('<mark>hi</mark> <span style="background-color: yellow">bg</span> <span style="background-color: transparent">no</span>')).toBe('==hi== ==bg== no');
  });

  it('drops scripts, images, frames, handlers and styles', () => {
    const md = read('<img src=x onerror="alert(1)">ok<script>alert(2)</script><iframe src="javascript:alert(3)"></iframe><p onclick="alert(4)" style="color:red">para</p><svg><a href="javascript:alert(5)">s</a></svg>');
    expect(md).toBe('ok\npara');
  });

  it('nested bold stays simple and readable', () => {
    expect(read('<b>a<b>b</b>c</b>')).toBe('**abc**');
    expect(read('<b><i>both</i></b>')).toBe('**_both_**');
    expect(toMarkdown(parseMarkdown('**_both_**'))).toBe('**_both_**');
  });

  it('fills the box element by element, and reads back the same text', () => {
    const md = 'Hello **bold** _it_ ==hl== `code` [l](https://e.test/)\n\n- a\n- b\n1. c';
    const box = document.createElement('div');
    box.appendChild(blocksToDom(document, parseMarkdown(md)));
    expect(box.querySelector('script, img')).toBeNull();
    expect(toMarkdown(domToBlocks(box))).toBe(md);
    // A stored javascript: link (only possible if written by hand) never reaches the box as a link.
    const evil = document.createElement('div');
    evil.appendChild(blocksToDom(document, [{ t: 'p', c: [{ t: 'link', href: 'javascript:alert(1)', c: [{ t: 'text', v: 'x' }] }] }]));
    expect(evil.querySelector('a')).toBeNull();
  });
});
