// Remove things that look like secrets or personal data from technical info (console errors)
// BEFORE it leaves the visitor's browser. The Worker scrubs again; this is the first line.
// Better to over-redact than to leak a key. Keep in step with worker/src/scrub.ts.

const R = '[redacted]';

const PATTERNS: [RegExp, string][] = [
  [/\beyJ[A-Za-z0-9_-]{5,}\.[A-Za-z0-9_-]{5,}\.[A-Za-z0-9_-]{5,}/g, R], // JSON Web Tokens
  [/\b(Bearer|Basic|Token)\s+[A-Za-z0-9._~+/=-]{8,}/gi, `$1 ${R}`],
  [/\b(?:sk|pk|rk)_(?:live|test)_[A-Za-z0-9]{8,}/g, R],
  [/\b(?:AKIA|ASIA)[0-9A-Z]{16}\b/g, R],
  [/\bgh[pousr]_[A-Za-z0-9]{20,}/g, R],
  [/\bgithub_pat_[A-Za-z0-9_]{20,}/g, R],
  [/\bxox[abposr]-[A-Za-z0-9-]{10,}/g, R],
  [/\bAIza[0-9A-Za-z_-]{30,}/g, R],
  [/\bsb_(?:secret|publishable)_[A-Za-z0-9_-]{10,}/g, R],
  [/\bsk-[A-Za-z0-9_-]{20,}/g, R],
  [
    /\b([A-Za-z0-9_-]*(?:key|token|secret|passw(?:or)?d|pwd|auth|session|cookie|signature|credential|otp|sig)[A-Za-z0-9_-]*)(["']?\s*[:=]\s*["']?)([^\s"'&,;)}\]]{3,})/gi,
    `$1$2${R}`,
  ],
  [/[A-Za-z0-9._%+-]+@[A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)*\.[A-Za-z]{2,}/g, '[redacted-email]'],
];

const LONG_OPAQUE = /[A-Za-z0-9_+-]{32,}={0,2}/g;
const CARDISH = /\b\d(?:[ -]?\d){12,18}\b/g;

function luhn(digits: string): boolean {
  let sum = 0;
  let double = false;
  for (let i = digits.length - 1; i >= 0; i--) {
    let d = digits.charCodeAt(i) - 48;
    if (double) {
      d *= 2;
      if (d > 9) d -= 9;
    }
    sum += d;
    double = !double;
  }
  return sum % 10 === 0;
}

export function scrubText(input: string): string {
  let out = input;
  for (const [re, rep] of PATTERNS) out = out.replace(re, rep);
  out = out.replace(LONG_OPAQUE, (m) => (/[0-9]/.test(m) && /[A-Za-z]/.test(m) ? R : m));
  out = out.replace(CARDISH, (m) => (luhn(m.replace(/[ -]/g, '')) ? '[redacted-number]' : m));
  return out;
}

const SENSITIVE_PARAM = /key|token|secret|pass|pwd|auth|session|code|sig|signature|credential|otp|email|e-mail|mail|nonce|state|ticket/i;

// Page and script URLs: drop user:password, the #fragment and sensitive query values.
export function scrubUrl(input: string): string {
  let url: URL;
  try {
    url = new URL(input);
  } catch {
    return scrubText(input);
  }
  url.username = '';
  url.password = '';
  url.hash = '';
  for (const name of [...new Set(url.searchParams.keys())]) {
    if (SENSITIVE_PARAM.test(name)) url.searchParams.set(name, 'redacted');
  }
  return scrubText(url.toString());
}
