// Word-by-word difference between the text before and after a content change.
// Pure text in, plain text pieces out: the screen shows each piece as a React text child, never as HTML.

export type DiffPiece = { kind: 'same' | 'removed' | 'added'; text: string };

// A very long text would make the comparison slow; show it as one removal and one addition instead.
const MAX_WORDS = 1500;

function words(s: string): string[] {
  return s.split(/(\s+)/).filter((w) => w.length > 0);
}

function push(out: DiffPiece[], kind: DiffPiece['kind'], text: string): void {
  const last = out[out.length - 1];
  if (last && last.kind === kind) last.text += text;
  else out.push({ kind, text });
}

export function diffWords(before: string, after: string): DiffPiece[] {
  const a = words(before);
  const b = words(after);
  const out: DiffPiece[] = [];
  if (a.length > MAX_WORDS || b.length > MAX_WORDS) {
    if (before) out.push({ kind: 'removed', text: before });
    if (after) out.push({ kind: 'added', text: after });
    return out;
  }
  // Longest common run of words: len[i][j] = best match of a[i..] with b[j..].
  const len: Uint16Array[] = Array.from({ length: a.length + 1 }, () => new Uint16Array(b.length + 1));
  for (let i = a.length - 1; i >= 0; i--) {
    for (let j = b.length - 1; j >= 0; j--) {
      len[i]![j] = a[i] === b[j] ? len[i + 1]![j + 1]! + 1 : Math.max(len[i + 1]![j]!, len[i]![j + 1]!);
    }
  }
  let i = 0;
  let j = 0;
  while (i < a.length && j < b.length) {
    if (a[i] === b[j]) {
      push(out, 'same', a[i]!);
      i++;
      j++;
    } else if (len[i + 1]![j]! >= len[i]![j + 1]!) {
      push(out, 'removed', a[i++]!);
    } else {
      push(out, 'added', b[j++]!);
    }
  }
  while (i < a.length) push(out, 'removed', a[i++]!);
  while (j < b.length) push(out, 'added', b[j++]!);
  return out;
}
