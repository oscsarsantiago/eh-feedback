// 0.13.0: attachments. Pictures in rich text are only ever an attachment ID (never a web address)
// and are shown only from the plugin's protected route, only when they are files of the same text.
// Uploads go to this site only, with the nonce, and wrong types / sizes are refused before sending.
import { render, screen } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import * as wpApi from '../src/api-wp';
import { setWpConfig } from '../src/config-wp';
import { blocksToDom, domToBlocks, imageIds, parseInline, plainText, toMarkdown } from '../src/richtext';
import type { Attachment } from '../src/types';
import { ROOT, T1, fakeFetch, refuse, useConfig } from './wp-fixtures';

// The screens import '../api'; here it is the WordPress one (as in the plugin build).
vi.mock('../src/api', async () => await import('../src/api-wp'));

const { RichText } = await import('../src/components/RichText');
const { AttachmentList, formatSize } = await import('../src/components/Attachments');

const A1 = 'aaaaaaaa-1111-4111-8111-111111111111';
const A2 = 'aaaaaaaa-2222-4222-8222-222222222222';
const pic = (id: string, name = 'shot.png'): Attachment => ({ id, name, type: 'image/png', size: 2048, image: true, uploader_id: '5' });
const pdf: Attachment = { id: A2, name: 'brief <b>.pdf', type: 'application/pdf', size: 3 * 1024 * 1024, image: false, uploader_id: '9' };

beforeEach(() => useConfig());
afterEach(() => {
  vi.unstubAllGlobals();
  setWpConfig(null);
});

describe('pictures in the stored text', () => {
  it('reads and writes ![name](eh-att:<id>) and nothing else as a picture', () => {
    expect(parseInline(`a ![my shot](eh-att:${A1}) b`)).toEqual([
      { t: 'text', v: 'a ' },
      { t: 'img', id: A1, alt: 'my shot' },
      { t: 'text', v: ' b' },
    ]);
    // A web address, a data: address or a broken ID is never a picture.
    for (const bad of ['![x](https://evil.test/a.png)', '![x](data:image/png;base64,AAAA)', '![x](eh-att:../../etc)', '![x](eh-att:AAAAAAAA-1111-4111-8111-111111111111)']) {
      expect(parseInline(bad).some((n) => n.t === 'img')).toBe(false);
    }
    expect(imageIds(`![a](eh-att:${A1}) and ![b](eh-att:${A1})`, 'md')).toEqual([A1]);
    expect(imageIds(`![a](eh-att:${A1})`, 'text')).toEqual([]);
    expect(plainText(`see ![shot.png](eh-att:${A1})`, 'md')).toBe('see [shot.png]');
  });

  it('survives the editor: only the attachment ID counts, never the address', () => {
    const box = document.createElement('div');
    box.appendChild(blocksToDom(document, [{ t: 'p', c: [{ t: 'text', v: 'Look ' }, { t: 'img', id: A1, alt: 'x]y' }] }], () => 'https://site.test/pic'));
    const img = box.querySelector('img') as HTMLImageElement;
    expect(img.getAttribute('data-eh-att')).toBe(A1);
    expect(toMarkdown(domToBlocks(box))).toBe(`Look ![x\\]y](eh-att:${A1})`);

    // A picture someone smuggled in without our ID (or with a bad one) is dropped.
    const other = document.createElement('div');
    const line = document.createElement('div');
    line.append('hi');
    const tracker = document.createElement('img');
    tracker.setAttribute('src', 'https://evil.test/track.gif');
    const fake = document.createElement('img');
    fake.setAttribute('data-eh-att', 'nope');
    line.append(tracker, fake);
    other.append(line);
    expect(toMarkdown(domToBlocks(other))).toBe('hi');
  });

  it('a line with only a picture is kept', () => {
    const box = document.createElement('div');
    box.appendChild(blocksToDom(document, [{ t: 'p', c: [{ t: 'img', id: A1, alt: 'a' }] }]));
    expect(toMarkdown(domToBlocks(box))).toBe(`![a](eh-att:${A1})`);
  });
});

