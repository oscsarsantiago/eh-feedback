import { describe, expect, it } from 'vitest';
import { CONFIG_ELEMENT_ID, readWpConfig } from '../src/config-wp';

function page(json: unknown): Document {
  document.body.replaceChildren();
  const el = document.createElement('script');
  el.type = 'application/json';
  el.id = CONFIG_ELEMENT_ID;
  el.textContent = typeof json === 'string' ? json : JSON.stringify(json);
  document.body.appendChild(el);
  return document;
}

const origin = window.location.origin;
const good = {
  root: `${origin}/wp-json/eh-feedback/v1/`,
  nonce: 'abc123',
  user: { id: '5', name: 'Pat' },
  login: `${origin}/wp-login.php`,
  ajax: `${origin}/wp-admin/admin-ajax.php`,
};

describe('the settings block WordPress prints', () => {
  it('is read when it is complete and on this site', () => {
    expect(readWpConfig(page(good))).toEqual({ ...good, support: null, settings: '' });
  });

  it('reads the Settings link only when it is on this site', () => {
    expect(readWpConfig(page({ ...good, settings: `${origin}/wp-admin/options-general.php?page=eh-feedback` }))?.settings).toBe(`${origin}/wp-admin/options-general.php?page=eh-feedback`);
    expect(readWpConfig(page({ ...good, settings: 'https://evil.example/wp-admin/' }))?.settings).toBe('');
    expect(readWpConfig(page({ ...good, settings: 'javascript:alert(1)' }))?.settings).toBe('');
  });

  it('0.11.0: reads the support note only with an https link and a dismiss form on this site', () => {
    const note = { text: 'Eh? is free.', label: 'Buy a coffee', url: 'https://ko-fi.example/eh', dismiss: { url: `${origin}/wp-admin/admin-post.php`, action: 'eh_feedback_support_dismiss', nonce: 'abc123def0' } };
    expect(readWpConfig(page({ ...good, support: note }))?.support).toEqual(note);
    for (const bad of [
      { ...note, url: 'http://ko-fi.example/eh' },
      { ...note, url: 'javascript:alert(1)' },
      { ...note, dismiss: { ...note.dismiss, url: 'https://evil.example/wp-admin/admin-post.php' } },
      { ...note, dismiss: { ...note.dismiss, nonce: '"><script>' } },
      { ...note, text: '' },
    ]) {
      expect(readWpConfig(page({ ...good, support: bad }))?.support).toBeNull();
    }
  });

  it('adds the trailing slash', () => {
    expect(readWpConfig(page({ ...good, root: `${origin}/wp-json/eh-feedback/v1` }))?.root.endsWith('/')).toBe(true);
  });

  it('refuses an address on another site (nothing is ever sent elsewhere)', () => {
    expect(readWpConfig(page({ ...good, root: 'https://evil.example/wp-json/eh-feedback/v1/' }))).toBeNull();
  });

  it('drops a refresh address on another site but keeps working', () => {
    expect(readWpConfig(page({ ...good, ajax: 'https://evil.example/admin-ajax.php' }))?.ajax).toBe('');
  });

  it('refuses missing pieces, junk and a login link that is not http(s)', () => {
    expect(readWpConfig(page('not json'))).toBeNull();
    expect(readWpConfig(page('[]'))).toBeNull();
    expect(readWpConfig(page({ ...good, nonce: '' }))).toBeNull();
    expect(readWpConfig(page({ ...good, user: { id: 5, name: 'x' } }))).toBeNull();
    expect(readWpConfig(page({ ...good, login: 'javascript:alert(1)' }))).toBeNull();
    expect(readWpConfig(document.implementation.createHTMLDocument('x'))).toBeNull();
  });
});
