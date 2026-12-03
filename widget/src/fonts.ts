// Fonts for screenshots, from this site only. The @font-face rules of the page's own (readable)
// stylesheets whose font files live on the same address as the page are inlined as data, so the
// screenshot shows the right font. Nothing is downloaded from other sites (e.g. Google Fonts):
// the plugin promises no outside connections (wordpress.org guideline 7). Text in such fonts is
// drawn in a standard font in the screenshot.
//
// capture.ts always passes the result to the capture library (or `font: false` when empty), so the
// library never goes looking for fonts (or @import-ed stylesheets) on its own.

const MAX_FACES = 8;
const MAX_FILE_BYTES = 200 * 1024;
const MAX_TOTAL_BYTES = 600 * 1024;

const stripQuotes = (s: string) => s.replace(/^["']|["']$/g, '').trim();

// The font file address of a @font-face block, if it is on this site (same origin as the page).
export function sameSiteFontUrl(block: string, base: string, origin: string): string | null {
  const raw = /url\(\s*["']?([^)"']+)["']?\s*\)/.exec(block)?.[1];
  if (!raw || raw.startsWith('data:')) return null;
  try {
    const url = new URL(raw, base);
    return url.origin === origin ? url.href : null;
  } catch {
    return null;
  }
}

async function toDataUrl(url: string): Promise<string | null> {
  const res = await fetch(url, { credentials: 'same-origin' });
  if (!res.ok) return null;
  const blob = await res.blob();
  if (blob.size > MAX_FILE_BYTES) return null;
  return new Promise((resolve) => {
    const reader = new FileReader();
    reader.onload = () => resolve(typeof reader.result === 'string' ? reader.result : null);
    reader.onerror = () => resolve(null);
    reader.readAsDataURL(blob);
  });
}

async function sameSiteFontFaces(): Promise<string[]> {
  const loaded = new Set<string>();
  document.fonts.forEach((f) => {
    if (f.status === 'loaded') loaded.add(stripQuotes(f.family));
  });
  if (loaded.size === 0) return [];

  const faces: { block: string; url: string }[] = [];
  for (const sheet of Array.from(document.styleSheets)) {
    let rules: CSSRule[];
    try {
      rules = Array.from(sheet.cssRules);
    } catch {
      continue; // another site's stylesheet: not readable, and we don't fetch it
    }
    for (const rule of rules) {
      if (!(rule instanceof CSSFontFaceRule)) continue;
      if (!loaded.has(stripQuotes(rule.style.getPropertyValue('font-family')))) continue;
      const url = sameSiteFontUrl(rule.cssText, sheet.href ?? location.href, location.origin);
      if (url) faces.push({ block: rule.cssText, url });
      if (faces.length >= MAX_FACES) break;
    }
  }

  const out: string[] = [];
  let total = 0;
  for (const { block, url } of faces) {
    try {
      const data = await toDataUrl(url);
      if (!data) continue;
      total += data.length;
      if (total > MAX_TOTAL_BYTES * 1.4) break;
      out.push(block.replace(/src\s*:[^;}]+/i, `src: url(${data})`));
    } catch {
      /* skip this file */
    }
  }
  return out;
}

let cached: Promise<string> | undefined;

// CSS text for the capture library's `font.cssText` ('' = none). Cached: fonts don't change while
// the page is open.
export function fontCss(): Promise<string> {
  cached ??= sameSiteFontFaces()
    .then((faces) => faces.join('\n'))
    .catch(() => '');
  return cached;
}
