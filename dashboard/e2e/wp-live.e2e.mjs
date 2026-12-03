// Click-through of the board in a REAL WordPress (CI job `wp-e2e`): the plugin zip installed in a
// throwaway WordPress + MySQL, test people and tickets from wp-plugin/tests/e2e/seed.php, then a
// real Chrome logs in as a team member and as a client and uses the board like a person would.
//
//   WP_URL=http://localhost:8080 EH_E2E_PASS=... node dashboard/e2e/wp-live.e2e.mjs
//
// Needs the seed (tickets #1-#15, users "tara" = team, "cleo" = client). Every check prints
// ok / FAIL; screenshots (desktop and phone width) go to E2E_OUT for a human to look at.
// board.e2e.mjs covers the same screens against a fake server (React 18 + 19, recordings);
// this one proves the real server, permissions and data agree with them.
import { existsSync, mkdirSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { chromium } from 'playwright-core';

const WP = (process.env.WP_URL || 'http://localhost:8080').replace(/\/$/, '');
const PASS = process.env.EH_E2E_PASS || '';
const OUT = process.env.E2E_OUT || join(tmpdir(), 'eh-e2e');
mkdirSync(OUT, { recursive: true });
const chrome =
  process.env.CHROME_PATH ||
  ['/usr/bin/google-chrome', '/usr/bin/chromium', 'C:/Program Files/Google/Chrome/Application/chrome.exe', '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome'].find((p) => existsSync(p));
if (!chrome || !PASS) {
  console.error('Set CHROME_PATH (if Chrome is not in the usual place) and EH_E2E_PASS.');
  process.exit(1);
}
const BOARD = `${WP}/wp-admin/admin.php?page=eh-feedback-board`;

// ---------------------------------------------------------------- helpers
const failures = [];
const notes = [];
const check = (ok, what) => {
  console.log(`${ok ? 'ok  ' : 'FAIL'} ${what}`);
  if (!ok) failures.push(what);
};
const note = (what) => {
  console.log(`note ${what}`);
  notes.push(what);
};
/** Runs one part; a crash in it fails that part and the rest still run. */
async function part(name, fn) {
  console.log(`\n-- ${name}`);
  try {
    await fn();
  } catch (e) {
    check(false, `${name}: ${String(e).split('\n')[0]}`);
  }
}
const soon = (locator, timeout = 10000) =>
  locator
    .first()
    .waitFor({ timeout })
    .then(() => true)
    .catch(() => false);
const shot = (page, name) => page.screenshot({ path: join(OUT, `${name}.png`), fullPage: true }).catch(() => null);

function watch(page, who) {
  const errors = [];
  // A script error counts only when it can be ours: WordPress' own scripts (wp-includes, wp-admin,
  // themes) are logged as a note with where they came from, not failed on.
  page.on('pageerror', (e) => {
    const where = (String(e.stack ?? '').match(/https?:\/\/[^\s)]+/) ?? [''])[0].replace(WP, '');
    const core = /^\/(wp-includes|wp-admin\/js|wp-content\/themes)\//.test(where) && !where.includes('eh-feedback');
    if (core) console.log(`note: WordPress script error, not ours (${who}: ${String(e)} at ${where})`);
    else errors.push(`${who}: ${String(e)}${where ? ` at ${where}` : ''}`);
  });
  page.on('console', (m) => {
    if (m.type() === 'error') errors.push(`${who}: console: ${m.text()}`);
  });
  page.on('response', (r) => {
    const url = r.url();
    if (r.status() >= 400 && url.includes('eh-feedback')) errors.push(`${who}: ${r.status()} ${url.replace(WP, '')}`);
  });
  return errors;
}

async function login(browser, user, viewport = { width: 1300, height: 900 }) {
  const context = await browser.newContext({ viewport });
  const page = await context.newPage();
  await page.goto(`${WP}/wp-login.php`);
  await page.fill('#user_login', user);
  await page.fill('#user_pass', PASS);
  await Promise.all([page.waitForURL(/wp-admin/, { timeout: 30000 }), page.click('#wp-submit')]);
  return { context, page };
}

async function openBoard(page) {
  await page.goto(BOARD);
  await page.locator('section.column').first().waitFor({ timeout: 20000 });
}

const card = (page, title) => page.locator('.ticket', { hasText: title });
const cardCount = (page) => page.locator('.board .ticket').count();

