// Security headers for Cloudflare Pages (`_headers` file). Built from the two addresses the
// dashboard talks to, so the policy lists exactly those and nothing else.

export function originOf(url: string): string {
  try {
    return new URL(url).origin;
  } catch {
    return '';
  }
}

export function buildCsp(supabaseUrl: string, apiUrl: string): string {
  const supabase = originOf(supabaseUrl);
  const api = originOf(apiUrl);
  const connect = ["'self'", supabase, api].filter(Boolean).join(' ');
  const img = ["'self'", 'data:', api].filter(Boolean).join(' ');
  return [
    "default-src 'none'",
    "script-src 'self'", // no inline scripts, no eval
    "style-src 'self'",
    `img-src ${img}`, // screenshots come from the Worker, via short-lived links
    `connect-src ${connect}`,
    "font-src 'self'",
    "manifest-src 'self'",
    "base-uri 'none'",
    "form-action 'self'",
    "frame-ancestors 'none'",
    "object-src 'none'",
  ].join('; ');
}

export function buildHeadersFile(supabaseUrl: string, apiUrl: string): string {
  return [
    '/*',
    `  Content-Security-Policy: ${buildCsp(supabaseUrl, apiUrl)}`,
    '  X-Content-Type-Options: nosniff',
    '  X-Frame-Options: DENY',
    '  Referrer-Policy: no-referrer',
    '  Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=()',
    '  Cross-Origin-Opener-Policy: same-origin',
    // Browsers remember to use https only for this address (a year). Not includeSubDomains: other
    // sites on the same domain are not ours to decide.
    '  Strict-Transport-Security: max-age=31536000',
    '',
    '/assets/*',
    '  Cache-Control: public, max-age=31536000, immutable',
    '',
  ].join('\n');
}
