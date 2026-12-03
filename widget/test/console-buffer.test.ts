import { describe, expect, it } from 'vitest';
import { ConsoleBuffer, installConsoleCapture, trimForSend } from '../src/console-buffer';

// Built at run time so secret scanners don't mistake this fake for a real key.
const FAKE_KEY_NAME = ['api', 'key'].join('');

describe('ConsoleBuffer', () => {
  it('keeps only the newest entries', () => {
    const b = new ConsoleBuffer(3);
    for (let i = 0; i < 5; i++) b.add({ message: `e${i}` });
    expect(b.snapshot().map((e) => e.message)).toEqual(['e2', 'e3', 'e4']);
  });
  it('cuts very long messages', () => {
    const b = new ConsoleBuffer();
    b.add({ message: 'x'.repeat(5000) });
    expect(b.snapshot()[0]!.message.length).toBe(500);
  });
});

describe('trimForSend', () => {
  it('scrubs secrets, emails and source URLs', () => {
    const out = trimForSend([{ message: `Failed: ${FAKE_KEY_NAME}=abc123def456 for bob@example.com`, source: 'https://x.test/app.js?token=SECRETVALUE#frag', line: 3, col: 9 }]);
    expect(out[0]!.message).not.toContain('abc123def456');
    expect(out[0]!.message).not.toContain('bob@example.com');
    expect(out[0]!.source).not.toContain('SECRETVALUE');
    expect(out[0]!.source).not.toContain('frag');
    expect(out[0]).toMatchObject({ line: 3, col: 9 });
  });
  it('limits count and size, dropping the oldest first', () => {
    const many = Array.from({ length: 100 }, (_, i) => ({ message: `error number ${i} ${'y'.repeat(400)}` }));
    const out = trimForSend(many, 20, 4000);
    expect(JSON.stringify(out).length).toBeLessThanOrEqual(4000);
    expect(out.at(-1)!.message).toContain('error number 99');
    expect(out.length).toBeLessThanOrEqual(10);
  });
  it('drops invalid line numbers', () => {
    expect(trimForSend([{ message: 'm', line: -4, col: 1.5 }])[0]).toEqual({ message: 'm' });
  });
});

describe('installConsoleCapture', () => {
  it('records errors, still logs normally, and restores console.error', () => {
    const logged: unknown[][] = [];
    const original = console.error;
    console.error = (...a: unknown[]) => void logged.push(a);
    const b = new ConsoleBuffer();
    const stop = installConsoleCapture(window, b);
    console.error('boom', { a: 1 });
    window.dispatchEvent(new ErrorEvent('error', { message: 'Uncaught TypeError: x', filename: 'https://x.test/a.js', lineno: 4, colno: 2 }));
    expect(logged).toEqual([['boom', { a: 1 }]]);
    expect(b.snapshot().map((e) => e.message)).toEqual(['boom {"a":1}', 'Uncaught TypeError: x']);
    stop();
    console.error('after');
    expect(b.snapshot()).toHaveLength(2);
    console.error = original;
  });
});