describe('showing pictures and files', () => {
  it('shows a picture only when it is one of the text’s own files, from the protected route', () => {
    const { container } = render(<RichText body={`one ![a](eh-att:${A1}) two ![b](eh-att:${A2})`} format="md" files={{ ticketId: T1, list: [pic(A1)] }} />);
    const imgs = container.querySelectorAll('img');
    expect(imgs).toHaveLength(1);
    const src = new URL(imgs[0]?.getAttribute('src') ?? '');
    expect(src.origin).toBe(window.location.origin);
    expect(src.pathname.endsWith(`/tickets/${T1}/attachments/${A1}`)).toBe(true);
    expect(src.searchParams.get('_wpnonce')).toBe('nonce123');
    expect(container.textContent).toContain('[picture not available]'); // A2 is not a file of this text
  });

  it('a click on a picture (in the text or in the list) shows it full size, with Close', async () => {
    render(<RichText body={`![a](eh-att:${A1})`} format="md" files={{ ticketId: T1, list: [pic(A1)] }} />);
    screen.getByRole('button', { name: 'shot.png: show full size' }).click();
    const dialog = await screen.findByRole('dialog', { name: 'shot.png, full size' });
    expect(dialog.querySelector('img')?.getAttribute('src')).toContain(`/attachments/${A1}`);
    expect(screen.getByRole('link', { name: 'Open in new tab' }).getAttribute('target')).toBe('_blank');
    screen.getByRole('button', { name: 'Close' }).click();
    await vi.waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    const list = render(<AttachmentList ticketId={T1} files={[pic(A2, 'b.png')]} />);
    (list.container.querySelector('button.att-thumb') as HTMLButtonElement).click();
    expect(await screen.findByRole('dialog', { name: 'b.png, full size' })).toBeTruthy();
  });

  it('lists files not shown in the text, names as plain text, with a download link', () => {
    const { container } = render(<AttachmentList ticketId={T1} files={[pic(A1), pdf]} body={`![a](eh-att:${A1})`} format="md" />);
    expect(container.querySelectorAll('li')).toHaveLength(1); // the picture is already in the text
    expect(screen.getByText('brief <b>.pdf')).toBeTruthy();
    expect(container.querySelector('b')).toBeNull();
    const link = screen.getByRole('link', { name: 'Download' });
    const href = new URL(link.getAttribute('href') ?? '');
    expect(href.searchParams.get('download')).toBe('1');
    expect(href.pathname.endsWith(`/attachments/${A2}`)).toBe(true);
    expect(screen.queryByRole('button', { name: /Remove/ })).toBeNull(); // no right to remove
  });

  it('formats sizes', () => {
    expect(formatSize(120)).toBe('120 bytes');
    expect(formatSize(2048)).toBe('2 KB');
    expect(formatSize(3 * 1024 * 1024)).toBe('3.0 MB');
  });
});

describe('uploading', () => {
  it('sends the bytes to this site with the nonce and the real type', async () => {
    const { fn, calls } = fakeFetch({ [`POST tickets/${T1}/attachments`]: () => new Response(JSON.stringify(pic(A1)), { status: 201 }) });
    vi.stubGlobal('fetch', fn);
    const att = await wpApi.uploadAttachment(T1, new File(['x'], 'notes.TXT', { type: '' }));
    expect(att.id).toBe(A1);
    expect(calls[0]?.headers).toEqual({ 'X-WP-Nonce': 'nonce123', 'Content-Type': 'text/plain' });
    expect(String(fn.mock.calls[0]?.[0])).toBe(`${ROOT}tickets/${T1}/attachments?name=notes.TXT`);
  });

  it('refuses other types, empty and too large files before sending', async () => {
    const { fn } = fakeFetch({});
    vi.stubGlobal('fetch', fn);
    await expect(wpApi.uploadAttachment(T1, new File(['<svg/>'], 'a.svg', { type: 'image/svg+xml' }))).rejects.toThrow('cannot be attached');
    await expect(wpApi.uploadAttachment(T1, new File(['MZ'], 'a.exe', { type: 'application/x-msdownload' }))).rejects.toThrow('cannot be attached');
    await expect(wpApi.uploadAttachment(T1, new File([], 'a.png', { type: 'image/png' }))).rejects.toThrow('empty');
    const big = new File(['x'], 'big.pdf', { type: 'application/pdf' });
    Object.defineProperty(big, 'size', { value: 6 * 1024 * 1024 });
    await expect(wpApi.uploadAttachment(T1, big)).rejects.toThrow('too large');
    expect(fn).not.toHaveBeenCalled();
  });

  it('shows our own words for the server’s refusals', async () => {
    const { fn } = fakeFetch({ [`POST tickets/${T1}/attachments`]: () => refuse(415, 'file_type_not_allowed') });
    vi.stubGlobal('fetch', fn);
    await expect(wpApi.uploadAttachment(T1, new File(['x'], 'a.png', { type: 'image/png' }))).rejects.toThrow('That kind of file cannot be attached');
  });

  it('sends the file IDs with a comment only when there are some', async () => {
    const { fn, calls } = fakeFetch({ [`POST tickets/${T1}/comments/add`]: { id: 'c1' } });
    vi.stubGlobal('fetch', fn);
    await wpApi.postComment(null as never, T1, 'hi', 'client', [], 'md');
    await wpApi.postComment(null as never, T1, '', 'client', [], 'md', [A1]);
    expect(calls[0]?.body).toEqual({ body: 'hi', visibility: 'client', mentions: [], format: 'md' });
    expect(calls[1]?.body).toEqual({ body: '', visibility: 'client', mentions: [], format: 'md', attachments: [A1] });
  });

  it('a file address is only ever this site', () => {
    setWpConfig({ root: 'https://evil.example/wp-json/eh-feedback/v1/', nonce: 'n', ajax: '' } as never);
    expect(wpApi.attachmentUrl(T1, A1)).toBe('');
  });
});
