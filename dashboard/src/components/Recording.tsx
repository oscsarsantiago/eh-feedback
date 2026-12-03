import { useEffect, useRef, useState } from 'react';
import { fetchRecording, recordingPlayerUrl } from '../api';
import type { Ticket } from '../types';

/**
 * The frame's sandbox: scripts may run (our player), but WITHOUT allow-same-origin the frame gets
 * its own empty origin, so nothing in it can read this page, the login cookie or the nonce. No
 * forms, popups, top navigation or downloads. Never add allow-same-origin here.
 */
export const PLAYER_SANDBOX = 'allow-scripts';

/** Messages from the frame count only if they come from our own frame, which has the empty origin "null". */
export function isFromFrame(e: MessageEvent, frame: HTMLIFrameElement | null): boolean {
  return Boolean(frame?.contentWindow) && e.source === frame?.contentWindow && e.origin === 'null';
}

type Meta = { width: number; height: number; total: number; start: number };

const num = (v: unknown, min: number, max: number): number | null => (typeof v === 'number' && Number.isFinite(v) && v >= min && v <= max ? v : null);

/** The player's "size and length" message, checked (it comes from a page showing untrusted content). */
export function readMeta(data: unknown): Meta | null {
  const d = (data ?? {}) as Record<string, unknown>;
  const width = num(d.width, 1, 10_000);
  const height = num(d.height, 1, 10_000);
  const total = num(d.total, 0, 3_600_000);
  const start = num(d.start, 0, 3_600_000);
  return width === null || height === null || total === null || start === null ? null : { width, height, total, start: Math.min(start, total) };
}

function clock(ms: number): string {
  const s = Math.max(0, Math.round(ms / 1000));
  return `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`;
}

/** How long the player may take to say how long the recording is before we call it failed. */
export const PLAYER_TIMEOUT_MS = 20_000;
const FAILED = 'This recording could not be played.';

/** Room kept around an enlarged recording for the close button and the play bar. */
const BIG_MARGIN = 150;

/** Playback starts this long before the feedback button was pressed (the slider still reaches back further). */
export const START_BEFORE_END_MS = 5_000;

/** Where playback starts: 5 s before the end, never before the recording's own start. */
export const startMark = (m: { start: number; total: number }) => Math.max(m.start, m.total - START_BEFORE_END_MS);

/** People who asked their system for less motion get no auto-play. */
export function prefersReducedMotion(): boolean {
  return typeof window.matchMedia === 'function' && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
}

type FrameProps = {
  ticketId: string;
  big?: boolean;
  /** Is the player on screen? null = unknown (no IntersectionObserver): never auto-plays. */
  inView?: boolean | null;
  /** May it start playing by itself (once) when it is on screen? */
  autoPlay?: boolean;
};

