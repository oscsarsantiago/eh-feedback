// Builds the JSON the server expects (see worker/src/validate.ts: unknown fields are rejected).
import type { ConsoleEntry } from './console-buffer';
import type { PageInfo } from './info';
import type { ContentEdit } from './content-edit';
import type { PinAnchor } from './selector';

export type CaptureStatus = 'ok' | 'failed' | 'timed_out' | 'manual_screen_share' | 'skipped';

export type TicketPayload = {
  type: string;
  title: string | null;
  body: string;
  custom_fields: Record<string, string>;
  guest?: { name: string; email: string };
  turnstile_token?: string;
  /** WordPress mode: signed "form opened at" token for guests (the "too fast to be human" check). */
  form_token?: string;
  /** WordPress mode: the hidden trap field. People never see it, so it must stay empty. */
  hp?: string;
  /** WordPress mode, team members only (0.13.3): priority, who can see it, who it is for and what to do. */
  team?: TeamChoices;
  capture: {
    page_url: string;
    element_selector: string | null;
    pin_x: number | null;
    pin_y: number | null;
    element_offset_x: number | null;
    element_offset_y: number | null;
    viewport_w: number;
    viewport_h: number;
    screen_w: number;
    screen_h: number;
    device_pixel_ratio: number;
    browser: string | null;
    browser_version: string | null;
    os: string | null;
    device: string | null;
    console_errors: ConsoleEntry[];
    capture_status: CaptureStatus;
    capture_reason: string | null;
    content_before?: string;
    content_after?: string;
    content_dynamic?: boolean;
  };
  screenshot?: { content_type: 'image/webp' | 'image/jpeg'; size: number };
  /** WordPress mode (W4b): the 15 s screen recording, uploaded after the ticket like the screenshot. */
  recording?: { content_type: 'application/gzip'; size: number };
};

export type TeamChoices = {
  priority: 'low' | 'normal' | 'high' | 'urgent';
  visibility: 'members' | 'client';
  assignee_id?: string;
  next_action?: string;
  /** 0.14.3: Status (a column of the board) and Due, as on the ticket view. */
  column_id?: string;
  due_date?: string;
};

export type PayloadInput = {
  /** WordPress mode, team members only. */
  team?: TeamChoices;
  /** Ticket type key from the project's config ('general' unless the person chose another). */
  type?: string;
  /** Answers to the type's questions (already limited to that type's keys). */
  answers?: Record<string, string>;
  /** Content change: the text before and after. */
  edit?: ContentEdit | null;
  comment: string;
  /** Null when the person is logged in (WordPress mode): the server knows who they are. */
  guest: { name: string; email: string } | null;
  /** Hosted only (Cloudflare Turnstile). Left out in WordPress mode. */
  turnstileToken?: string;
  /** WordPress mode only. */
  wp?: { formToken: string; trap: string };
  pageHref: string;
  pin: PinAnchor | null;
  info: PageInfo;
  consoleErrors: ConsoleEntry[];
  screenshot: { status: CaptureStatus; reason: string | null; type?: 'image/webp' | 'image/jpeg'; size?: number };
  /** Size of the packed screen recording (WordPress mode only), if there is one. */
  recordingSize?: number;
};

// The Worker rejects control characters other than tab and newline.
export function cleanText(s: string, max: number): string {
  // eslint-disable-next-line no-control-regex
  return s.replace(/\r\n?/g, '\n').replace(/[\u0000-\u0008\u000B\u000C\u000E-\u001F\u007F]/g, '').slice(0, max);
}

// A short card title: the first line, cut at about 80 characters on a word boundary.
export function makeTitle(comment: string): string | null {
  const line = (comment.split('\n').find((l) => l.trim().length > 0) ?? '').trim();
  if (!line) return null;
  if (line.length <= 80) return line;
  const cut = line.slice(0, 80);
  const space = cut.lastIndexOf(' ');
  return `${(space > 40 ? cut.slice(0, space) : cut).trimEnd()}…`;
}

// The page address without the #fragment (it can hold login tokens). The Worker scrubs again.
export function pageUrlForTicket(href: string): string {
  try {
    const u = new URL(href);
    u.hash = '';
    return u.toString().slice(0, 2048);
  } catch {
    return href.slice(0, 2048);
  }
}

export function buildPayload(input: PayloadInput): TicketPayload {
  const { info, pin, screenshot } = input;
  const body = cleanText(input.comment, 20000).trim();
  const answers = input.answers ?? {};
  const edit = input.edit ?? null;
  // Card title: the comment, else the first answer, else the text being changed.
  const titleSource = body || Object.values(answers)[0] || (edit ? `Change text: ${edit.before}` : '');
  const payload: TicketPayload = {
    type: input.type ?? 'general',
    title: makeTitle(titleSource),
    body,
    custom_fields: answers,
    capture: {
      page_url: pageUrlForTicket(input.pageHref),
      element_selector: pin?.element_selector ?? null,
      pin_x: pin?.pin_x ?? null,
      pin_y: pin?.pin_y ?? null,
      element_offset_x: pin?.element_offset_x ?? null,
      element_offset_y: pin?.element_offset_y ?? null,
      viewport_w: info.viewport_w,
      viewport_h: info.viewport_h,
      screen_w: info.screen_w,
      screen_h: info.screen_h,
      device_pixel_ratio: info.device_pixel_ratio,
      browser: info.browser,
      browser_version: info.browser_version,
      os: info.os,
      device: info.device,
      console_errors: input.consoleErrors,
      capture_status: screenshot.status,
      capture_reason: screenshot.reason ? cleanText(screenshot.reason, 500) : null,
    },
  };
  if (input.guest) payload.guest = { name: cleanText(input.guest.name, 120).trim(), email: cleanText(input.guest.email, 320).trim() };
  if (input.turnstileToken !== undefined) payload.turnstile_token = input.turnstileToken.slice(0, 2048);
  if (input.wp) {
    if (input.wp.formToken) payload.form_token = input.wp.formToken.slice(0, 512);
    payload.hp = input.wp.trap.slice(0, 200);
    if (input.team) {
      const t = input.team;
      payload.team = {
        priority: t.priority,
        visibility: t.visibility,
        ...(t.assignee_id && t.next_action ? { assignee_id: t.assignee_id, next_action: t.next_action } : {}),
        ...(t.column_id ? { column_id: t.column_id } : {}),
        ...(t.due_date ? { due_date: t.due_date } : {}),
      };
    }
  }
  if (edit) {
    payload.capture.content_before = cleanText(edit.before, 20000);
    payload.capture.content_after = cleanText(edit.after, 20000);
    payload.capture.content_dynamic = edit.dynamic;
    if (edit.selector) payload.capture.element_selector = edit.selector.slice(0, 2048);
  }
  if (input.recordingSize && input.recordingSize > 0) payload.recording = { content_type: 'application/gzip', size: input.recordingSize };
  // A screenshot is announced exactly when the capture worked (the Worker enforces the same rule).
  if (screenshot.status === 'ok' && screenshot.type && screenshot.size) {
    payload.screenshot = { content_type: screenshot.type, size: screenshot.size };
  }
  return payload;
}
