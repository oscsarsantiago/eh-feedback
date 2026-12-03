import { describe, expect, it } from 'vitest';
import { ApiError, createTicket, friendlyError, isSafeUploadUrl, uploadScreenshot } from '../src/api';
import type { TicketPayload } from '../src/payload';

const json = (status: number, body: unknown) => new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });
const payload = { type: 'general' } as unknown as TicketPayload;

describe('createTicket', () => {
  it('posts JSON to the project route without cookies', async () => {
    let seen: { url: string; init: RequestInit } | undefined;
    const f = (async (url: string, init: RequestInit) => {
      seen = { url, init };
      return json(201, { ref: 'ACME-7', number: 7, upload: null });
    }) as unknown as typeof fetch;
    const out = await createTicket('https://api.test', 'pk_x', payload, f);
    expect(out).toEqual({ ref: 'ACME-7', number: 7, upload: null });
    expect(seen!.url).toBe('https://api.test/v1/projects/pk_x/tickets');
    expect(seen!.init).toMatchObject({ method: 'POST', credentials: 'omit' });
    expect((seen!.init.headers as Record<string, string>)['Content-Type']).toBe('application/json');
  });
  it('turns Worker error codes into ApiError', async () => {
    const f = (async () => json(403, { error: 'turnstile_failed' })) as unknown as typeof fetch;
    await expect(createTicket('https://api.test', 'pk_x', payload, f)).rejects.toMatchObject({ status: 403, code: 'turnstile_failed' });
  });
  it('treats a dropped connection as a network error', async () => {
    const f = (async () => {
      throw new TypeError('Failed to fetch');
    }) as unknown as typeof fetch;
    await expect(createTicket('https://api.test', 'pk_x', payload, f)).rejects.toMatchObject({ status: 0, code: 'network' });
  });
});

describe('uploadScreenshot', () => {
  const upload = { url: 'https://api.test/v1/uploads/tok', method: 'PUT' as const, headers: { 'Content-Type': 'image/webp' }, expires_at: '' };
  it('PUTs the file with the type the Worker asked for', async () => {
    let seen: { url: string; init: RequestInit } | undefined;
    const f = (async (url: string, init: RequestInit) => {
      seen = { url, init };
      return new Response(null, { status: 204 });
    }) as unknown as typeof fetch;
    await uploadScreenshot(upload, 'https://api.test', new Blob(['x'], { type: 'image/webp' }), f);
    expect(seen!.init).toMatchObject({ method: 'PUT', credentials: 'omit' });
    expect((seen!.init.headers as Record<string, string>)['Content-Type']).toBe('image/webp');
  });
  it('refuses an upload address on another site', async () => {
    expect(isSafeUploadUrl('https://evil.test/x', 'https://api.test')).toBe(false);
    await expect(uploadScreenshot({ ...upload, url: 'https://evil.test/x' }, 'https://api.test', new Blob(['x']))).rejects.toBeInstanceOf(ApiError);
  });
});

describe('friendlyError', () => {
  it('never shows codes to the visitor', () => {
    const errors = [new ApiError(0, 'network'), new ApiError(429, 'rate_limited'), new ApiError(403, 'turnstile_failed'), new ApiError(403, 'origin_not_allowed'), new ApiError(400, 'invalid_guest.email'), new ApiError(500, 'x'), new Error('x')];
    for (const e of errors) {
      const msg = friendlyError(e);
      expect(msg.length).toBeGreaterThan(20);
      expect(msg).not.toMatch(/[a-z]+_[a-z]+|\b\d{3}\b|undefined/);
    }
  });
  it('picks a helpful message per situation', () => {
    expect(friendlyError(new ApiError(429, 'rate_limited'))).toMatch(/wait/i);
    expect(friendlyError(new ApiError(0, 'network'))).toMatch(/connection/i);
    expect(friendlyError(new ApiError(403, 'origin_not_allowed'))).toMatch(/site owner/i);
  });
});