function PlayerFrame({ ticketId, big = false, inView = null, autoPlay = false }: FrameProps) {
  const frameRef = useRef<HTMLIFrameElement>(null);
  const autoPlayed = useRef(false);
  const nowRef = useRef(0);
  const playingRef = useRef(false);
  // 0.11.0: looping the last 5 seconds while on screen, until the person takes over (Play/Pause, slider).
  const loopRef = useRef(false);
  const metaRef = useRef<Meta | null>(null);
  const inViewRef = useRef<boolean | null>(inView);
  const boxRef = useRef<HTMLDivElement>(null);
  const [error, setError] = useState<string | null>(null);
  const [meta, setMeta] = useState<Meta | null>(null);
  const [now, setNow] = useState(0);
  const [playing, setPlaying] = useState(false);
  const [boxWidth, setBoxWidth] = useState(0);
  const [screenHeight, setScreenHeight] = useState(() => window.innerHeight);
  const src = recordingPlayerUrl();

  useEffect(() => {
    // Start loading at once; hand the bytes over when the player says it is ready.
    const bytes = fetchRecording(ticketId);
    bytes.catch((e: Error) => setError(e.message));
    // A player that never answers (blocked by the site's security rules, or stuck) must not leave
    // an empty box with "0:00 / 0:00": after a while, say so.
    let answered = false;
    const timer = setTimeout(() => {
      if (!answered) setError(FAILED);
    }, PLAYER_TIMEOUT_MS);
    const onMessage = (e: MessageEvent) => {
      const frame = frameRef.current;
      if (!isFromFrame(e, frame)) return;
      const data = (e.data ?? {}) as { eh?: unknown; now?: unknown; playing?: unknown };
      if (data.eh === 'player-ready') {
        void bytes
          .then((b) => {
            const copy = b.slice(0); // A fresh copy each time (the frame may reload).
            // '*' because a sandboxed frame has no origin to name; this goes to our own frame only.
            frame?.contentWindow?.postMessage({ eh: 'recording', bytes: copy }, '*', [copy]);
          })
          .catch(() => undefined);
      } else if (data.eh === 'player-meta') {
        const m = readMeta(e.data);
        if (m) {
          answered = true;
          clearTimeout(timer);
          setMeta(m);
          metaRef.current = m;
          // Show (and later play from) the last 5 seconds before the button was pressed.
          const mark = startMark(m);
          nowRef.current = mark;
          setNow(mark);
          frame?.contentWindow?.postMessage({ eh: 'pause', at: mark }, '*');
        }
      } else if (data.eh === 'player-time') {
        const t = num(data.now, 0, 3_600_000);
        if (t !== null) {
          nowRef.current = t;
          setNow(t);
        }
        playingRef.current = data.playing === true;
        setPlaying(data.playing === true);
        // The end of the recording while looping: start the last 5 seconds again (only while on screen and the tab is shown).
        const m = metaRef.current;
        if (loopRef.current && m && data.playing !== true && t !== null && t >= m.total - 50 && inViewRef.current === true && !document.hidden) {
          frame?.contentWindow?.postMessage({ eh: 'play', at: startMark(m) }, '*');
        }
      } else if (data.eh === 'player-error') {
        clearTimeout(timer);
        setError(FAILED);
      }
    };
    window.addEventListener('message', onMessage);
    return () => {
      clearTimeout(timer);
      window.removeEventListener('message', onMessage);
    };
  }, [ticketId]);

  useEffect(() => {
    const box = boxRef.current;
    if (!box) return;
    const measure = () => {
      setBoxWidth(box.clientWidth);
      setScreenHeight(window.innerHeight);
    };
    measure();
    window.addEventListener('resize', measure);
    if (typeof ResizeObserver === 'undefined') return () => window.removeEventListener('resize', measure);
    const ro = new ResizeObserver(measure);
    ro.observe(box);
    return () => {
      ro.disconnect();
      window.removeEventListener('resize', measure);
    };
  }, []);

  const command = (eh: 'play' | 'pause', at: number) => frameRef.current?.contentWindow?.postMessage({ eh, at }, '*');

  // Auto-play (looping the last 5 seconds) the first time the loaded player is on screen.
  useEffect(() => {
    inViewRef.current = inView;
    if (!meta || inView !== true || !autoPlay || autoPlayed.current) return;
    autoPlayed.current = true;
    loopRef.current = true;
    frameRef.current?.contentWindow?.postMessage({ eh: 'play', at: startMark(meta) }, '*');
  }, [meta, inView, autoPlay]);

  // Scrolled away: stop. Back on screen while looping: go on.
  useEffect(() => {
    const win = frameRef.current?.contentWindow;
    if (inView === false && playingRef.current) win?.postMessage({ eh: 'pause', at: nowRef.current }, '*');
    else if (inView === true && loopRef.current && !playingRef.current && metaRef.current && !document.hidden) win?.postMessage({ eh: 'play', at: nowRef.current }, '*');
  }, [inView]);

  // The tab is hidden: stop; shown again while looping and on screen: go on.
  useEffect(() => {
    const onVisibility = () => {
      const win = frameRef.current?.contentWindow;
      if (document.hidden) {
        if (playingRef.current) win?.postMessage({ eh: 'pause', at: nowRef.current }, '*');
      } else if (loopRef.current && inViewRef.current === true && metaRef.current && !playingRef.current) {
        win?.postMessage({ eh: 'play', at: nowRef.current }, '*');
      }
    };
    document.addEventListener('visibilitychange', onVisibility);
    return () => document.removeEventListener('visibilitychange', onVisibility);
  }, []);

  if (!src) return <p className="muted">The recording cannot be shown here.</p>;
  if (error) {
    return (
      <div className="state state-error" role="alert">
        <p>{error}</p>
      </div>
    );
  }
  // The frame has the recorded window's size and is shrunk to fit, like a picture (enlarged: to
  // fit the screen too). Never bigger than it was recorded.
  const w = meta?.width ?? 1280;
  const h = meta?.height ?? 800;
  const fitWidth = boxWidth > 0 ? boxWidth / w : 0.5;
  const scale = Math.min(1, fitWidth, big ? Math.max(0.1, (screenHeight - BIG_MARGIN) / h) : Infinity);
  const total = meta?.total ?? 0;
  return (
    <div className="rec-fit" ref={boxRef}>
    <div className="rec" style={big ? { width: Math.round(w * scale) } : undefined}>
      <div className="rec-box" style={{ height: Math.round(h * scale) }}>
        <iframe
          ref={frameRef}
          className="rec-frame"
          title="Screen recording of the last seconds before the feedback was sent"
          src={src}
          sandbox={PLAYER_SANDBOX}
          referrerPolicy="no-referrer"
          tabIndex={-1}
          style={{ width: w, height: h, transform: `scale(${scale})` }}
        />
      </div>
      <div className="rec-bar">
        <button
          type="button"
          className="btn btn-small rec-play"
          aria-label={playing ? 'Pause' : 'Play'}
          title={playing ? 'Pause' : 'Play'}
          disabled={!meta}
          onClick={() => {
            loopRef.current = false; // The person takes over: no more looping.
            if (playing) command('pause', now);
            else command('play', now >= total ? (meta ? startMark(meta) : 0) : now);
          }}
        >
          <span aria-hidden="true">{playing ? '❚❚' : '▶'}</span>
        </button>
        <input
          type="range"
          min={0}
          max={total}
          step={100}
          value={Math.min(now, total)}
          disabled={!meta}
          aria-label="Position in the recording"
          onChange={(e) => {
            loopRef.current = false;
            const at = Number(e.target.value);
            setNow(at);
            command(playing ? 'play' : 'pause', at);
          }}
        />
        <span className="small rec-time">
          {clock(now)} / {clock(total)}
        </span>
      </div>
    </div>
    </div>
  );
}

