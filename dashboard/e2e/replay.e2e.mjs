// End-to-end check of the screen recording in a real browser (W4b), run in CI after `npm run build`:
//   npm run e2e -w dashboard        (Chrome from CHROME_PATH, or the usual install places)
//
// 1. A realistic page (many <style>s, a same-site stylesheet <link>, links, an SVG icon, images from
//    /wp-content/, a form, a private area) is recorded with the REAL built recorder
//    (wp-plugin/eh-feedback/assets/eh-recorder.js), while the test types and clicks.
// 2. The recording is played by the REAL built player (assets/eh-player.js) on a "board" page, in a
//    frame sandboxed with allow-scripts only, under the same security policy the plugin sends.
// 3. Checks: the replayed page is drawn and styled, typed and private text is not in it, nothing is
//    fetched from outside the media folders, play and pause are answered, playback reaches the end.
// jsdom can't do this (no layout, no sandboxed frames), which is how the "page never appears" bug
// of plugin 0.8.0 got through. Uses playwright-core with the Chrome already installed (no download).
import { createServer } from 'node:http';
import { existsSync, readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright-core';

const assets = fileURLToPath(new URL('../../wp-plugin/eh-feedback/assets/', import.meta.url));
const chrome =
  process.env.CHROME_PATH ||
  ['/usr/bin/google-chrome', '/usr/bin/chromium', 'C:/Program Files/Google/Chrome/Application/chrome.exe', '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome'].find((p) => existsSync(p));
if (!chrome) {
  console.error('No Chrome found: set CHROME_PATH.');
  process.exit(1);
}

const SVG = '<svg xmlns="http://www.w3.org/2000/svg" width="40" height="40"><rect width="40" height="40" fill="#e11d48"/></svg>';
let styles = '';
for (let i = 0; i < 30; i++) styles += `<style>.s${i}{margin:${i % 5}px;border-radius:${i % 7}px}</style>\n`;
const PAGE = `<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Shop</title>
<link rel="preconnect" href="https://fonts.example.net"><link rel="icon" href="/wp-content/favicon.svg">
<link rel="stylesheet" id="theme-css" href="/wp-content/themes/t/style.css">
${styles}<style>h1{color:rgb(12, 34, 56)} .hero{background:url(/wp-content/uploads/hero.svg?ver=2) no-repeat;min-height:60px}</style></head>
<body class="s1"><header class="s2"><nav>${Array.from({ length: 40 }, (_, i) => `<a class="s${i % 30}" href="/page-${i}/">Page ${i}</a>`).join(' ')}</nav></header>
<main><h1 id="title">Replay check heading</h1><div class="hero"></div>
<svg width="24" height="24" viewBox="0 0 24 24"><path d="M2 2h20v20H2z" fill="#2563eb"/></svg>
<img src="/wp-content/uploads/logo.svg" width="40" alt="logo"><img src="https://outside.example/track.gif" alt="outside">
<p id="counter">Clicked 0 times</p><button id="b">Click me</button>
<form><input id="email" value="secret-start@example.com"><input type="password" value="hunter2-secret"><textarea>textarea-secret</textarea></form>
<div data-feedback-private>private-area-secret</div>
${Array.from({ length: 150 }, (_, i) => `<p class="s${i % 30}">Paragraph ${i} with <strong>bold</strong> and <em>italic</em> text.</p>`).join('\n')}
</main>
<script>let n=0;document.getElementById('b').addEventListener('click',()=>{document.getElementById('counter').textContent='Clicked '+(++n)+' times'});
const s=document.createElement('script');s.src='/eh-recorder.js';s.addEventListener('eh-recorder-ready',e=>{window.rec=e.detail;window.rec.start();window.recReady=true});document.head.append(s);
window.save=async()=>{const b=await window.rec.freeze();await fetch('/rec',{method:'POST',body:b});return b?b.size:0};</script></body></html>`;
const CSS = 'body{font-family:sans-serif;background:rgb(250, 250, 240)} #title{font-size:40px} nav a{margin-right:4px}';

let recording = Buffer.alloc(0);
const outside = [];
const server = createServer((req, res) => {
  const u = new URL(req.url, 'http://x');
  const O = `http://localhost:${server.address().port}`;
  const send = (type, body, headers = {}) => {
    res.writeHead(200, { 'Content-Type': type, ...headers });
    res.end(body);
  };
  if (u.pathname === '/page') return send('text/html; charset=utf-8', PAGE);
  if (u.pathname === '/wp-content/themes/t/style.css') return send('text/css', CSS);
  if (u.pathname.endsWith('.svg')) return send('image/svg+xml', SVG);
  if (u.pathname === '/eh-recorder.js' || u.pathname === '/eh-player.js') return send('text/javascript; charset=utf-8', readFileSync(assets + u.pathname.slice(1)));
  if (u.pathname === '/rec' && req.method === 'POST') {
    const parts = [];
    req.on('data', (c) => parts.push(c));
    req.on('end', () => {
      recording = Buffer.concat(parts);
      send('text/plain', 'ok');
    });
    return;
  }
  if (u.pathname === '/rec') return send('application/gzip', recording);
  if (u.pathname === '/player') {
    // The same page and policy as Eh_Feedback_Recordings::player_html() / player_csp().
    const media = `${O}/wp-content/ ${O}/wp-includes/`;
    const csp = `default-src 'none'; script-src ${O}/eh-player.js; style-src 'unsafe-inline'; img-src data: blob: ${media}; font-src data: ${media}; media-src 'none'; connect-src 'none'; frame-src 'none'; child-src 'none'; worker-src 'none'; object-src 'none'; manifest-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors ${O}; sandbox allow-scripts`;
    return send(
      'text/html; charset=utf-8',
      `<!doctype html><html lang="en" data-origins='["${O}"]' data-paths='["/wp-content/","/wp-includes/"]'><head><meta charset="utf-8"><title>Screen recording</title></head><body><div id="eh-player"></div><script src="${O}/eh-player.js?ver=1"></script></body></html>`,
      { 'Content-Security-Policy': csp },
    );
  }
  if (u.pathname === '/board') {
    return send(
      'text/html; charset=utf-8',
      `<!doctype html><html><body><iframe id="f" sandbox="allow-scripts" src="/player" style="width:1200px;height:700px"></iframe><script>
window.msgs=[];const f=document.getElementById('f');
addEventListener('message',async e=>{if(e.source!==f.contentWindow||e.origin!=='null')return;window.msgs.push(e.data);
if(e.data&&e.data.eh==='player-ready'){const b=await (await fetch('/rec')).arrayBuffer();f.contentWindow.postMessage({eh:'recording',bytes:b},'*',[b]);}});
window.cmd=(eh,at)=>f.contentWindow.postMessage({eh,at},'*');</script></body></html>`,
    );
  }
  res.writeHead(404);
  res.end();
});
await new Promise((r) => server.listen(0, '127.0.0.1', r));
const ORIGIN = `http://localhost:${server.address().port}`;

const failures = [];
const check = (ok, what) => {
  console.log(`${ok ? 'ok  ' : 'FAIL'} ${what}`);
  if (!ok) failures.push(what);
};

const browser = await chromium.launch({ executablePath: chrome, headless: true });
try {
  // ---- 1. record
  const shop = await browser.newPage({ viewport: { width: 1200, height: 700 } });
  await shop.route('https://outside.example/**', (r) => r.fulfill({ status: 404, body: '' }));
  await shop.goto(`${ORIGIN}/page`);
  await shop.waitForFunction(() => window.recReady === true, null, { timeout: 15000 });
  await shop.fill('#email', 'typed-later-secret');
  for (let i = 0; i < 3; i++) {
    await shop.mouse.move(100 + i * 50, 200);
    await shop.click('#b');
    await shop.waitForTimeout(400);
  }
  const size = await shop.evaluate(() => window.save());
  check(size > 0 && recording.length === size, `recorded a file (${size} bytes)`);
  await shop.close();

  // ---- 2. play on the board
  const board = await browser.newPage({ viewport: { width: 1250, height: 760 } });
  board.on('request', (r) => {
    if (!r.url().startsWith(ORIGIN)) outside.push(r.url());
  });
  const pageRequests = [];
  board.on('request', (r) => {
    const p = new URL(r.url()).pathname;
    if (r.frame() !== board.mainFrame() && !['/player', '/eh-player.js'].includes(p)) pageRequests.push(p);
  });
  await board.goto(`${ORIGIN}/board`);
  await board.waitForFunction(() => window.msgs.some((m) => m.eh === 'player-meta' || m.eh === 'player-error'), null, { timeout: 15000 });
  const meta = await board.evaluate(() => window.msgs.find((m) => m.eh === 'player-meta'));
  check(Boolean(meta) && meta.width === 1200 && meta.total > 500, `player said size and length (${JSON.stringify(meta)})`);

  const frame = board.frames().find((f) => f.url().includes('/player'));
  // The frame must stay responsive (the 0.8.0 bug: it froze after the first rebuild).
  const drawn = await Promise.race([
    frame.evaluate(() => {
      const h1 = document.getElementById('title');
      return {
        origin: window.origin,
        title: h1 ? h1.textContent : null,
        color: h1 ? getComputedStyle(h1).color : null,
        bodyBg: document.body ? getComputedStyle(document.body).backgroundColor : null,
        svg: document.querySelectorAll('svg').length,
        links: document.querySelectorAll('a').length,
        scripts: document.scripts.length,
        loading: document.readyState,
        html: document.documentElement.outerHTML,
      };
    }),
    new Promise((r) => setTimeout(() => r(null), 5000)),
  ]);
  check(drawn !== null, 'player frame answers (not frozen)');
  if (drawn) {
    check(drawn.origin === 'null', 'player runs in an empty (sandboxed) origin');
    check(drawn.title === 'Replay check heading', 'the recorded page is drawn');
    check(drawn.color === 'rgb(12, 34, 56)', `inline <style> applied (${drawn.color})`);
    check(drawn.bodyBg === 'rgb(250, 250, 240)', `the page's stylesheet <link> applied (${drawn.bodyBg})`);
    check(drawn.svg >= 1, 'SVG kept');
    check(drawn.links >= 40, 'links kept');
    check(drawn.scripts === 0, 'no scripts in the replayed page');
    check(drawn.loading === 'complete', `page finished loading (${drawn.loading})`);
    for (const secret of ['secret-start@example.com', 'typed-later-secret', 'hunter2-secret', 'textarea-secret', 'private-area-secret']) {
      check(!drawn.html.includes(secret), `"${secret}" is not in the replay`);
    }
  }
  const shot = await board.screenshot({ clip: { x: 0, y: 0, width: 600, height: 300 } });
  check(shot.length > 5000, 'something is painted in the frame');

  // ---- 3. play / pause
  await board.evaluate(() => window.cmd('play', 0));
  await board.waitForFunction(() => window.msgs.some((m) => m.eh === 'player-time' && m.playing === true), null, { timeout: 5000 }).catch(() => null);
  check(await board.evaluate(() => window.msgs.some((m) => m.eh === 'player-time' && m.playing === true)), 'play is answered');
  await board.evaluate(() => window.cmd('pause', 300));
  await board.waitForTimeout(300);
  const paused = await board.evaluate(() => window.msgs.filter((m) => m.eh === 'player-time').at(-1));
  check(paused && paused.playing === false && Math.abs(paused.now - 300) < 50, `pause is answered (${JSON.stringify(paused)})`);
  await board.evaluate(() => window.cmd('play', 0));
  await board.waitForFunction((t) => window.msgs.some((m) => m.eh === 'player-time' && m.playing === false && m.now >= t), meta.total, { timeout: 15000 }).catch(() => null);
  check(await board.evaluate((t) => window.msgs.some((m) => m.eh === 'player-time' && m.playing === false && m.now >= t), meta.total), 'playback reaches the end');
  const after = await frame.evaluate(() => document.getElementById('counter')?.textContent ?? '');
  check(after === 'Clicked 3 times', `clicks are replayed (${after})`);

  check(outside.length === 0, `no request left the test site (${outside.join(', ')})`);
  check(pageRequests.every((p) => p.startsWith('/wp-content/')), `the replay only loads from media folders (${[...new Set(pageRequests)].join(', ')})`);
} finally {
  await browser.close();
  server.close();
}
if (failures.length) {
  console.error(`\n${failures.length} check(s) failed.`);
  process.exit(1);
}
console.log('\nReplay check passed.');
