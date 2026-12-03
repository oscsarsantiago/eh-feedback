// Fails the build if the widget grows past its budget (it runs on other people's websites).
// Checks both builds of the button (hosted, and the copy shipped inside the WordPress plugin) and
// the plugin's screen recorder (W4b), which is a separate file loaded only for people who may record.
import { existsSync, readFileSync } from 'node:fs';
import { gzipSync } from 'node:zlib';

const BUTTON_BUDGET_KB = 30;
// rrweb's recorder alone is ~60 KB gzipped (it copies the page and its CSS). Loaded only for people
// who may send feedback, from the site itself, and cached by the browser. See DECISIONS.md W4b.
const RECORDER_BUDGET_KB = 70;
const files = [
  [new URL('../dist/widget.js', import.meta.url), BUTTON_BUDGET_KB],
  [new URL('../../wp-plugin/eh-feedback/assets/eh-widget.js', import.meta.url), BUTTON_BUDGET_KB],
  [new URL('../../wp-plugin/eh-feedback/assets/eh-recorder.js', import.meta.url), RECORDER_BUDGET_KB],
];
let failed = false;
for (const [file, budget] of files) {
  if (!existsSync(file)) {
    console.error(`Missing build output: ${file.pathname}`);
    failed = true;
    continue;
  }
  const kb = gzipSync(readFileSync(file)).length / 1024;
  console.log(`${file.pathname.split('/').slice(-1)[0]}: ${kb.toFixed(1)} KB gzipped (budget ${budget} KB)`);
  if (kb > budget) failed = true;
}
// The plugin copies must not contain the hosted-only Turnstile loader (an outside address).
for (const [file] of files.slice(1)) {
  if (existsSync(file) && /cloudflare/i.test(readFileSync(file, 'utf8'))) {
    console.error(`${file.pathname} contains Turnstile code.`);
    failed = true;
  }
}
// The hosted widget never records (no rrweb in it).
if (existsSync(files[0][0]) && /rrweb|takeFullSnapshot/.test(readFileSync(files[0][0], 'utf8'))) {
  console.error('The hosted widget contains the screen recorder.');
  failed = true;
}
if (failed) process.exit(1);