async function openTicket(page, title) {
  await card(page, title).first().click();
  await page.locator('#ticket-title', { hasText: title }).waitFor({ timeout: 10000 });
}

async function backToBoard(page) {
  await page.getByRole('button', { name: '← Back to board' }).click();
  await page.locator('aside.detail').waitFor({ state: 'detached', timeout: 5000 }).catch(() => null);
}

/** The Next step box as one line: "<who> / <what>", or the closed text. */
async function stepLine(page) {
  const who = (await page.locator('.next-who').textContent({ timeout: 2000 }).catch(() => '')) ?? '';
  const what = (await page.locator('.next-what').textContent({ timeout: 2000 }).catch(() => '')) ?? '';
  if (!who && !what) return (await page.locator('.next-line').textContent({ timeout: 2000 }).catch(() => '')) ?? '';
  return `${who.trim()} / ${what.trim()}`;
}

async function postComment(page, text, visibility) {
  await page.locator('#new-comment').click();
  await page.keyboard.type(text);
  if (visibility) await page.locator('#comment-vis').selectOption(visibility);
  await page.getByRole('button', { name: 'Post comment' }).click();
  return soon(page.locator('.tk-comments .comment', { hasText: text }));
}

/** Reply to the comment (or step card) `li`, with an optional "who can see it". */
async function reply(page, li, text, visibility) {
  await li.hover();
  await li.locator(':scope > .comment-head button', { hasText: 'Reply' }).click();
  const box = page.locator('[id^="reply-"][contenteditable]');
  await box.waitFor({ timeout: 5000 });
  await box.click();
  await page.keyboard.type(text);
  if (visibility) await page.locator('select[id^="reply-vis-"]').selectOption(visibility);
  await page.getByRole('button', { name: 'Post reply' }).click();
  return soon(page.locator('.comment-replies .comment', { hasText: text }));
}

/** A REST call from inside the board page, with the board's own nonce (as the app makes it). */
// The board's REST root + nonce, remembered per page from the last page that had the board on it
// (a page that shows nothing, like a client's ?eh=<team ticket>, has no config to read).
const restCfg = new WeakMap();
const rest = async (page, path, init = {}) => {
  const res = await page.evaluate(
    async ({ path, init, known }) => {
      const el = document.getElementById('eh-feedback-dashboard-config');
      const cfg = el ? JSON.parse(el.textContent ?? '{}') : known;
      if (!cfg?.root) throw new Error('no board config on this page');
      const url = cfg.root.includes('?') ? `${cfg.root}${path.replace('?', '&')}` : `${cfg.root}${path}`;
      const r = await fetch(url, { ...init, headers: { 'X-WP-Nonce': cfg.nonce, 'Content-Type': 'application/json' }, credentials: 'same-origin' });
      return { status: r.status, body: await r.text(), cfg: { root: cfg.root, nonce: cfg.nonce } };
    },
    { path, init, known: restCfg.get(page) ?? null },
  );
  restCfg.set(page, res.cfg);
  return { status: res.status, body: res.body };
};

/** Wider than the screen? (a phone has to scroll sideways). */
const overflow = (page) => page.evaluate(() => Math.max(document.documentElement.scrollWidth, document.body.scrollWidth) - window.innerWidth);

// ---------------------------------------------------------------- the run
const TEAM_NOTE = 'Team-only note: client must not see this';
const CLIENT_NOTE = 'Hello Cleo, we are looking at it';
const TEAM_REPLY = 'Team-only reply under the client comment';
const CLIENT_REPLY = 'Reply for Cleo too';
const STEP_REPLY = 'Reply under the step card';

