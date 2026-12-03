// Shared by the WordPress-build tests: a config, a fake fetch that answers like the plugin's REST
// routes, and the answers themselves.
import { vi } from 'vitest';
import { setWpConfig } from '../src/config-wp';

export const ROOT = `${window.location.origin}/wp-json/eh-feedback/v1/`;
export const PID = '11111111-1111-4111-8111-111111111111';
export const COL_NEW = '22222222-2222-4222-8222-222222222221';
export const COL_DONE = '22222222-2222-4222-8222-222222222222';
export const T1 = '33333333-3333-4333-8333-333333333331';
export const TYPE = '44444444-4444-4444-8444-444444444441';

export function useConfig(over: Partial<{ nonce: string; id: string; ajax: string }> = {}) {
  setWpConfig({
    root: ROOT,
    nonce: over.nonce ?? 'nonce123',
    user: { id: over.id ?? '7', name: 'Pat' },
    login: `${window.location.origin}/wp-login.php`,
    ajax: over.ajax ?? `${window.location.origin}/wp-admin/admin-ajax.php`,
  });
}

export const project = {
  id: PID,
  workspace_id: '',
  name: 'Test site',
  public_key: '',
  ticket_prefix: 'EH',
  allowed_domains: [],
  client_visibility: 'own',
  archive_after_days: null,
};

export const columns = [
  { id: COL_NEW, project_id: PID, group_id: null, name: 'New', position: 0, is_done: false },
  { id: COL_DONE, project_id: PID, group_id: null, name: 'Done', position: 1, is_done: true },
];

export const summary = {
  id: T1,
  project_id: PID,
  number: 1,
  column_id: COL_NEW,
  type_id: TYPE,
  position: 0,
  title: 'Button is broken',
  body: 'It <b>does not</b> work',
  priority: 'normal',
  assignee_id: null,
  reviewer_id: null,
  due_date: null,
  signoff: null,
  visibility: 'client',
  guest_name: null,
  screenshot_key: 'yes',
  page_url: 'https://example.com/shop',
  archived_at: null,
  created_at: '2026-11-30T10:00:00Z',
};

export const detail = {
  ...summary,
  reporter_id: '9',
  element_selector: null,
  pin_x: 10,
  pin_y: 20,
  viewport_w: 1000,
  viewport_h: 800,
  screen_w: null,
  screen_h: null,
  device_pixel_ratio: null,
  browser: 'Chrome',
  browser_version: null,
  os: null,
  device: null,
  console_errors: [],
  capture_status: 'ok',
  capture_reason: null,
  custom_fields: {},
  content_before: null,
  content_after: null,
  content_dynamic: false,
  code: '#1',
  link: 'https://example.com/?eh=1',
  contact: { name: 'Gina Guest', email: 'gina@example.com' },
};

export const board = {
  columns,
  groups: [],
  types: [{ id: TYPE, key: 'general', name: 'General', icon: null, fields: [] }],
  tickets: [summary],
};

export type Handler = (url: URL, init: RequestInit) => unknown;

/** Answers like the plugin: JSON for known routes, WordPress-style errors otherwise. */
export function fakeFetch(routes: Record<string, Handler | unknown>) {
  const calls: { method: string; path: string; body: unknown; headers: Record<string, string> }[] = [];
  const fn = vi.fn(async (input: RequestInfo | URL, init: RequestInit = {}) => {
    const url = new URL(String(input), window.location.href);
    const path = url.href.startsWith(ROOT) ? (url.href.slice(ROOT.length).split('?')[0] ?? '') : url.pathname + url.search;
    const method = init.method ?? 'GET';
    calls.push({
      method,
      path,
      body: typeof init.body === 'string' ? JSON.parse(init.body) : undefined,
      headers: (init.headers ?? {}) as Record<string, string>,
    });
    const key = url.href.startsWith(ROOT) ? `${method} ${path}` : path;
    const hit = routes[key];
    if (hit === undefined) return new Response(JSON.stringify({ code: 'rest_no_route', message: 'No route', data: { status: 404 } }), { status: 404 });
    const out = typeof hit === 'function' ? (hit as Handler)(url, init) : hit;
    if (out instanceof Response) return out;
    return new Response(JSON.stringify(out), { status: 200, headers: { 'Content-Type': 'application/json' } });
  });
  return { fn, calls };
}

export const refuse = (status: number, code: string, message = 'server wording that must never be shown') =>
  new Response(JSON.stringify({ code, message, data: { status } }), { status });
