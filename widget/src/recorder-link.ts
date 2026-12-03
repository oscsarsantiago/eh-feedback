// WordPress mode: the screen recorder is a separate file (assets/eh-recorder.js, ~60 KB compressed)
// so the feedback button itself stays small. The plugin only gives its address to people who may
// have a recording (Eh_Feedback_Recordings::may_record()); it must be on the page's own site.
// In the default mode ("link") it is only loaded after a ?feedback=1 link, remembered for an hour
// in the same cookie the plugin's "?feedback=1" button mode uses: recording costs a download and a
// page copy every few seconds, which ordinary page views should not pay for.
// The file hands its controls over with an event on its own <script> element: no global names.

export const READY_EVENT = 'eh-recorder-ready';

/** The plugin's "came from a ?feedback=1 link" cookie (also set by its loader, class-eh-feedback-frontend.php). */
export const LINK_COOKIE = 'eh_feedback';
const LINK_QUERY = /[?&]feedback=1(&|$)/;
const LINK_SET = /(^|;\s*)eh_feedback=1(;|$)/;

/**
 * Whether to record on this page view. "everyone": yes. "link" (the default): only when the page
 * address has ?feedback=1 or the 1-hour cookie from such a link is there.
 */
export function recordingWanted(mode: 'link' | 'everyone', search: string, cookie: string): boolean {
  return mode === 'everyone' || LINK_QUERY.test(search) || LINK_SET.test(cookie);
}

/** A ?feedback=1 link: remember it for an hour (same cookie and rules as the plugin's loader). */
export function rememberLink(doc: Document, loc: Location): void {
  if (!LINK_QUERY.test(loc.search)) return;
  doc.cookie = `${LINK_COOKIE}=1; max-age=3600; path=/; SameSite=Lax${loc.protocol === 'https:' ? '; Secure' : ''}`;
}

export type RecorderApi = {
  /** Starts (or restarts) the rolling recording. Does nothing if it already runs. */
  start(): void;
  /** Stops recording and packs the last ~15 seconds. Null when there is nothing usable. */
  freeze(): Promise<Blob | null>;
};

function isApi(v: unknown): v is RecorderApi {
  const o = v as Partial<RecorderApi> | null;
  return typeof o === 'object' && o !== null && typeof o.start === 'function' && typeof o.freeze === 'function';
}

/** Adds the recorder file to the page and waits for it. Never throws; null when it cannot run. */
export function loadRecorder(url: string, doc: Document = document, timeoutMs = 20_000): Promise<RecorderApi | null> {
  return new Promise((resolve) => {
    let done = false;
    const finish = (api: RecorderApi | null) => {
      if (done) return;
      done = true;
      clearTimeout(timer);
      resolve(api);
    };
    const timer = setTimeout(() => finish(null), timeoutMs);
    try {
      const s = doc.createElement('script');
      s.addEventListener(READY_EVENT, (e) => finish(isApi((e as CustomEvent).detail) ? ((e as CustomEvent).detail as RecorderApi) : null), { once: true });
      s.addEventListener('error', () => finish(null), { once: true });
      // The file announces itself while it runs, before "load". A load without it = not our file.
      s.addEventListener('load', () => setTimeout(() => finish(null), 0), { once: true });
      s.async = true;
      s.src = url;
      (doc.head ?? doc.documentElement).appendChild(s);
    } catch {
      finish(null);
    }
  });
}
