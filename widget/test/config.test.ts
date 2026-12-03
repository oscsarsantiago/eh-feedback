import { describe, expect, it } from 'vitest';
import { readConfig } from '../src/config';

const KEY = `pk_${'a'.repeat(32)}`;
function tag(attrs: Record<string, string>, src = 'https://cdn.example.com/widget.js'): HTMLScriptElement {
  const s = document.createElement('script');
  s.src = src;
  for (const [k, v] of Object.entries(attrs)) s.setAttribute(k, v);
  return s;
}

describe('readConfig', () => {
  it('reads the project key and defaults the API to the script address', () => {
    expect(readConfig(tag({ 'data-project': KEY, 'data-turnstile-site-key': '0xABC' }), 'https://site.test/')).toEqual({
      config: { project: KEY, api: 'https://cdn.example.com', turnstileSiteKey: '0xABC' },
    });
  });
  it('accepts an explicit https API and a local http one', () => {
    expect(readConfig(tag({ 'data-project': KEY, 'data-api': 'https://api.example.com/' }), 'https://site.test/')).toMatchObject({ config: { api: 'https://api.example.com' } });
    expect(readConfig(tag({ 'data-project': KEY, 'data-api': 'http://localhost:8787' }), 'http://localhost:5174/')).toMatchObject({ config: { api: 'http://localhost:8787' } });
  });
  it('refuses plain http to a real host', () => {
    expect(readConfig(tag({ 'data-project': KEY, 'data-api': 'http://api.example.com' }), 'https://site.test/')).toHaveProperty('error');
  });
  it('refuses a missing or malformed project key', () => {
    expect(readConfig(tag({}), 'https://site.test/')).toHaveProperty('error');
    expect(readConfig(tag({ 'data-project': 'pk_short' }), 'https://site.test/')).toHaveProperty('error');
    expect(readConfig(null, 'https://site.test/')).toHaveProperty('error');
  });
});