const browser = await chromium.launch({ executablePath: chrome, headless: true });
const allErrors = [];
try {
  const { context: teamCtx, page } = await login(browser, 'tara');
  const errors = watch(page, 'team');

  await part('Board opens', async () => {
    await openBoard(page);
    const heads = await page.locator('section.column').evaluateAll((els) => els.map((e) => e.getAttribute('aria-label') ?? ''));
    check(heads.length === 4 && /^New,/.test(heads[0]) && /^Done,/.test(heads[3]), `four columns (${heads.join(' | ')})`);
    check((await cardCount(page)) === 15, `the team sees all 15 tickets (${await cardCount(page)})`);
    await shot(page, 'team-board');
  });

  await part('Who has what ("You 3" -> ?assignee=me)', async () => {
    const group = page.getByRole('group', { name: 'Who has what' });
    const labels = (await group.locator('button').allTextContents()).map((t) => t.replace(/\s+/g, ' ').trim());
    check(labels[0] === 'You 3', `the first button is me with my open tickets (${labels.join(', ')})`);
    await group.locator('button', { hasText: 'You' }).click();
    await page.waitForFunction(() => /assignee=me/.test(location.hash));
    const titles = (await page.locator('.board .ticket').allTextContents()).map((t) => /Seed ticket \d+/.exec(t)?.[0]).sort();
    check(titles.join(',') === 'Seed ticket 2,Seed ticket 3,Seed ticket 4', `only my three tickets show (${titles.join(', ')})`);
    check((await group.locator('button[aria-pressed="true"]').count()) === 1, 'the pressed button looks pressed');
    await group.locator('button', { hasText: 'You' }).click();
    await page.waitForFunction(() => !/assignee=/.test(location.hash));
    check((await cardCount(page)) === 15, 'a second click shows every ticket again');
    await openBoard(page);
  });

  await part('Filters', async () => {
    await page.getByRole('button', { name: '+ Filter' }).click();
    await page.locator('select[aria-label="Filter by"]').selectOption('priority');
    await page.locator('select[aria-label="Priority"]').selectOption('high');
    await page.waitForTimeout(300);
    const titles = (await page.locator('.board .ticket').allTextContents()).map((t) => /Seed ticket \d+/.exec(t)?.[0]);
    check(titles.join(',') === 'Seed ticket 2', `Priority: High shows only the high one (${titles.join(', ')})`);
    await page.getByRole('button', { name: 'Clear filters' }).click();
    await page.waitForTimeout(300);
    check((await cardCount(page)) === 15, 'Clear filters shows all again');
  });

  await part('Ticket #2: reply under a step card, then Next step (Mark done, Reassign)', async () => {
    await openTicket(page, 'Seed ticket 2');
    await shot(page, 'team-ticket-2');
    check((await stepLine(page)) === 'You / Fix', `Next step: assigned to me, to fix (${await stepLine(page)})`);
    const step = page.locator('.tk-comments li.comment-marker').first();
    check(await soon(step), 'the handoff shows as a step card in the comments');
    check(await reply(page, step, STEP_REPLY), 'a reply under the step card posts and shows under it');

    await page.getByRole('button', { name: 'Ready for review' }).click();
    await page.getByLabel('Note (optional)').fill('Fixed in the test.');
    await page.getByRole('button', { name: 'Ready for review' }).click();
    await page.waitForFunction(() => /review/i.test(document.getElementById('eh-feedback-root')?.shadowRoot?.querySelector('.next-what')?.textContent ?? ''), null, { timeout: 10000 }).catch(() => null);
    const afterDone = await stepLine(page);
    check(/review/i.test(afterDone) && !afterDone.startsWith('You'), `Ready for review sends it back to whoever assigned it, to review (${afterDone})`);
    const notice = (await page.locator('.next-notice').textContent({ timeout: 3000 }).catch(() => '')) ?? '';
    check(/^Sent to .+: Decide\.$/.test(notice), `it says where the ticket went (${notice})`);
    check(await soon(page.locator('.tk-comments .comment', { hasText: 'Fixed in the test.' })), 'the done note shows in the comments');

    await page.getByRole('button', { name: /^(Reassign…|Assign…)$/ }).click();
    await page.locator('.next-form select').first().selectOption({ label: 'Tara Team (you)' });
    await page.locator('.next-form select').nth(1).selectOption('fix');
    await page.locator('.next-form button[type="submit"]').click();
    await page.waitForFunction(() => /^You$/.test(document.getElementById('eh-feedback-root')?.shadowRoot?.querySelector('.next-who')?.textContent?.trim() ?? ''), null, { timeout: 10000 }).catch(() => null);
    check((await stepLine(page)) === 'You / Fix', `Reassign puts it back on me (${await stepLine(page)})`);
    await backToBoard(page);
  });

  await part('Ticket #3: Close ticket', async () => {
    await openTicket(page, 'Seed ticket 3');
    await page.getByRole('button', { name: 'Close ticket' }).click();
    await page.getByRole('button', { name: 'Yes, close it' }).click();
    await page.waitForFunction(() => /Closed/.test(document.getElementById('eh-feedback-root')?.shadowRoot?.querySelector('.next-step')?.textContent ?? ''), null, { timeout: 10000 }).catch(() => null);
    check(/Closed\. Nothing left to do\./.test(await stepLine(page)), `closed says so (${await stepLine(page)})`);
    await backToBoard(page);
    const inDone = await page.locator('section.column[aria-label^="Done,"] .ticket', { hasText: 'Seed ticket 3' }).count();
    check(inDone === 1, 'a closed ticket sits in Done on the board');
  });

  await part("Ticket #1 (the client's): comments, replies, assign to the client", async () => {
    await openTicket(page, 'Client: the banner is blurry');
    check(await postComment(page, TEAM_NOTE, 'members'), 'a team-only comment posts');
    check(await postComment(page, CLIENT_NOTE, 'client'), 'a "Team and client" comment posts');
    const teamLi = page.locator('.tk-comments li.comment', { hasText: TEAM_NOTE }).first();
    check(/team only/.test((await teamLi.textContent()) ?? ''), 'the team-only comment says "team only"');
    const clientLi = page.locator('.tk-comments li.comment', { hasText: CLIENT_NOTE }).first();
    check(await reply(page, clientLi, CLIENT_REPLY, 'client'), 'a reply for the client posts under the comment');
    check(await reply(page, clientLi, TEAM_REPLY, 'members'), 'a team-only reply posts under the same comment');
    await page.getByRole('button', { name: /^(Reassign…|Assign…)$/ }).click();
    await page.locator('.next-form select').first().selectOption({ label: 'Cleo Client (client)' });
    await page.locator('.next-form select').nth(1).selectOption('review');
    await page.locator('.next-form button[type="submit"]').click();
    await page.waitForFunction(() => /Cleo/.test(document.getElementById('eh-feedback-root')?.shadowRoot?.querySelector('.next-who')?.textContent ?? ''), null, { timeout: 10000 }).catch(() => null);
    check(/^Cleo Client \/ Review/.test(await stepLine(page)), `assigned to the client to review (${await stepLine(page)})`);
    await shot(page, 'team-ticket-1');
    await backToBoard(page);
  });

  await part('+ New ticket', async () => {
    await page.getByRole('button', { name: '+ New ticket' }).click();
    await page.locator('#nt-name').fill('Made by the browser test');
    await page.getByRole('button', { name: 'Make ticket' }).click();
    check(await soon(page.locator('#ticket-title', { hasText: 'Made by the browser test' })), 'the new ticket opens');
    const hash = await page.evaluate(() => location.hash);
    check(hash === '#/t/16', `the address is the new number (${hash})`);
    await backToBoard(page);
    check(await soon(card(page, 'Made by the browser test')), 'it is on the board');
  });

  await part('Move a ticket between columns (drag)', async () => {
    const target = page.locator('section.column[aria-label^="In progress,"]');
    const box = await target.boundingBox();
    await card(page, 'Seed ticket 5').first().dragTo(target, { targetPosition: { x: 40, y: Math.max(60, (box?.height ?? 200) - 30) } });
    await page.waitForTimeout(800);
    await openBoard(page); // From the server again: the move was saved.
    const moved = await page.locator('section.column[aria-label^="In progress,"] .ticket', { hasText: 'Seed ticket 5' }).count();
    check(moved === 1, 'after a reload, the dragged ticket is in "In progress"');
  });

  await part('Deep link ?eh=15', async () => {
    await page.goto(`${WP}/?eh=15`);
    const opened = await soon(page.locator('#ticket-title', { hasText: 'Seed ticket 15' }), 20000);
    check(opened, `?eh=15 opens ticket #15 (${page.url().replace(WP, '')})`);
  });

  await part('Phone width (390 px), team', async () => {
    const { context, page: phone } = await login(browser, 'tara', { width: 390, height: 844 });
    const phoneErrors = watch(phone, 'team phone');
    await openBoard(phone);
    await shot(phone, 'phone-team-board');
    const wide = await overflow(phone);
    if (wide > 2) note(`phone: the board page is ${wide}px wider than the screen (sideways scroll)`);
    await phone.goto(`${BOARD}#/t/1`);
    await soon(phone.locator('#ticket-title'), 15000);
    await shot(phone, 'phone-team-ticket');
    const wideT = await overflow(phone);
    if (wideT > 2) note(`phone: the open ticket is ${wideT}px wider than the screen`);
    const nb = await phone.locator('.next-buttons button, .next-step button').first().boundingBox().catch(() => null);
    if (nb && nb.x + nb.width > 390) note('phone: a Next step button sticks out past the right edge');
    allErrors.push(...phoneErrors);
    await context.close();
  });

  allErrors.push(...errors);
  await teamCtx.close();

  // ------------------------------------------------------------ the client
  const { context: clientCtx, page: cp } = await login(browser, 'cleo');
  const cErrors = watch(cp, 'client');

  await part('Client view: only their ticket, no team-only comments', async () => {
    await openBoard(cp);
    await shot(cp, 'client-board');
    const titles = (await cp.locator('.board .ticket').allTextContents()).map((t) => t.replace(/\s+/g, ' ').trim());
    check(titles.length === 1 && /Client: the banner is blurry/.test(titles[0]), `the client sees only their own ticket (${titles.length})`);
    await openTicket(cp, 'Client: the banner is blurry');
    await shot(cp, 'client-ticket-1');
    const text = (await cp.locator('.tk-comments').textContent()) ?? '';
    check(text.includes(CLIENT_NOTE) && text.includes(CLIENT_REPLY), 'the client sees comments and replies meant for them');
    check(!text.includes(TEAM_NOTE) && !text.includes(TEAM_REPLY), 'the client does NOT see team-only comments or replies');
    check(!(await cp.locator('#comment-vis').count()), 'the client has no "who can see this" choice');
    // The server, not just the screen: the comments the API hands the client.
    const id = await cp.evaluate(() => location.hash);
    const list = await rest(cp, 'board');
    const t1 = JSON.parse(list.body).tickets?.[0]?.id ?? '';
    const comments = await rest(cp, `tickets/${t1}/comments`);
    check(comments.status === 200 && comments.body.includes(CLIENT_NOTE) && !comments.body.includes(TEAM_NOTE) && !comments.body.includes(TEAM_REPLY) && !comments.body.includes(STEP_REPLY), `the API leaves team-only comments out for the client (${comments.status}, ${id})`);
  });

  await part('Client: Needs changes (ask for changes)', async () => {
    check(await cp.getByRole('button', { name: 'Looks good ✓' }).isVisible().catch(() => false), 'the client gets "Looks good ✓"');
    await cp.getByRole('button', { name: 'Needs changes…' }).click();
    await cp.getByLabel('What still needs changing?').fill('Still blurry on my phone.');
    await cp.getByRole('button', { name: 'Needs changes' }).click();
    await cp.waitForFunction(() => !/Cleo|You/.test(document.getElementById('eh-feedback-root')?.shadowRoot?.querySelector('.next-who')?.textContent ?? 'You'), null, { timeout: 10000 }).catch(() => null);
    const line = await stepLine(cp);
    check(/Tara Team/.test(line), `it goes back to the team member who asked (${line})`);
    check(await soon(cp.locator('.tk-comments .comment', { hasText: 'Still blurry on my phone.' })), 'the client\'s note shows in the comments');
    check(!(await cp.getByRole('button', { name: 'Looks good ✓' }).isVisible().catch(() => false)), 'the client buttons are gone after sending it back');
  });

  await part("Client: a team ticket's link shows nothing", async () => {
    const before = cErrors.length;
    await cp.goto(`${WP}/?eh=2`);
    await cp.waitForTimeout(3000);
    const body = await cp.evaluate(() => document.getElementById('eh-feedback-root')?.shadowRoot?.textContent ?? document.body.textContent ?? '');
    check(!body.includes('Seed ticket 2'), 'the client cannot open team ticket #2 by its link');
    await openBoard(cp);
    const api = await rest(cp, 'tickets/number/2').catch(() => ({ status: 0 }));
    check(api.status === 404, `the API answers 404 for it (${api.status})`);
    cErrors.splice(before); // The 404s here are the point of this part.
  });

  allErrors.push(...cErrors);
  await clientCtx.close();
} finally {
  await browser.close();
}

check(allErrors.length === 0, `no errors in the pages (${allErrors.slice(0, 8).join(' | ')})`);
if (notes.length) console.log(`\nNotes for a human (not failures):\n- ${notes.join('\n- ')}`);
console.log(`\nScreenshots: ${OUT}`);
if (failures.length) {
  console.error(`\n${failures.length} check(s) failed.`);
  process.exit(1);
}
console.log('\nReal-WordPress click-through passed.');
