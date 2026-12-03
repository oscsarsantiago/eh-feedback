// Turns the kept events into the file that is uploaded: {"v":1,"events":[...]} compressed with gzip
// by the browser itself. Too big = no recording at all (the ticket keeps just its screenshot).
// The plugin checks the same limits and shape again (Eh_Feedback_Recordings::check()).
import { EventType, type RecEvent } from './rolling';

/** Largest file sent (compressed). */
export const MAX_GZIP_BYTES = 2 * 1024 * 1024;
/** Largest recording before compression (the server refuses bigger ones: gzip bomb guard). */
export const MAX_JSON_BYTES = 10 * 1024 * 1024;
export const RECORDING_TYPE = 'application/gzip';

export type PackResult = { blob: Blob } | { blob: null; reason: 'empty' | 'too_large' | 'unsupported' };

/** Only the event kinds the server accepts, with exactly the three fields it expects. */
export function cleanEvents(events: RecEvent[]): RecEvent[] {
  return events
    .filter((e) => Number.isInteger(e.type) && e.type >= 0 && e.type <= 4 && Number.isFinite(e.timestamp) && typeof e.data === 'object' && e.data !== null)
    .map((e) => ({ type: e.type, data: e.data, timestamp: e.timestamp }));
}

export async function gzip(bytes: Uint8Array): Promise<Blob> {
  const stream = (new Response(bytes as BodyInit).body as ReadableStream<BufferSource>).pipeThrough(new CompressionStream('gzip'));
  const out = await new Response(stream).arrayBuffer();
  return new Blob([out], { type: RECORDING_TYPE });
}

export async function pack(events: RecEvent[], maxGzip = MAX_GZIP_BYTES, maxJson = MAX_JSON_BYTES): Promise<PackResult> {
  const clean = cleanEvents(events);
  if (clean.length < 2 || clean[0]?.type !== EventType.Meta || !clean.some((e) => e.type === EventType.FullSnapshot)) return { blob: null, reason: 'empty' };
  if (typeof CompressionStream !== 'function') return { blob: null, reason: 'unsupported' };
  const bytes = new TextEncoder().encode(JSON.stringify({ v: 1, events: clean }));
  if (bytes.length >= maxJson) return { blob: null, reason: 'too_large' };
  const blob = await gzip(bytes);
  if (blob.size > maxGzip) return { blob: null, reason: 'too_large' };
  return { blob };
}
