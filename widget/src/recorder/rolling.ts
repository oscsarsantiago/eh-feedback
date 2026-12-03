// The rolling memory of the screen recording: only the last ~15 seconds are ever kept.
//
// rrweb sends a "Meta" event followed by a full copy of the page every SEGMENT_MS (its
// "checkout"), then only the changes. A replay must start at such a full copy, so the buffer keeps
// whole segments: the newest segment that began at least WINDOW_MS ago, and every newer one.
// Older segments are dropped as soon as they are no longer needed. Result: between WINDOW_MS and
// WINDOW_MS + SEGMENT_MS of history; the player starts at "15 s before the end".

export type RecEvent = { type: number; data: unknown; timestamp: number };

/** rrweb's event kinds we use. */
export const EventType = { FullSnapshot: 2, Meta: 4 } as const;

export const WINDOW_MS = 15_000;
export const SEGMENT_MS = 7_500;
/** Safety net for very busy pages: past this many events in memory the oldest segments go. */
export const MAX_EVENTS = 40_000;

type Segment = { start: number; events: RecEvent[] };

export class RollingBuffer {
  private segments: Segment[] = [];
  private count = 0;

  constructor(
    private readonly windowMs = WINDOW_MS,
    private readonly maxEvents = MAX_EVENTS,
    /** Called when even the newest segment got too big: the recorder should take a fresh full copy. */
    private readonly onOverflow: () => void = () => undefined,
  ) {}

  add(e: RecEvent): void {
    if (e.type === EventType.Meta) {
      this.segments.push({ start: e.timestamp, events: [] });
    }
    const current = this.segments[this.segments.length - 1];
    if (!current) return; // Changes without a full copy before them cannot be replayed.
    current.events.push(e);
    this.count += 1;
    this.trim(e.timestamp);
    if (this.count > this.maxEvents) {
      while (this.segments.length > 1 && this.count > this.maxEvents) this.drop();
      if (this.count > this.maxEvents) {
        this.clear();
        this.onOverflow();
      }
    }
  }

  /** Drops segments that are no longer needed to replay the last `windowMs` before `now`. */
  trim(now: number): void {
    while (this.segments.length > 1 && (this.segments[1]?.start ?? Infinity) <= now - this.windowMs) this.drop();
  }

  /** The events to keep, oldest first (a copy). */
  take(now: number): RecEvent[] {
    this.trim(now);
    return this.segments.flatMap((s) => s.events);
  }

  clear(): void {
    this.segments = [];
    this.count = 0;
  }

  get size(): number {
    return this.count;
  }

  private drop(): void {
    const old = this.segments.shift();
    if (old) this.count -= old.events.length;
  }
}
