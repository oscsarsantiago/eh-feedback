import { describe, expect, it } from 'vitest';
import { collectInfo, parseUserAgent } from '../src/info';

const UA = {
  chromeWin: 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/142.0.7444.59 Safari/537.36',
  edgeWin: 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/142.0.0.0 Safari/537.36 Edg/142.0.3595.53',
  firefoxMac: 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10.15; rv:145.0) Gecko/20100101 Firefox/145.0',
  safariMac: 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.5 Safari/605.1.15',
  safariIphone: 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.5 Mobile/15E148 Safari/604.1',
  chromeIphone: 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) CriOS/142.0.7444.77 Mobile/15E148 Safari/604.1',
  chromeAndroid: 'Mozilla/5.0 (Linux; Android 16; Pixel 9) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/142.0.0.0 Mobile Safari/537.36',
  androidTablet: 'Mozilla/5.0 (Linux; Android 15; SM-X710) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/142.0.0.0 Safari/537.36',
};

describe('parseUserAgent', () => {
  it('Chrome on Windows', () => {
    expect(parseUserAgent(UA.chromeWin)).toEqual({ browser: 'Chrome', browser_version: '142.0.7444.59', os: 'Windows 10/11', device: 'desktop' });
  });
  it('Edge is not reported as Chrome', () => {
    expect(parseUserAgent(UA.edgeWin).browser).toBe('Edge');
  });
  it('Firefox and Safari on a Mac', () => {
    expect(parseUserAgent(UA.firefoxMac)).toMatchObject({ browser: 'Firefox', browser_version: '145.0', os: 'macOS 10.15', device: 'desktop' });
    expect(parseUserAgent(UA.safariMac)).toMatchObject({ browser: 'Safari', browser_version: '18.5' });
  });
  it('iPhone browsers', () => {
    expect(parseUserAgent(UA.safariIphone)).toMatchObject({ browser: 'Safari', os: 'iOS 18.5', device: 'phone' });
    expect(parseUserAgent(UA.chromeIphone)).toMatchObject({ browser: 'Chrome', os: 'iOS 18.5', device: 'phone' });
  });
  it('Android phone vs tablet', () => {
    expect(parseUserAgent(UA.chromeAndroid)).toMatchObject({ os: 'Android 16', device: 'phone' });
    expect(parseUserAgent(UA.androidTablet)).toMatchObject({ os: 'Android 15', device: 'tablet' });
  });
  it('a Mac with a touch screen is an iPad', () => {
    expect(parseUserAgent(UA.safariMac, 5)).toMatchObject({ os: 'iPadOS', device: 'tablet' });
  });
  it('unknown agents give nulls, not errors', () => {
    expect(parseUserAgent('')).toEqual({ browser: null, browser_version: null, os: null, device: null });
  });
});

describe('collectInfo', () => {
  it('reads sizes and keeps them whole and in range', () => {
    const win = { navigator: { userAgent: UA.chromeWin, maxTouchPoints: 0 }, screen: { width: 1920, height: 1080 }, innerWidth: 1265.4, innerHeight: 800, devicePixelRatio: 1.25 } as unknown as Window;
    expect(collectInfo(win)).toMatchObject({ screen_w: 1920, screen_h: 1080, viewport_w: 1265, viewport_h: 800, device_pixel_ratio: 1.25, browser: 'Chrome' });
  });
});
