// Stand-in for the Worker, for trying the widget WITHOUT Docker, Supabase or Cloudflare.
// It speaks the same two routes, answers with the same shapes, and saves screenshots in demo/out/.
// Not a security reference: the real checks live in worker/. Run: npm run demo:api (from widget/).
import { createServer } from 'node:http';
import { mkdirSync, writeFileSync } from 'node:fs';

const PORT = 8787;
const OUT = new URL('./out/', import.meta.url);
mkdirSync(OUT, { recursive: true });
let n = 0;
const pending = new Map();

const cors = (req) => ({
  'Access-Control-Allow-Origin': req.headers.origin ?? '*',
  'Access-Control-Allow-Methods': 'GET, POST, PUT, OPTIONS',
  'Access-Control-Allow-Headers': 'Content-Type',
  Vary: 'Origin',
});
const send = (req, res, status, body) => {
  res.writeHead(status, { ...cors(req), 'Content-Type': 'application/json' });
  res.end(body === undefined ? undefined : JSON.stringify(body));
};
const readBody = (req) => new Promise((ok) => { const c = []; req.on('data', (d) => c.push(d)); req.on('end', () => ok(Buffer.concat(c))); });

createServer(async (req, res) => {
  const url = new URL(req.url, `http://localhost:${PORT}`);
  if (req.method === 'OPTIONS') return send(req, res, 204);
  if (req.method === 'GET' && /^\/v1\/projects\/pk_[0-9a-f]{32}\/config$/.test(url.pathname)) {
    // Same shape as the real Worker: the project's ticket types and their questions.
    const bug = [
      { key: 'what_happened', label: 'What happened?', hint: 'Tell us what you saw.', max: 2000 },
      { key: 'expected', label: 'What did you expect?', hint: 'What should have happened instead?', max: 2000 },
      { key: 'steps', label: 'How can we see it too?', hint: 'The steps you took, one by one.', max: 2000 },
    ];
    const types = [
      ['general', 'General', '💬', []],
      ['bug', 'Bug', '🐞', bug],
      ['content_change', 'Content change', '✏️', []],
      ['design_tweak', 'Design tweak', '🎨', []],
      ['question', 'Question/idea', '💡', []],
    ].map(([key, name, icon, fields]) => ({ key, name, icon, fields }));
    return send(req, res, 200, { types });
  }
  if (req.method === 'POST' && /^\/v1\/projects\/pk_[0-9a-f]{32}\/tickets$/.test(url.pathname)) {
    const t = JSON.parse((await readBody(req)).toString('utf8'));
    n += 1;
    console.log(`\nTicket DEMO-${n}: "${t.body}"\n  from ${t.guest?.name} <${t.guest?.email}>  page ${t.capture.page_url}`);
    console.log(`  type ${t.type}; answers ${JSON.stringify(t.custom_fields)}${t.capture.content_after ? `; text change "${t.capture.content_before}" -> "${t.capture.content_after}"${t.capture.content_dynamic ? ' (changes by itself)' : ''}` : ''}`);
    console.log(`  pin ${t.capture.pin_x},${t.capture.pin_y} on ${t.capture.element_selector}`);
    console.log(`  ${t.capture.browser} ${t.capture.browser_version} / ${t.capture.os} / ${t.capture.device}; screenshot: ${t.capture.capture_status}${t.capture.capture_reason ? ` (${t.capture.capture_reason})` : ''}; console errors: ${t.capture.console_errors.length}`);
    let upload = null;
    if (t.screenshot) {
      const token = `demo${n}`;
      pending.set(token, { n, type: t.screenshot.content_type });
      upload = { url: `http://localhost:${PORT}/v1/uploads/${token}`, method: 'PUT', headers: { 'Content-Type': t.screenshot.content_type }, expires_at: new Date(Date.now() + 300000).toISOString() };
    }
    return send(req, res, 201, { ref: `DEMO-${n}`, number: n, upload });
  }
  if (req.method === 'PUT' && url.pathname.startsWith('/v1/uploads/')) {
    const info = pending.get(url.pathname.split('/').pop());
    if (!info) return send(req, res, 403, { error: 'invalid_upload_link' });
    pending.delete(url.pathname.split('/').pop());
    const data = await readBody(req);
    const file = `DEMO-${info.n}.${info.type === 'image/webp' ? 'webp' : 'jpg'}`;
    writeFileSync(new URL(file, OUT), data);
    console.log(`  screenshot saved: widget/demo/out/${file} (${Math.round(data.length / 1024)} KB)`);
    return send(req, res, 204);
  }
  send(req, res, 404, { error: 'not_found' });
}).listen(PORT, () => console.log(`Mock feedback API on http://localhost:${PORT} (Ctrl+C to stop)`));
