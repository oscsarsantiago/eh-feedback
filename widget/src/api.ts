// Talks to the server: create the ticket, then upload the screenshot to the one-time link it returns.
// Hosted: the Worker, no cookies. WordPress mode: the site's own REST routes, with the login cookie + REST nonce.
import type { TicketPayload } from './payload';

export type Upload = { url: string; method: 'PUT' | 'POST'; headers: Record<string, string>; expires_at: string };
// `follow: 'email'` (WordPress, guests): the server emailed a way to follow the ticket. Absent elsewhere.
// `recording_upload` (WordPress, W4b): where to send the screen recording, when one was announced.
// `view` (WordPress, logged in, 0.11.1): link that opens the ticket on the board. Kept only if it is on the page's own site.
export type CreatedTicket = { ref: string; number: number; upload: Upload | null; follow?: 'email'; recording_upload?: Upload; view?: string };

export class ApiError extends Error {
  readonly status: number;
  readonly code: string;
  constructor(status: number, code: string) {
    super(`${status} ${code}`);
    this.status = status;
    this.code = code;
  }
}

type Fetch = typeof fetch;

/** How requests are sent. Hosted: no cookies at all. WordPress: same-site cookie + nonce header. */
export type Transport = { credentials: RequestCredentials; headers: Record<string, string> };
export const HOSTED: Transport = { credentials: 'omit', headers: {} };

export async function createTicket(api: string, project: string, payload: TicketPayload, doFetch: Fetch = fetch): Promise<CreatedTicket> {
  return createTicketAt(`${api}/v1/projects/${project}/tickets`, payload, HOSTED, doFetch);
}

export async function createTicketAt(url: string, payload: TicketPayload, t: Transport, doFetch: Fetch = fetch): Promise<CreatedTicket> {
  let res: Response;
  try {
    res = await doFetch(url, {
      method: 'POST',
      headers: { ...t.headers, 'Content-Type': 'application/json' },
      body: JSON.stringify(payload),
      credentials: t.credentials,
      referrerPolicy: 'no-referrer',
    });
  } catch {
    throw new ApiError(0, 'network');
  }
  if (!res.ok) throw new ApiError(res.status, await errorCode(res));
  const data = (await res.json().catch(() => null)) as Partial<CreatedTicket> | null;
  if (!data || typeof data.ref !== 'string') throw new ApiError(res.status, 'bad_response');
  const ticket: CreatedTicket = { ref: data.ref, number: Number(data.number) || 0, upload: data.upload ?? null };
  if (data.follow === 'email') ticket.follow = 'email';
  if (data.recording_upload && typeof data.recording_upload.url === 'string') ticket.recording_upload = data.recording_upload;
  if (typeof data.view === 'string') ticket.view = data.view;
  return ticket;
}

// The Worker answers { error: code }, WordPress { code, message, data }. Either works.
export async function errorCode(res: Response): Promise<string> {
  try {
    const body = (await res.json()) as { error?: unknown; code?: unknown };
    if (typeof body.error === 'string') return body.error;
    return typeof body.code === 'string' ? body.code : 'unknown';
  } catch {
    return 'unknown';
  }
}

// Only upload to the server we were told to use (never to an address from anywhere else).
export function isSafeUploadUrl(url: string, api: string): boolean {
  try {
    return new URL(url).origin === new URL(api).origin;
  } catch {
    return false;
  }
}

export async function uploadScreenshot(upload: Upload, api: string, blob: Blob, doFetch: Fetch = fetch, t: Transport = HOSTED): Promise<void> {
  if (!isSafeUploadUrl(upload.url, api)) throw new ApiError(0, 'bad_upload_url');
  let res: Response;
  try {
    res = await doFetch(upload.url, {
      method: upload.method === 'POST' ? 'POST' : 'PUT',
      headers: { ...t.headers, 'Content-Type': upload.headers['Content-Type'] ?? blob.type },
      body: blob,
      credentials: t.credentials,
      referrerPolicy: 'no-referrer',
    });
  } catch {
    throw new ApiError(0, 'network');
  }
  if (!res.ok) throw new ApiError(res.status, await errorCode(res));
}

// Plain-language message for the visitor. Never shows codes or technical words.
export function friendlyError(e: unknown): string {
  const status = e instanceof ApiError ? e.status : 0;
  const code = e instanceof ApiError ? e.code : 'network';
  if (code === 'network') return "We couldn't reach the feedback service. Please check your internet connection and try again.";
  if (status === 429) return "You've sent a few messages in a short time. Please wait a few minutes and try again.";
  if (code === 'turnstile_failed') return "We couldn't confirm you're a real person. Please try again.";
  if (code === 'too_fast') return 'That was very quick! Please wait a few seconds, then press Send again.';
  if (code === 'form_expired') return 'This form was open for a long time. Please press Send again.';
  if (code === 'spam_suspected') return 'Your message looked automatic to us, so it was not sent. Please reload the page and try again.';
  if (code === 'login_required') return 'Please log in to leave feedback on this website.';
  if (code === 'rest_cookie_invalid_nonce') return 'Your login has expired. Please reload the page and try again.';
  if (code === 'no_project_access') return "Your account can't send feedback on this website. Please ask the site owner.";
  if (code === 'unknown_project' || code === 'origin_not_allowed') return "Feedback isn't switched on for this website yet. Please let the site owner know.";
  if (code === 'invalid_guest.email' || code === 'invalid_guest') return 'That email address does not look right. Please check it and try again.';
  if (code === 'too_large') return 'That message is too long to send. Please shorten it and try again.';
  return 'Something went wrong on our side and your feedback was not sent. Please try again in a moment.';
}
