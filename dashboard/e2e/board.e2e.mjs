// End-to-end check of the WordPress board file in a real browser (W6), run in CI after `npm run build`:
//   npm run e2e -w dashboard        (Chrome from CHROME_PATH, or the usual install places)
//
// The plugin's board (wp-plugin/eh-feedback/assets/eh-dashboard.js) does not bundle React: it uses the
// React WordPress ships (globals React / ReactDOM): 18.x on WordPress 6.3+, 19 on newer WordPress.
// This runs the REAL built file on a page that looks like WordPress (the settings block, the box, a
// fake copy of the plugin's REST routes), once with React 18.3.1 and once with React 19, and checks:
// the board draws, a ticket opens, the screenshot shows, and the recording player loads and answers.
//
// React 18.3.1 is fetched with `npm pack` (npm's registry and cache) and checked against the pinned
// checksums below; it is never installed into the project. React 19 is the project's own copy.
import { execFileSync, execSync } from 'node:child_process';
import { createServer } from 'node:http';
import { existsSync, mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { gzipSync } from 'node:zlib';
import { chromium } from 'playwright-core';
import { build } from 'vite';

const here = fileURLToPath(new URL('.', import.meta.url));
const assets = fileURLToPath(new URL('../../wp-plugin/eh-feedback/assets/', import.meta.url));
const chrome =
  process.env.CHROME_PATH ||
  ['/usr/bin/google-chrome', '/usr/bin/chromium', 'C:/Program Files/Google/Chrome/Application/chrome.exe', '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome'].find((p) => existsSync(p));
if (!chrome) {
  console.error('No Chrome found: set CHROME_PATH.');
  process.exit(1);
}

// ---------------------------------------------------------------- the two Reacts
const REACT_18 = {
  'react@18.3.1': 'sha512-wS+hAgJShR0KhEvPJArfuPVN1+Hz1t0Y6n5jLrGQbkb4urgPE/0Rve+1kMB1v/oWgHgm4WIcV+i7F2pTVj+2iQ==',
  'react-dom@18.3.1': 'sha512-5m4nQKp+rZRb09LNH59GM4BxTh9251/ylbKIbpe7TpGxfJ+9kv6BLkLBXIjjspbgbnIBNqlI23tRnTWT0snUIw==',
};
const tmp = mkdtempSync(join(tmpdir(), 'eh-react18-'));
function react18(pkg, file) {
  // pkg is one of the two fixed names above; tmp is our own temp folder.
  const [info] = JSON.parse(execSync(`npm pack ${pkg} --json --pack-destination "${tmp}"`, { encoding: 'utf8', stdio: ['ignore', 'pipe', 'ignore'] }));
  if (info.integrity !== REACT_18[pkg]) throw new Error(`${pkg}: unexpected checksum ${info.integrity}`);
  execFileSync('tar', ['-xzf', info.filename], { cwd: tmp }); // Relative name: some tar builds read 'C:' as a host.
  const out = readFileSync(join(tmp, 'package', 'umd', file), 'utf8');
  rmSync(join(tmp, 'package'), { recursive: true, force: true });
  return out;
}
const r18 = react18('react@18.3.1', 'react.production.min.js') + '\n' + react18('react-dom@18.3.1', 'react-dom.production.min.js');
rmSync(tmp, { recursive: true, force: true });

const built = await build({
  configFile: false,
  logLevel: 'silent',
  root: fileURLToPath(new URL('..', import.meta.url)),
  define: { 'process.env.NODE_ENV': JSON.stringify('production') },
  build: { write: false, minify: true, lib: { entry: join(here, 'react19-globals.js'), formats: ['iife'], name: 'EhReact19' } },
});
const r19 = (Array.isArray(built) ? built[0] : built).output[0].code;

// ---------------------------------------------------------------- a fake WordPress
const PID = '11111111-1111-4111-8111-111111111111';
const COL_NEW = '22222222-2222-4222-8222-222222222221';
const COL_DONE = '22222222-2222-4222-8222-222222222222';
const T1 = '33333333-3333-4333-8333-333333333331';
const TYPE = '44444444-4444-4444-8444-444444444441';
const summary = {
  id: T1,
  project_id: PID,
  number: 7,
  column_id: COL_NEW,
  type_id: TYPE,
  position: 0,
  title: 'Checkout button does nothing',
  body: 'I press it and <b>nothing</b> happens',
  priority: 'high',
  assignee_id: '1',
  reviewer_id: null,
  due_date: null,
  signoff: null,
  visibility: 'client',
  guest_name: null,
  screenshot_key: 'yes',
  page_url: 'https://shop.test/checkout',
  browser: 'Chrome',
  os: 'Windows',
  viewport_w: 800,
  viewport_h: 500,
  archived_at: null,
  created_at: '2026-11-30T10:00:00Z',
};
const detail = {
  ...summary,
  reporter_id: '9',
  recording_key: 'yes',
  element_selector: '#pay',
  pin_x: 10,
  pin_y: 20,
  viewport_w: 800,
  viewport_h: 500,
  screen_w: null,
  screen_h: null,
  device_pixel_ratio: 1,
  browser: 'Chrome',
  browser_version: '150',
  os: 'Windows',
  device: 'desktop',
  console_errors: [],
  capture_status: 'ok',
  capture_reason: null,
  custom_fields: {},
  content_before: null,
  content_after: null,
  content_dynamic: false,
  code: '#7',
  link: 'https://shop.test/?eh=7',
  contact: null,
  can_edit_text: true,
  next_action: 'fix',
  step_by: null,
  step_actions: ['handoff', 'done', 'changes', 'close'],
  edited_at: null,
};
// What the fake site remembers between requests (reset for each React version).
let current = { ...detail };
let seen = false;
const T3 = '33333333-3333-4333-8333-333333333333';
let archivedList = [];
let comments = [];
const posted = [];
const COMMENT_ID = '55555555-5555-4555-8555-555555555551';
const ATT_ID = '66666666-6666-4666-8666-666666666661'; // An attachment (0.13.0).
const T2 = '33333333-3333-4333-8333-333333333332';
const PNG = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', 'base64');
// A small but real rrweb recording: page meta, a full page copy, then a mouse move a second later.
const el = (id, tagName, attributes = {}, childNodes = []) => ({ type: 2, id, tagName, attributes, childNodes });
const RECORDING = gzipSync(
  JSON.stringify({
    v: 1,
    events: [
      { type: 4, data: { href: 'https://shop.test/checkout', width: 800, height: 500 }, timestamp: 1000 },
      {
        type: 2,
        data: {
          node: {
            type: 0,
            id: 1,
            childNodes: [
              { type: 1, id: 2, name: 'html', publicId: '', systemId: '' },
              el(3, 'html', {}, [el(4, 'head', {}, [el(5, 'style', {}, [{ type: 3, id: 6, textContent: 'h1{color:rgb(1, 2, 3)}', isStyle: true }])]), el(7, 'body', {}, [el(8, 'h1', { id: 'rt' }, [{ type: 3, id: 9, textContent: 'Recorded checkout' }])])]),
            ],
          },
          initialOffset: { top: 0, left: 0 },
        },
        timestamp: 1001,
      },
      { type: 3, data: { source: 1, positions: [{ x: 10, y: 10, id: 8, timeOffset: 0 }] }, timestamp: 2500 },
      // 12 s long, so playback can start 5 s before the end (at 0:07).
      { type: 3, data: { source: 1, positions: [{ x: 30, y: 20, id: 8, timeOffset: 0 }] }, timestamp: 13000 },
    ],
  }),
);

let mode = '';
const apiCalls = [];
const server = createServer(async (req, res) => {
  let raw = '';
  for await (const chunk of req) raw += chunk;
  const u = new URL(req.url, 'http://x');
  const O = `http://localhost:${server.address().port}`;
  const send = (status, type, body, headers = {}) => {
    res.writeHead(status, { 'Content-Type': type, 'Cache-Control': 'no-store', ...headers });
    res.end(body);
  };
  const json = (data) => send(200, 'application/json', JSON.stringify(data));
  if (u.pathname === '/favicon.ico') return send(200, 'image/png', PNG); // Browsers ask for it on their own.
  // WordPress' own nonce refresh (the board asks when it shows the same screenshot twice within a minute).
  if (u.pathname === '/wp-admin/admin-ajax.php' && u.searchParams.get('action') === 'rest-nonce') return send(200, 'text/plain', 'n0nce2');
  if (u.pathname === '/react.js') return send(200, 'text/javascript', mode === '18' ? r18 : r19);
  if (u.pathname === '/eh-dashboard.js' || u.pathname === '/eh-player.js') return send(200, 'text/javascript; charset=utf-8', readFileSync(assets + u.pathname.slice(1)));
  // 0.11.0: the fonts ship with the plugin (what wp_enqueue_style prints for assets/eh-fonts.css).
  if (u.pathname === '/eh-fonts.css') return send(200, 'text/css; charset=utf-8', readFileSync(assets + 'eh-fonts.css'));
  if (/^\/fonts\/[a-z-]+\.woff2$/.test(u.pathname)) return send(200, 'font/woff2', readFileSync(assets + u.pathname.slice(1)));
  if (u.pathname === '/wp-admin/admin.php') {
    // What Eh_Feedback_Dashboard prints: WordPress' React first (handles 'react', 'react-dom'), the
    // settings block, the box, then the board file.
    const config = JSON.stringify({
      root: `${O}/wp-json/eh-feedback/v1/`,
      nonce: 'n0nce',
      user: { id: '1', name: 'Olive Owner' },
      login: `${O}/wp-login.php`,
      ajax: `${O}/wp-admin/admin-ajax.php`,
      // The support note as Eh_Feedback_Support::for_board() gives it to the team (the link is never followed here).
      support: { text: 'Eh? is free. If it saved you a round of emails:', label: 'Buy a coffee', url: 'https://coffee.example/eh', dismiss: { url: `${O}/wp-admin/admin-post.php`, action: 'eh_feedback_support_dismiss', nonce: 'abc123def0' } },
    });
    return send(
      200,
      'text/html; charset=utf-8',
      `<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Feedback</title><link rel="stylesheet" href="/eh-fonts.css"></head><body><div class="wrap">
<div id="eh-feedback-root" class="eh-feedback-root"></div></div>
<script src="/react.js"></script>
<script type="application/json" id="eh-feedback-dashboard-config">${config}</script>
<script src="/eh-dashboard.js" defer></script></body></html>`,
    );
  }
  const api = '/wp-json/eh-feedback/v1/';
  if (u.pathname.startsWith(api)) {
    const route = `${req.method} ${u.pathname.slice(api.length)}`;
    apiCalls.push(route);
    if (u.pathname.endsWith('/player')) {
      // The same page and policy as Eh_Feedback_Recordings::player_html() / player_csp().
      const media = `${O}/wp-content/ ${O}/wp-includes/`;
      const csp = `default-src 'none'; script-src ${O}/eh-player.js; style-src 'unsafe-inline'; img-src data: blob: ${media}; font-src data: ${media}; media-src 'none'; connect-src 'none'; frame-src 'none'; child-src 'none'; worker-src 'none'; object-src 'none'; manifest-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors ${O}; sandbox allow-scripts`;
      return send(
        200,
        'text/html; charset=utf-8',
        `<!doctype html><html lang="en" data-origins='["${O}"]' data-paths='["/wp-content/","/wp-includes/"]'><head><meta charset="utf-8"><title>Screen recording</title></head><body><div id="eh-player"></div><script src="${O}/eh-player.js?ver=1"></script></body></html>`,
        { 'Content-Security-Policy': csp },
      );
    }
    switch (route) {
      case 'GET project':
        return json({ project: { id: PID, workspace_id: '', name: 'Test shop', public_key: '', ticket_prefix: 'EH', allowed_domains: [], client_visibility: 'own', archive_after_days: null }, role: 'member', me: { id: '1', name: 'Olive Owner' } });
      case 'GET board':
        return json({
          columns: [
            { id: COL_NEW, project_id: PID, group_id: null, name: 'New', position: 0, is_done: false },
            { id: COL_DONE, project_id: PID, group_id: null, name: 'Done', position: 1, is_done: true },
          ],
          groups: [],
          types: [{ id: TYPE, key: 'bug', name: 'Bug', icon: null, fields: [] }],
          tickets: [summary],
          total: 1,
          truncated: false,
          prefs: [],
          tags: [],
          ticket_tags: [],
          unread: seen ? [] : [T1],
          comments: [{ ticket_id: T1, total: 3, unread: seen ? 0 : 2 }],
          done_week: 0,
        });
      case 'GET people':
        return json([{ user_id: '1', display_name: 'Olive Owner', role: 'member', email: null }]);
      case `GET tickets/${T1}`:
        return json(current);
      case `POST tickets/${T1}/text`: {
        const b = JSON.parse(raw);
        posted.push({ route, body: b });
        current = { ...current, body: b.body, body_format: b.format, edited_at: '2026-12-01T09:00:00Z' };
        return json(current);
      }
      case `GET tickets/${T1}/comments`:
        return json(comments);
      case `POST tickets/${T1}/comments/add`: {
        const b = JSON.parse(raw);
        posted.push({ route, body: b });
        const files = Array.isArray(b.attachments) && b.attachments.includes(ATT_ID) ? [{ id: ATT_ID, name: 'pay.png', type: 'image/png', size: PNG.length, image: true, uploader_id: '1' }] : [];
        const cid = comments.length === 0 ? COMMENT_ID : `55555555-5555-4555-8555-55555555555${comments.length + 1}`;
        comments = [...comments, { id: cid, ticket_id: T1, author_id: '1', body: b.body, body_format: b.format, visibility: b.visibility, edited_at: null, can_edit: true, can_split: true, created_at: '2026-12-01T09:00:00Z', attachments: files }];
        return send(201, 'application/json', JSON.stringify(comments[comments.length - 1]));
      }
      case `POST tickets/${T1}/attachments`: {
        posted.push({ route, body: { name: u.searchParams.get('name'), type: req.headers['content-type'], nonce: req.headers['x-wp-nonce'] } });
        return send(201, 'application/json', JSON.stringify({ id: ATT_ID, name: 'pay.png', type: 'image/png', size: PNG.length, image: true, uploader_id: '1' }));
      }
      case `GET tickets/${T1}/attachments/${ATT_ID}`:
        return send(200, 'image/png', PNG);
      case `POST tickets/${T1}/title`: {
        const b = JSON.parse(raw);
        posted.push({ route, body: b });
        current = { ...current, title: b.title, edited_at: '2026-12-01T09:00:00Z' };
        return json(current);
      }
      case `POST tickets/${T1}/comments/${COMMENT_ID}/split`: {
        posted.push({ route, body: JSON.parse(raw) });
        const made = { ...detail, id: T2, number: 8, code: '#8', link: 'https://shop.test/?eh=8', title: '', split_from: { id: T1, code: '#7', link: 'https://shop.test/?eh=7' } };
        current = { ...current, split_into: [{ id: T2, code: '#8', link: 'https://shop.test/?eh=8' }] };
        return send(201, 'application/json', JSON.stringify(made));
      }
      case `POST tickets/${T1}/comments/${COMMENT_ID}/update`: {
        const b = JSON.parse(raw);
        posted.push({ route, body: b });
        comments = comments.map((c) => (c.id === COMMENT_ID ? { ...c, body: b.body, body_format: b.format, edited_at: '2026-12-01T09:05:00Z' } : c));
        return json(comments[0]);
      }
      case `GET tickets/${T1}/activity`:
      case `GET tickets/${T1}/mentionable`:
      case 'GET mentions':
      case 'GET notifications':
        return json([]);
      case 'GET notifications/count':
        return json({ count: 0 });
      case 'POST ticket-moves':
        posted.push({ route, body: JSON.parse(raw) });
        return json({ ok: true });
      case 'POST archive-done':
        return json({ archived: 0 });
      case 'GET archived':
        return json(archivedList);
      case `POST tickets/${T3}/archive`: {
        posted.push({ route, body: JSON.parse(raw) });
        archivedList = [];
        return json({ ok: true });
      }
      case `POST tickets/${T1}/review`: {
        const b = JSON.parse(raw);
        posted.push({ route, body: b });
        // What the server answers to the person who pressed it (who gets which button is tested in PHPUnit).
        if (b.decision === 'done') current = { ...current, assignee_id: '1', next_action: 'review', step_by: '1', step_actions: ['handoff', 'done', 'changes', 'close'] };
        if (b.decision === 'handoff') current = { ...current, assignee_id: b.assignee_id, next_action: b.next_action, step_by: '1', step_actions: ['handoff', 'done', 'changes', 'close'] };
        if (b.decision === 'close') current = { ...current, assignee_id: null, next_action: null, step_by: null, column_id: COL_DONE, step_actions: ['handoff'] };
        return json(current);
      }
      case 'POST tickets/create': {
        posted.push({ route, body: JSON.parse(raw) });
        return send(201, 'application/json', JSON.stringify(current));
      }
      case `POST tickets/${T1}/seen`:
        seen = true;
        return json({ ok: true });
      case `GET tickets/${T1}/screenshot`:
        return send(200, 'image/png', PNG);
      case `GET tickets/${T1}/recording`:
        return send(200, 'application/gzip', RECORDING);
      default:
        return send(404, 'application/json', JSON.stringify({ code: 'rest_no_route', message: 'No route', data: { status: 404 } }));
    }
  }
  send(404, 'text/plain', 'not found');
});
await new Promise((r) => server.listen(0, '127.0.0.1', r));
const ORIGIN = `http://localhost:${server.address().port}`;

// ---------------------------------------------------------------- the checks
const failures = [];
const check = (ok, what) => {
  console.log(`${ok ? 'ok  ' : 'FAIL'} ${what}`);
  if (!ok) failures.push(what);
};

// No plugin file carries its own copy of React (the markers Plugin Check looks for).
for (const file of ['eh-dashboard.js', 'eh-widget.js', 'eh-recorder.js', 'eh-player.js']) {
  const text = readFileSync(assets + file, 'utf8');
  const found = [/(['"`])react\.element\1/, /__reactFiber\$|__reactInternalInstance\$/, /__SECRET_INTERNALS_DO_NOT_USE_OR_YOU_WILL_BE_FIRED\s*[:=][^=]/, /_owner\s*:/].filter((re) => re.test(text));
  check(found.length === 0, `${file} does not bundle React`);
}

const browser = await chromium.launch({ executablePath: chrome, headless: true });
try {
  for (const version of ['18', '19']) {
    mode = version;
    apiCalls.length = 0;
    posted.length = 0;
    current = { ...detail, split_into: [] };
    seen = false;
    archivedList = [{ ...summary, id: T3, number: 3, title: 'Old logo request', archived_at: '2026-11-20T10:00:00Z', column_id: COL_DONE }];
    comments = [];
    console.log(`\n-- React ${version} (as WordPress provides it)`);
    const page = await browser.newPage({ viewport: { width: 1300, height: 900 } });
    const errors = [];
    page.on('pageerror', (e) => errors.push(String(e)));
    page.on('response', (r) => {
      if (r.status() >= 400) errors.push(`${r.status()} ${new URL(r.url()).pathname}`);
    });
    page.on('console', (m) => {
      if (m.type() === 'error') errors.push(m.text());
    });
    const outside = [];
    page.on('request', (r) => {
      if (!r.url().startsWith(ORIGIN) && !r.url().startsWith('data:') && !r.url().startsWith('blob:')) outside.push(r.url());
    });
    await page.goto(`${ORIGIN}/wp-admin/admin.php?page=eh-feedback-board`);
    const reactVersion = await page.evaluate(() => window.React?.version ?? '');
    check(reactVersion.startsWith(`${version}.`), `the page's React is ${reactVersion}`);

    // The board draws (inside its Shadow DOM; Playwright's locators look inside it).
    const card = page.getByText('Checkout button does nothing').first();
    await card.waitFor({ timeout: 15000 }).catch(() => null);
    check(await card.isVisible().catch(() => false), 'the board shows the ticket card');
    const heads = await page.evaluate(() => Array.from(document.getElementById('eh-feedback-root')?.shadowRoot?.querySelectorAll('.column-head h2') ?? [], (h) => h.textContent ?? ''));
    check(heads.length === 2 && heads[0].includes('New') && heads[1].includes('Done'), `the board shows its columns (${heads.join(' | ')})`);

    // The card: assignee, comment counts, page; no tech line (it is on the ticket), no Move list.
    const cardInfo = await page.evaluate(() => {
      const li = document.getElementById('eh-feedback-root')?.shadowRoot?.querySelector('.ticket');
      return {
        assignee: li?.querySelector('.ticket-assignee')?.textContent ?? '',
        badge: li?.querySelector('.badge-comments')?.textContent ?? '',
        comments: li?.querySelector('.ticket-comments')?.textContent ?? '',
        tech: li?.querySelector('.ticket-tech')?.textContent ?? '',
        page: li?.querySelector('.ticket-page')?.textContent ?? '',
        selects: li?.querySelectorAll('select').length ?? -1,
      };
    });
    check(cardInfo.assignee === 'Assigned to You', `the card shows who it is assigned to (${cardInfo.assignee})`);
    check(cardInfo.badge.includes('2') && cardInfo.comments.includes('3 comments in all'), `the card shows new and total comments (${cardInfo.comments})`);
    check(cardInfo.tech === '' && cardInfo.page === '/checkout', `the card shows the page and no tech line (${cardInfo.tech} | ${cardInfo.page})`);
    check(cardInfo.selects === 0, 'no Move list on the card');

    // Open the ticket.
    await card.click().catch(() => null);
    const body = page.getByText('I press it and <b>nothing</b> happens').first();
    await body.waitFor({ timeout: 10000 }).catch(() => null);
    check(await body.isVisible().catch(() => false), 'the ticket opens and shows its text (as text, not HTML)');
    check(apiCalls.includes(`GET tickets/${T1}`), 'the ticket was loaded from the REST route');
    const shotOk = await page
      .waitForFunction(
        () => {
          const img = document.getElementById('eh-feedback-root')?.shadowRoot?.querySelector('img[src*="/screenshot"]');
          return Boolean(img && img.complete && img.naturalWidth > 0);
        },
        null,
        { timeout: 10000 },
      )
      .then(() => true)
      .catch(() => false);
    check(shotOk, 'the screenshot shows');

    // Two columns: the conversation in the wide main column; the pictures first in the side column, then settings and details.
    const layout = await page.evaluate(() => {
      const root = document.getElementById('eh-feedback-root')?.shadowRoot;
      const main = root?.querySelector('.tk-main');
      const side = root?.querySelector('.tk-side');
      const order = Array.from(main?.querySelectorAll('h2, h3') ?? [], (h) => h.textContent?.trim() ?? '');
      const sideOrder = Array.from(side?.querySelectorAll('summary, .media-tabs [role="tab"]') ?? [], (h) => h.textContent?.trim() ?? '');
      const m = main?.getBoundingClientRect();
      const sd = side?.getBoundingClientRect();
      return {
        order,
        sideOrder,
        sideRight: Boolean(m && sd && sd.left >= m.right - 1 && sd.width < m.width),
        sideHas: Boolean(side?.querySelector('details[aria-label="History"]')),
        // 0.13.1: the picture first, then the facts as pills the team changes in place; icon buttons
        // and Back to board (top right) in the bar.
        pills: (() => {
          const media = side?.querySelector('.tk-media');
          // 0.13.8: the facts are a label/value list (.tk-grid); the team's lists sit in it.
          const pills = side?.querySelector('.tk-grid');
          const lists = Array.from(pills?.querySelectorAll('select') ?? [], (x) => x.getAttribute('aria-label')).filter((x) => x !== 'Kind');
          return Boolean(media && pills && media.compareDocumentPosition(pills) & Node.DOCUMENT_POSITION_FOLLOWING) && lists.join(',') === 'Column,Priority' && root?.querySelector('.detail-bar [aria-label="Who can see it"], .detail-bar select') !== null;
        })(),
        bar: (() => {
          const panel = root?.querySelector('.detail')?.getBoundingClientRect();
          const back = root?.querySelector('.detail-close')?.getBoundingClientRect();
          const icons = Array.from(root?.querySelectorAll('.detail-bar .icon-btn') ?? [], (b) => b.getAttribute('aria-label'));
          return Boolean(panel && back && panel.right - back.right < 40) && icons.join(',') === 'Copy link,Archive ticket,Delete ticket';
        })(),
        historyOpen: (side?.querySelector('details[aria-label="History"]'))?.hasAttribute('open') ?? true,
        tagsOpen: (side?.querySelector('details.side-fold'))?.hasAttribute('open') ?? true,
      };
    });
    const pos = (t) => layout.order.findIndex((x) => x.startsWith(t));
    check(pos('#7') === 0 && pos('Request') > 0 && pos('Comments') > pos('Request') && pos('Screenshot') === -1, `main column order: title, request, comments (${layout.order.join(' | ')})`);
    check(layout.sideOrder[0] === 'Screenshot' && layout.sideOrder[1] === 'Recording', `the side column starts with the Screenshot / Recording tabs (${layout.sideOrder.join(' | ')})`);
    check(layout.sideRight && layout.sideHas, 'history is in a narrower column on the right');
    check(layout.pills, 'under the picture, the facts are pills the team can change (column, priority); who can see it sits in the top bar');
    check(layout.bar, 'Copy link, Archive and Delete are icon buttons; Back to board is top right');
    check(!layout.historyOpen && !layout.tagsOpen, 'tags and history start folded');

    // The screenshot enlarges with a click on the picture (no separate button); a click outside closes it.
    check(!(await page.getByRole('button', { name: 'Enlarge' }).first().isVisible().catch(() => false)), 'no separate Enlarge buttons');
    await page.locator('.shot-frame').click({ timeout: 5000 }).catch(() => null);
    const shotBig = page.getByRole('dialog', { name: 'Screenshot, full size' });
    check(await shotBig.isVisible().catch(() => false), 'clicking the screenshot enlarges it');
    await shotBig.click({ position: { x: 5, y: 5 } }).catch(() => null);
    check(!(await shotBig.isVisible().catch(() => false)), 'a click outside closes it');

    // The recording sits behind its tab; it loads when shown, then plays by itself from 5 s before the end.
    await page.getByRole('tab', { name: 'Recording' }).click().catch(() => null);
    const timeText = page.locator('.rec-time');
    const loaded = await page
      .waitForFunction(() => /\/ 0:12/.test(document.getElementById('eh-feedback-root')?.shadowRoot?.querySelector('.rec-time')?.textContent ?? ''), null, { timeout: 15000 })
      .then(() => true)
      .catch(() => false);
    check(loaded, `the recording player loads and reports its length (${(await timeText.textContent().catch(() => '')) ?? ''})`);
    const autoplay = await page
      .waitForFunction(
        () => {
          const root = document.getElementById('eh-feedback-root')?.shadowRoot;
          const text = root?.querySelector('.rec-time')?.textContent ?? '';
          const secs = Number(/^0:(\d\d)/.exec(text)?.[1] ?? -1);
          return secs >= 7 && Array.from(root?.querySelectorAll('.rec-bar button') ?? []).some((b) => b.getAttribute('aria-label') === 'Pause');
        },
        null,
        { timeout: 10000 },
      )
      .then(() => true)
      .catch(() => false);
    check(autoplay, `it plays by itself from the last 5 seconds (${(await timeText.textContent().catch(() => '')) ?? ''})`);
    // ... and loops them: after the end it starts again at 0:07 and keeps playing.
    const looped = await page
      .waitForFunction(
        () => {
          const root = document.getElementById('eh-feedback-root')?.shadowRoot;
          const text = root?.querySelector('.rec-time')?.textContent ?? '';
          const secs = Number(/^0:(\d\d)/.exec(text)?.[1] ?? -1);
          const w = window;
          if (secs >= 11) w.__ehSawEnd = true;
          return Boolean(w.__ehSawEnd) && secs >= 7 && secs <= 9 && Array.from(root?.querySelectorAll('.rec-bar button') ?? []).some((b) => b.getAttribute('aria-label') === 'Pause');
        },
        null,
        { timeout: 15000, polling: 100 },
      )
      .then(() => true)
      .catch(() => false);
    check(looped, 'the recording loops its last 5 seconds while on screen');
    const frame = page.frames().find((f) => f.url().includes('/player'));
    const drawn = frame ? await frame.evaluate(() => ({ origin: window.origin, h1: document.getElementById('rt')?.textContent ?? null })).catch(() => null) : null;
    check(drawn !== null && drawn.origin === 'null', 'the player runs sandboxed (empty origin)');
    check(drawn !== null && drawn.h1 === 'Recorded checkout', 'the player draws the recorded page');
    const playBtn = page.locator('.rec-bar button');
    check(await playBtn.isEnabled().catch(() => false), 'the play / pause button is ready');

    // Enlarge: hovering the recording shows the control; the big view keeps the same sandboxed player; Escape closes it.
    await page.locator('.rec-inline').hover().catch(() => null);
    const enlarge = page.getByRole('button', { name: 'Enlarge' });
    check(await enlarge.isVisible().catch(() => false), 'hovering the recording shows Enlarge');
    await enlarge.click({ timeout: 5000 }).catch(() => null);
    const recBig = page.getByRole('dialog', { name: 'Screen recording, enlarged' });
    check(await recBig.isVisible().catch(() => false), 'Enlarge opens the recording big');
    check((await page.locator('iframe.rec-frame').count()) === 1 && (await page.locator('iframe.rec-frame').getAttribute('sandbox')) === 'allow-scripts', 'still one player, still sandboxed (allow-scripts only)');
    check(await page.locator('.rec-bar button').isEnabled().catch(() => false), 'playback controls work in the big view');
    await page.keyboard.press('Escape');
    check(!(await recBig.isVisible().catch(() => false)), 'Escape closes the big recording');
    check(await page.locator('.detail').isVisible().catch(() => false), 'and leaves the ticket open');

    await page.getByRole('tab', { name: 'Screenshot' }).click().catch(() => null);
    const shadowCount = (sel) => page.evaluate((x) => document.getElementById('eh-feedback-root')?.shadowRoot?.querySelectorAll(x).length ?? 0, sel);

    // Editing the request with the rich-text box: typed words, Bold from the toolbar, Save.
    await page.getByRole('button', { name: 'Edit the request' }).click({ timeout: 5000 }).catch(() => null);
    const box = page.locator('#edit-ticket-text');
    await box.waitFor({ timeout: 5000 }).catch(() => null);
    await box.click().catch(() => null);
    await page.keyboard.press('Control+A');
    await page.keyboard.type('Pay button is ');
    await page.getByRole('button', { name: 'Bold', exact: true }).first().click().catch(() => null);
    await page.keyboard.type('dead');
    await page.getByRole('button', { name: 'Bold', exact: true }).first().click().catch(() => null);
    await page.keyboard.type(' again');
    await page.locator('.tk-request').getByRole('button', { name: 'Save', exact: true }).click().catch(() => null);
    await page.waitForTimeout(500);
    const textEdit = posted.find((p) => p.route === `POST tickets/${T1}/text`);
    check(textEdit?.body?.body === 'Pay button is **dead** again' && textEdit?.body?.format === 'md', `the edit is saved as rich text (${JSON.stringify(textEdit?.body ?? null)})`);
    const strong = await page.evaluate(() => document.getElementById('eh-feedback-root')?.shadowRoot?.querySelector('.tk-request strong')?.textContent ?? '');
    check(strong === 'dead', 'the saved text shows in bold');
    check(await page.locator('.tk-request').getByText(/^Edited /).isVisible().catch(() => false), 'the ticket says it was edited');

    // A comment with a list, posted; then edited.
    await page.locator('#new-comment').click().catch(() => null);
    await page.keyboard.type('Steps:');
    await page.keyboard.press('Enter');
    await page.locator('.tk-comments').getByRole('button', { name: 'Bulleted list' }).click().catch(() => null);
    await page.keyboard.type('open cart');
    await page.keyboard.press('Enter');
    await page.keyboard.type('press pay');
    await page.getByRole('button', { name: 'Post comment' }).click().catch(() => null);
    await page.waitForTimeout(500);
    const added = posted.find((p) => p.route === `POST tickets/${T1}/comments/add`);
    check(added?.body?.format === 'md' && added?.body?.body === 'Steps:\n- open cart\n- press pay', `the comment is posted as rich text (${JSON.stringify(added?.body?.body ?? null)})`);
    check((await shadowCount('.comments ul li')) === 2, 'the comment shows its list');
    // 0.14.0: each comment also has Reply; pick its Edit link by name.
    await page.locator('.comment').first().hover().catch(() => null);
    await page.getByRole('button', { name: /^Edit the comment from/ }).first().click({ timeout: 5000 }).catch(() => null);
    const ebox = page.locator(`#edit-${COMMENT_ID}`);
    await ebox.waitFor({ timeout: 5000 }).catch(() => null);
    await page.keyboard.press('Control+End');
    await page.keyboard.press('Enter');
    await page.keyboard.press('Enter');
    await page.keyboard.type('Thanks');
    await page.locator('.comment-edit').getByRole('button', { name: 'Save', exact: true }).click().catch(() => null);
    await page.waitForTimeout(500);
    const changed = posted.find((p) => p.route === `POST tickets/${T1}/comments/${COMMENT_ID}/update`);
    check(changed?.body?.format === 'md' && /Thanks$/.test(changed?.body?.body ?? ''), `the comment edit is saved (${JSON.stringify(changed?.body?.body ?? null)})`);
    check(await page.locator('.comment').getByText(/edited/).first().isVisible().catch(() => false), 'the comment says it was edited');

    // Attachments (0.13.0): a picture goes into the comment and is shown from the protected route.
    await page.locator('.tk-comments input[type=file][accept*="image/png"]').first().setInputFiles({ name: 'pay.png', mimeType: 'image/png', buffer: PNG }).catch(() => null);
    await page.waitForTimeout(500);
    const up = posted.find((p) => p.route === `POST tickets/${T1}/attachments`);
    check(up?.body?.name === 'pay.png' && up?.body?.type === 'image/png' && /^n0nce/.test(up?.body?.nonce ?? ''), `the picture is uploaded with its type and the nonce (${JSON.stringify(up?.body ?? null)})`);
    check((await shadowCount('#new-comment img[data-eh-att]')) === 1, 'the picture shows in the comment box');
    await page.getByRole('button', { name: 'Post comment' }).click().catch(() => null);
    await page.waitForTimeout(500);
    const withPic = posted.filter((p) => p.route === `POST tickets/${T1}/comments/add`).pop();
    check(JSON.stringify(withPic?.body?.attachments) === JSON.stringify([ATT_ID]) && withPic?.body?.body === `![pay.png](eh-att:${ATT_ID})`, `the comment sends the picture (${JSON.stringify(withPic?.body ?? null)})`);
    const picOk = await page.evaluate(
      (id) => {
        const img = document.getElementById('eh-feedback-root')?.shadowRoot?.querySelector(`.comments .rich-text img`);
        return Boolean(img && img.getAttribute('src')?.includes(`/attachments/${id}`) && img.complete && img.naturalWidth > 0);
      },
      ATT_ID,
    );
    check(picOk, 'the posted picture loads from the protected route');

    // The title can be edited.
    await page.getByRole('button', { name: 'Edit the title' }).click({ timeout: 5000 }).catch(() => null);
    await page.locator('#edit-ticket-title').fill('Pay button dead on checkout').catch(() => null);
    await page.locator('.tk-title-edit').getByRole('button', { name: 'Save', exact: true }).click().catch(() => null);
    await page.waitForTimeout(400);
    const titled = posted.find((p) => p.route === `POST tickets/${T1}/title`);
    check(titled?.body?.title === 'Pay button dead on checkout', `the title edit is saved (${JSON.stringify(titled?.body ?? null)})`);
    check(await page.locator('#ticket-title').getByText('Pay button dead on checkout').isVisible().catch(() => false), 'the new title shows');

    // A new request inside a comment becomes its own ticket, and both are linked.
    check(!(await page.getByText(/New request\? Make it its own ticket/).isVisible().catch(() => false)), 'the old "New request?" hint is gone (ticket cleanup)');
    page.once('dialog', (d) => void d.accept());
    await page.locator('.comment').getByRole('button', { name: 'New ticket from this' }).first().click({ timeout: 5000 }).catch(() => null);
    await page.waitForTimeout(600);
    check(posted.some((p) => p.route === `POST tickets/${T1}/comments/${COMMENT_ID}/split`), 'the split was sent');
    check(await page.getByText('Made #8 from the comment.').isVisible().catch(() => false), 'it says which ticket was made');
    check(await page.locator('.tk-split-note').getByText('#8').isVisible().catch(() => false), 'the old ticket shows "Split into #8"');

    // Handoffs (0.12.0): "Ready for action by You: fix it" -> Done (with a note) -> back to decide -> hand off -> close.
    await page.locator('#ticket-title').scrollIntoViewIfNeeded().catch(() => null);
    // 0.14.2: the box shows the task and the person (a name tag); read them back as one line.
    const line = async () => {
      const who = (await page.locator('.next-who').textContent({ timeout: 1500 }).catch(() => '')) ?? '';
      const what = (await page.locator('.next-what').textContent({ timeout: 1500 }).catch(() => '')) ?? '';
      // Closed: no facts, one line ("Closed. Nothing left to do.").
      if (!who && !what) return ((await page.locator('.next-line').textContent({ timeout: 1500 }).catch(() => '')) ?? '').trim();
      return `Ready for action by ${who}: ${what.toLowerCase()}`;
    };
    check((await line()) === 'Ready for action by You: fix', `the next step says who and what (${await line()})`);
    await page.getByRole('button', { name: 'Ready for review' }).click().catch(() => null);
    await page.getByLabel('Note (optional)').fill('Fixed the click handler.').catch(() => null);
    await page.getByRole('button', { name: 'Ready for review' }).click().catch(() => null);
    await page.waitForTimeout(400);
    const done = posted.find((p) => p.route === `POST tickets/${T1}/review` && p.body.decision === 'done');
    check(done?.body?.comment === 'Fixed the click handler.', `Done sends the note (${JSON.stringify(done?.body ?? null)})`);
    check((await line()) === 'Ready for action by You: review', `finished work comes back to review (${await line()})`);
    check(!(await page.getByRole('button', { name: 'Done ✓' }).isVisible().catch(() => false)), 'reviewing your own hand-back has no Done: close it or reassign it');
    await page.getByRole('button', { name: 'Reassign…' }).click().catch(() => null);
    check((await page.getByLabel('Assign to').inputValue().catch(() => '')) !== '', 'Reassign starts from who has it now');
    await page.getByLabel('Assign to').selectOption('').catch(() => null);
    await page.locator('.next-form').getByRole('button', { name: 'Assign', exact: true }).click().catch(() => null);
    check(await page.getByText('Pick who it goes to.').isVisible().catch(() => false), 'a handoff needs a person');
    await page.getByLabel('Assign to').selectOption('1').catch(() => null);
    await page.locator('.next-form select').nth(1).selectOption('review').catch(() => null); // the "To do" list
    await page.locator('.next-form').getByRole('button', { name: 'Assign', exact: true }).click().catch(() => null);
    await page.waitForTimeout(400);
    const handed = posted.find((p) => p.route === `POST tickets/${T1}/review` && p.body.decision === 'handoff');
    check(handed?.body?.assignee_id === '1' && handed?.body?.next_action === 'review', `the handoff sends who and what (${JSON.stringify(handed?.body ?? null)})`);
    check((await line()) === 'Ready for action by You: review', `the new step shows (${await line()})`);
    await page.getByRole('button', { name: 'Close ticket' }).click().catch(() => null);
    await page.waitForTimeout(400);
    check(posted.some((p) => p.route === `POST tickets/${T1}/review` && p.body.decision === 'close'), 'Close was sent');
    check((await line()) === 'Closed. Nothing left to do.', `closed says so (${await line()})`);

    // Pasting never brings markup in: only the words.
    await page.locator('#new-comment').click().catch(() => null);
    await page.evaluate(() => {
      const target = document.getElementById('eh-feedback-root')?.shadowRoot?.getElementById('new-comment');
      const data = new DataTransfer();
      data.setData('text/html', '<img src=x onerror="window.__pwned=1"><b>loud</b>');
      data.setData('text/plain', 'just words');
      target?.dispatchEvent(new ClipboardEvent('paste', { clipboardData: data, bubbles: true, cancelable: true }));
    });
    await page.waitForTimeout(200);
    const pasted = await page.evaluate(() => {
      const target = document.getElementById('eh-feedback-root')?.shadowRoot?.getElementById('new-comment');
      return { text: target?.textContent ?? '', markup: target?.querySelector('img, b') !== null, pwned: Boolean(window.__pwned) };
    });
    check(pasted.text === 'just words' && !pasted.markup && !pasted.pwned, `paste brings only the words (${JSON.stringify(pasted)})`);

    // Back on the board, the new-comments badge is gone (opening the ticket counts as reading it).
    await page.getByRole('button', { name: '← Back to board' }).click().catch(() => null);
    await page.waitForTimeout(300);
    const badgeAfter = await page.evaluate(() => document.getElementById('eh-feedback-root')?.shadowRoot?.querySelectorAll('.badge-comments').length ?? -1);
    check(badgeAfter === 0, 'after opening the ticket the new-comments badge is gone');

    // The frame (design review 2026-12-01): no sidebar; logo + view tabs on top, one stats line,
    // one "+ Filter" button (pages are a filter there), the coffee note at the bottom.
    const frame3 = await page.evaluate(() => {
      const root = document.getElementById('eh-feedback-root')?.shadowRoot;
      const coffee = root?.querySelector('.board-foot .coffee');
      return {
        side: root?.querySelector('.eh-side') !== null,
        logo: root?.querySelector('.eh-top .eh-logo')?.textContent ?? '',
        nav: Array.from(root?.querySelectorAll('.view-tabs .view-tab > span:not(.nav-count)') ?? [], (n) => n.textContent),
        coffeeNote: coffee !== null && coffee?.querySelector('form, button') == null,
        stats: root?.querySelector('.stats-line')?.textContent ?? '',
        chips: Array.from(root?.querySelectorAll('.chip-add') ?? [], (n) => n.textContent),
        font: getComputedStyle(root?.querySelector('.eh-app, .eh-shell') ?? document.body).fontFamily,
      };
    });
    check(!frame3.side && frame3.logo === 'eh?' && frame3.nav.join(',') === 'Board,List,Archive', `top bar: logo and view tabs, no sidebar (${frame3.nav.join(', ')})`);
    check(frame3.coffeeNote, 'the coffee note is at the bottom, one message, no Dismiss (0.15.4)');
    check(/open/.test(frame3.stats) && /overdue/.test(frame3.stats) && !/Done this week/.test(frame3.stats) && frame3.chips.join(',') === '+ Filter', `one stats line and one filter button (${frame3.stats} | ${frame3.chips.join(', ')})`);
    await page.getByRole('button', { name: '+ Filter' }).click().catch(() => null);
    const kinds = await page.evaluate(() => Array.from(document.getElementById('eh-feedback-root')?.shadowRoot?.querySelector('select[aria-label="Filter by"]')?.options ?? [], (o) => o.value));
    check(kinds.includes('page') && kinds.includes('due'), `"+ Filter" offers Page and the other filters (${kinds.join(', ')})`);
    // Pick a filter the way a person does: kind, then value; the board shows only matching tickets.
    const cardsNow = () => page.evaluate(() => document.getElementById('eh-feedback-root')?.shadowRoot?.querySelectorAll('.board .ticket').length ?? -1);
    const before = await cardsNow();
    await page.locator('select[aria-label="Filter by"]').selectOption('priority').catch(() => null);
    await page.locator('select[aria-label="Priority"]').selectOption('low').catch(() => null);
    await page.waitForTimeout(300);
    const chip = await page.locator('.chip-on').first().textContent().catch(() => '');
    const after = await cardsNow();
    check(/Priority: Low/.test(chip ?? '') && before > 0 && after === 0, `a priority filter is applied and hides other tickets (chip "${chip}", ${before} -> ${after} cards)`);
    await page.getByRole('button', { name: 'Clear filters' }).click().catch(() => null);
    await page.waitForTimeout(200);
    check((await cardsNow()) === before, 'Clear filters shows them again');
    // Sort by priority from the "Sort" list next to the filters.
    await page.locator('.sort-pick select').selectOption('priority').catch(() => null);
    await page.waitForTimeout(200);
    check(/sort=priority/.test(await page.evaluate(() => window.location.hash)), 'Sort: Priority is applied (and kept in the link)');
    await page.locator('.sort-pick select').selectOption('manual').catch(() => null);
    // "+ New ticket": only a title needed; team only unless chosen; it opens when made.
    await page.getByRole('button', { name: '+ New ticket' }).click().catch(() => null);
    await page.getByLabel('Title', { exact: true }).fill('Update the footer year').catch(() => null);
    await page.locator('#nt-priority').selectOption('high').catch(() => null);
    await page.getByRole('button', { name: 'Make ticket' }).click().catch(() => null);
    await page.waitForTimeout(500);
    const made = posted.find((p) => p.route === 'POST tickets/create');
    check(made?.body?.title === 'Update the footer year' && made.body.priority === 'high' && made.body.visibility === 'members', `"+ New ticket" sends the title, priority and Team only (${JSON.stringify(made?.body ?? null)})`);
    check(await page.locator('aside.detail').isVisible().catch(() => false), 'the new ticket opens');
    // 0.13.1: a click on the board next to the panel closes it.
    const panelLeft = await page.evaluate(() => document.getElementById('eh-feedback-root')?.shadowRoot?.querySelector('.detail')?.getBoundingClientRect().left ?? 0);
    check(panelLeft > 40, `there is board to click next to the panel (${panelLeft}px)`);
    await page.mouse.click(Math.max(5, panelLeft - 20), 400);
    await page.waitForTimeout(200);
    check(!(await page.locator('aside.detail').isVisible().catch(() => false)), 'a click next to the panel closes the ticket');
    if (await page.locator('aside.detail').isVisible().catch(() => false)) await page.getByRole('button', { name: '← Back to board' }).click().catch(() => null);
    await page.waitForTimeout(300);
    const fontsOk = await page.evaluate(async () => {
      await document.fonts.ready;
      return document.fonts.check('600 14px "Eh Inter"') && document.fonts.check('700 11px "Eh Mono"');
    });
    check(fontsOk && /Eh Inter/.test(frame3.font), `the bundled fonts load and are used (${frame3.font})`);

    // The archive: archived tickets, search, Unarchive.
    await page.locator('.view-tab', { hasText: 'Archive' }).click().catch(() => null);
    const old = page.getByText('Old logo request');
    await old.waitFor({ timeout: 5000 }).catch(() => null);
    check(await old.isVisible().catch(() => false), 'the Archive view lists archived tickets');
    await page.getByLabel('Search the archive').fill('nothing like this').catch(() => null);
    check(!(await old.isVisible().catch(() => false)), 'searching the archive narrows it');
    await page.getByLabel('Search the archive').fill('logo').catch(() => null);
    await page.getByRole('button', { name: 'Unarchive #3' }).click().catch(() => null);
    await page.waitForTimeout(400);
    check(posted.some((p) => p.route === `POST tickets/${T3}/archive` && p.body.archived === false), 'Unarchive brings it back');

    // Dragging a card to another column, dropped low in that column (not on a card), moves it.
    await page.locator('.view-tab', { hasText: 'Board' }).click().catch(() => null);
    await page.waitForTimeout(300);
    const dragCard = page.locator('.ticket').first();
    const doneCol = page.locator('section.column[aria-label^="Done,"]');
    const doneBox = await doneCol.boundingBox().catch(() => null);
    await dragCard.dragTo(doneCol, { targetPosition: { x: 40, y: Math.max(60, (doneBox?.height ?? 200) - 30) } }).catch((e) => console.log('drag error', String(e)));
    await page.waitForTimeout(400);
    const moved = posted.find((p) => p.route === 'POST ticket-moves');
    check(moved?.body?.moves?.[0]?.column_id === COL_DONE, `dragging a card into another column moves it (${JSON.stringify(moved?.body ?? null)}; column ${Math.round(doneBox?.height ?? 0)}px high)`);

    check(errors.length === 0, `no errors in the page (${errors.join(' | ')})`);
    check(outside.length === 0, `no request left the test site (${outside.join(', ')})`);
    await page.close();
  }
} finally {
  await browser.close();
  server.close();
}
if (failures.length) {
  console.error(`\n${failures.length} check(s) failed.`);
  process.exit(1);
}
console.log('\nBoard check passed (React 18 and 19).');