/**
 * The last ~15 seconds before the feedback button was pressed (WordPress edition, W4b). Shown only
 * when the ticket has one; the server sends the file only to people who may see the ticket.
 * Lighter (0.10.0): the player (and the recording file) load only when the box comes into view
 * (in the ticket it sits behind the "Recording" tab); it then plays once by itself from 5 seconds
 * before the button was pressed (not for people who asked for less motion), and stops when hidden.
 */
export function Recording({ ticket, heading = true }: { ticket: Ticket; heading?: boolean }) {
  const [big, setBig] = useState(false);
  const enlargeRef = useRef<HTMLButtonElement>(null);
  const closeRef = useRef<HTMLButtonElement>(null);
  useEffect(() => {
    if (big) closeRef.current?.focus();
  }, [big]);
  // Without IntersectionObserver (old browsers, tests) the player loads at once and never auto-plays.
  const [inView, setInView] = useState<boolean | null>(() => (typeof IntersectionObserver === 'undefined' ? null : false));
  const [near, setNear] = useState(() => typeof IntersectionObserver === 'undefined');
  const [calm] = useState(prefersReducedMotion);
  const boxRef = useRef<HTMLDivElement>(null);
  const hasRecording = Boolean(ticket.recording_key);
  useEffect(() => {
    const el = boxRef.current;
    if (!el || typeof IntersectionObserver === 'undefined') return;
    const io = new IntersectionObserver(
      (entries) => {
        const e = entries[entries.length - 1];
        if (!e) return;
        const visible = e.isIntersecting && e.intersectionRatio >= 0.25;
        setInView(visible);
        if (e.isIntersecting) setNear(true);
      },
      { threshold: [0, 0.25, 0.5] },
    );
    io.observe(el);
    return () => io.disconnect();
  }, [hasRecording]);
  if (!hasRecording) return null;
  const close = () => {
    setBig(false);
    enlargeRef.current?.focus();
  };
  return (
    <section aria-label="Screen recording">
      {heading && (
        <div className="media-head">
          <h3>Screen recording</h3>
        </div>
      )}
      {/* One wrapper in both states, so React keeps the player (and its sandboxed frame) where it is: never a second copy. */}
      <div
        className={big ? 'zoom lightbox' : 'rec-inline'}
        role={big ? 'dialog' : undefined}
        aria-modal={big ? true : undefined}
        aria-label={big ? 'Screen recording, enlarged' : undefined}
        onClick={(e) => {
          if (big && e.target === e.currentTarget) close();
        }}
        onKeyDown={(e) => {
          if (big && e.key === 'Escape') {
            // Stop here so the ticket panel's own Escape handler does not close the ticket too.
            e.stopPropagation();
            e.nativeEvent.stopImmediatePropagation();
            close();
          }
        }}
      >
        {big && (
          <div className="zoom-bar">
            <button type="button" className="btn" onClick={close} ref={closeRef}>
              Close
            </button>
          </div>
        )}
        <div className={big ? 'lightbox-body' : 'rec-inline-body'} ref={boxRef}>
          {near ? (
            <PlayerFrame ticketId={ticket.id} big={big} inView={inView} autoPlay={!calm} />
          ) : (
            <div className="rec-waiting muted small">The recording loads when you look at it.</div>
          )}
        </div>
        {!big && near && (
          <button type="button" className="btn btn-small media-enlarge" ref={enlargeRef} onClick={() => setBig(true)} aria-haspopup="dialog">
            Enlarge
          </button>
        )}
      </div>
      <p className="muted small">The last seconds before the feedback was sent. Typed text and private areas are hidden.</p>
    </section>
  );
}
