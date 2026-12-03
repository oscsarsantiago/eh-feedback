// Builds dist/eh-feedback-<version>.zip from wp-plugin/eh-feedback (no dependencies, works on any OS).
// Run from wp-plugin/: node bin/build-zip.mjs
import { readFileSync, readdirSync, statSync, mkdirSync, writeFileSync } from 'node:fs';
import { join, relative, sep, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';
import { crc32, deflateRawSync } from 'node:zlib';

const root = join(dirname(fileURLToPath(import.meta.url)), '..');
const src = join(root, 'eh-feedback');
const main = readFileSync(join(src, 'eh-feedback.php'), 'utf8');
const version = /^\s*\*\s*Version:\s*(\S+)/m.exec(main)?.[1];
const stable = /^Stable tag:\s*(\S+)/m.exec(readFileSync(join(src, 'readme.txt'), 'utf8'))?.[1];
const constant = /define\(\s*'EH_FEEDBACK_VERSION',\s*'([^']+)'/.exec(main)?.[1];
if (!version || version !== stable || version !== constant) {
  console.error(`Version mismatch: header ${version}, readme.txt ${stable}, constant ${constant}`);
  process.exit(1);
}

// The feedback button and the board are built from widget/ and dashboard/ (npm run build from the
// repository root) into the plugin: never ship without them.
for (const built of ['eh-widget.js', 'eh-dashboard.js', 'eh-recorder.js', 'eh-player.js']) {
  try {
    statSync(join(src, 'assets', built));
  } catch {
    console.error(`assets/${built} is missing: run "npm run build" from the repository root first.`);
    process.exit(1);
  }
}

function walk(dir) {
  return readdirSync(dir).flatMap((n) => {
    const p = join(dir, n);
    return statSync(p).isDirectory() ? walk(p) : [p];
  }).sort();
}

const entries = [];
let offset = 0;
const parts = [];
for (const file of walk(src)) {
  const name = 'eh-feedback/' + relative(src, file).split(sep).join('/');
  const data = readFileSync(file);
  const comp = deflateRawSync(data);
  const nameBuf = Buffer.from(name);
  const crc = crc32(data);
  const header = Buffer.alloc(30);
  header.writeUInt32LE(0x04034b50, 0);
  header.writeUInt16LE(20, 4); // version needed
  header.writeUInt16LE(0x0800, 6); // UTF-8 names
  header.writeUInt16LE(8, 8); // deflate
  header.writeUInt16LE(0, 10); // fixed time/date: reproducible builds
  header.writeUInt16LE(0x21, 12); // 1980-01-01
  header.writeUInt32LE(crc, 14);
  header.writeUInt32LE(comp.length, 18);
  header.writeUInt32LE(data.length, 22);
  header.writeUInt16LE(nameBuf.length, 26);
  parts.push(header, nameBuf, comp);
  entries.push({ nameBuf, crc, csize: comp.length, size: data.length, offset });
  offset += header.length + nameBuf.length + comp.length;
}

const central = entries.map((e) => {
  const h = Buffer.alloc(46);
  h.writeUInt32LE(0x02014b50, 0);
  h.writeUInt16LE(0x031e, 4); // made by: Unix, 3.0
  h.writeUInt16LE(20, 6);
  h.writeUInt16LE(0x0800, 8);
  h.writeUInt16LE(8, 10);
  h.writeUInt16LE(0, 12);
  h.writeUInt16LE(0x21, 14);
  h.writeUInt32LE(e.crc, 16);
  h.writeUInt32LE(e.csize, 20);
  h.writeUInt32LE(e.size, 24);
  h.writeUInt16LE(e.nameBuf.length, 28);
  h.writeUInt32LE((0o100644 << 16) >>> 0, 38); // plain file, rw-r--r--
  h.writeUInt32LE(e.offset, 42);
  return Buffer.concat([h, e.nameBuf]);
});
const centralBuf = Buffer.concat(central);
const end = Buffer.alloc(22);
end.writeUInt32LE(0x06054b50, 0);
end.writeUInt16LE(entries.length, 8);
end.writeUInt16LE(entries.length, 10);
end.writeUInt32LE(centralBuf.length, 12);
end.writeUInt32LE(offset, 16);

mkdirSync(join(root, 'dist'), { recursive: true });
const out = join(root, 'dist', `eh-feedback-${version}.zip`);
writeFileSync(out, Buffer.concat([...parts, centralBuf, end]));
console.log(`Built ${relative(process.cwd(), out)} (${entries.length} files)`);
