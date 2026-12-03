/**
 * Copies text. `navigator.clipboard` only exists on https:// or localhost pages, so on a plain
 * http:// site (for example a LocalWP address like mysite.local) it is missing. Then the older way
 * is used: a hidden text box, selected and copied. Returns false if neither worked.
 */
export async function copyText(text: string): Promise<boolean> {
  try {
    if (navigator.clipboard?.writeText) {
      await navigator.clipboard.writeText(text);
      return true;
    }
  } catch {
    // Fall through to the older way.
  }
  const box = document.createElement('textarea');
  box.value = text;
  box.setAttribute('readonly', '');
  box.style.position = 'fixed';
  box.style.top = '0';
  box.style.left = '0';
  box.style.opacity = '0';
  const before = document.activeElement as HTMLElement | null;
  document.body.appendChild(box);
  box.focus();
  box.select();
  let ok: boolean;
  try {
    ok = document.execCommand('copy');
  } catch {
    ok = false;
  }
  box.remove();
  before?.focus?.();
  return ok;
}

/** Copies a link; if the browser refuses, shows it in a box so the person can copy it by hand. */
export async function copyLinkOrShow(url: string): Promise<boolean> {
  if (await copyText(url)) return true;
  window.prompt('Copy this link (Ctrl+C or Cmd+C):', url);
  return false;
}
