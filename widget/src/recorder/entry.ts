// assets/eh-recorder.js (WordPress plugin only): the rolling 15-second screen recording.
// Loaded by the widget (recorder-link.ts) only for people who may send feedback. Records page
// changes with rrweb (not a video), keeps only the last ~15 s in memory, and nothing leaves the
// browser unless the person sends a ticket. Hands its controls to the widget with an event on its
// own <script> element (no global names).
import { record } from 'rrweb';
import type { RecorderApi } from '../recorder-link';
import { READY_EVENT } from '../recorder-link';
import { recordOptions } from './options';
import { pack } from './pack';
import { RollingBuffer, type RecEvent } from './rolling';

export function createRecorder(rec: typeof record = record, now: () => number = Date.now): RecorderApi {
  let stop: (() => void) | undefined;
  const buffer = new RollingBuffer(undefined, undefined, () => {
    // Too much happened at once: start over with a fresh full copy of the page.
    setTimeout(() => {
      try {
        rec.takeFullSnapshot?.(true);
      } catch {
        /* the next regular copy comes within seconds */
      }
    }, 0);
  });
  const start = () => {
    if (stop) return;
    buffer.clear();
    try {
      stop = rec({ ...recordOptions(), emit: (e: unknown) => buffer.add(e as RecEvent) }) ?? undefined;
    } catch {
      stop = undefined; // Never break the page.
    }
  };
  return {
    start,
    async freeze() {
      const events = buffer.take(now());
      try {
        stop?.();
      } catch {
        /* already stopped */
      }
      stop = undefined;
      buffer.clear();
      try {
        const out = await pack(events);
        return out.blob;
      } catch {
        return null;
      }
    },
  };
}

try {
  const me = document.currentScript;
  me?.dispatchEvent(new CustomEvent(READY_EVENT, { detail: createRecorder() }));
} catch {
  /* never break the client's page */
}
