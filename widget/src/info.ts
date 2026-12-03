// Technical details captured silently with every ticket.

export type BrowserInfo = { browser: string | null; browser_version: string | null; os: string | null; device: string | null };

export function parseUserAgent(ua: string, maxTouchPoints = 0): BrowserInfo {
  let browser: string | null = null;
  let version: string | null = null;
  const pick = (name: string, re: RegExp): boolean => {
    const m = re.exec(ua);
    if (!m) return false;
    browser = name;
    version = m[1] ?? null;
    return true;
  };
  // Order matters: Edge, Opera and Chrome-on-iOS all also say "Chrome" or "Safari".
  void (
    pick('Edge', /\bEdgA?\/([\d.]+)/) ||
    pick('Opera', /\bOPR\/([\d.]+)/) ||
    pick('Samsung Internet', /\bSamsungBrowser\/([\d.]+)/) ||
    pick('Firefox', /\b(?:Firefox|FxiOS)\/([\d.]+)/) ||
    pick('Chrome', /\b(?:Chrome|CriOS)\/([\d.]+)/) ||
    pick('Safari', /\bVersion\/([\d.]+).*\bSafari\//)
  );

  const isMacWithTouch = /\bMacintosh\b/.test(ua) && maxTouchPoints > 1; // iPads pretend to be Macs
  let os: string | null = null;
  let m: RegExpExecArray | null;
  if ((m = /\bWindows NT ([\d.]+)/.exec(ua))) os = m[1] === '10.0' ? 'Windows 10/11' : `Windows NT ${m[1]}`;
  else if ((m = /\bAndroid ([\d.]+)/.exec(ua))) os = `Android ${m[1]}`;
  else if ((m = /\b(?:iPhone|CPU) OS ([\d_]+)/.exec(ua))) os = `iOS ${(m[1] ?? '').replace(/_/g, '.')}`;
  else if (/\biPad\b/.test(ua) || isMacWithTouch) os = 'iPadOS';
  else if ((m = /\bMac OS X ([\d_.]+)/.exec(ua))) os = `macOS ${(m[1] ?? '').replace(/_/g, '.')}`;
  else if (/\bCrOS\b/.test(ua)) os = 'ChromeOS';
  else if (/\bLinux\b/.test(ua)) os = 'Linux';

  const isTablet = /\biPad\b|\bTablet\b/.test(ua) || (/\bAndroid\b/.test(ua) && !/\bMobile\b/.test(ua)) || isMacWithTouch;
  const isPhone = /\b(iPhone|iPod)\b|\bMobile\b/.test(ua);
  const device = isTablet ? 'tablet' : isPhone ? 'phone' : ua ? 'desktop' : null;

  return { browser, browser_version: version, os, device };
}

export type PageInfo = BrowserInfo & {
  screen_w: number;
  screen_h: number;
  viewport_w: number;
  viewport_h: number;
  device_pixel_ratio: number;
};

const whole = (n: number) => Math.max(0, Math.min(100_000, Math.round(n) || 0));

export function collectInfo(win: Window): PageInfo {
  const nav = win.navigator;
  return {
    ...parseUserAgent(nav.userAgent ?? '', nav.maxTouchPoints ?? 0),
    screen_w: whole(win.screen?.width ?? 0),
    screen_h: whole(win.screen?.height ?? 0),
    viewport_w: whole(win.innerWidth),
    viewport_h: whole(win.innerHeight),
    device_pixel_ratio: Math.min(20, Math.round((win.devicePixelRatio || 1) * 100) / 100),
  };
}
