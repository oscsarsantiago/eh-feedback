// Ticket types in the form. The project's types and their questions come from the Worker
// (GET /v1/projects/:key/config); if that fails the form still works as a plain General comment.

export type FieldDef = { key: string; label: string; hint: string | null; max: number };
export type FormType = { key: string; name: string; icon: string | null; fields: FieldDef[] };

export const GENERAL: FormType = { key: 'general', name: 'General comment', icon: '💬', fields: [] };
const KNOWN = ['general', 'bug', 'content_change', 'design_tweak', 'question'];

// Wording of the main box for each type. Only General needs it filled in: everything else is optional.
export const COMMENT_PROMPT: Record<string, { label: string; placeholder: string }> = {
  general: { label: 'What would you like to tell us?', placeholder: 'Tell us in a sentence or two…' },
  bug: { label: 'Anything else? (optional)', placeholder: '' },
  content_change: { label: 'Anything else? (optional)', placeholder: '' },
  design_tweak: { label: 'What should change, and how?', placeholder: 'e.g. this button should be bigger and blue' },
  question: { label: 'What is your question or idea?', placeholder: 'Ask away…' },
};

/**
 * The first question, "What kind of feedback?", as big plain-words buttons (part 3 of the design
 * review). Built-in kinds get everyday words; a type we don't know keeps the project's own name.
 */
export const KIND_WORDS: Record<string, { label: string; hint: string }> = {
  bug: { label: 'Something is broken', hint: 'It does not work or looks wrong' },
  design_tweak: { label: 'Change how it looks', hint: 'Size, colour, spacing, layout' },
  content_change: { label: 'Change the words', hint: 'Click the text and rewrite it' },
  question: { label: 'Question or idea', hint: 'Ask or suggest something' },
  general: { label: 'Something else', hint: '' },
};

/** The buttons, in this order: the specific kinds first, "Something else" (General) last. */
export function kindChoices(types: FormType[]): { type: FormType; label: string; hint: string; icon: string | null }[] {
  const ordered = [...types.filter((t) => t.key !== 'general'), ...types.filter((t) => t.key === 'general')];
  return ordered.map((t) => ({ type: t, label: KIND_WORDS[t.key]?.label ?? t.name, hint: KIND_WORDS[t.key]?.hint ?? '', icon: t.icon }));
}

// The built-in Bug questions in plainer words ("What's wrong?" / "What should it be instead?").
// Only when the project still has the original wording: a label someone changed is kept.
const PLAINER: Record<string, { was: string; now: string }> = {
  what_happened: { was: 'What happened?', now: 'What’s wrong?' },
  expected: { was: 'What did you expect?', now: 'What should it be instead?' },
  steps: { was: 'How can we see it too?', now: 'How can we see it too? (optional)' },
};

export function fieldLabel(f: FieldDef): string {
  const p = PLAINER[f.key];
  return p && f.label === p.was ? p.now : f.label;
}

/** Reads the Worker's answer defensively. General always comes first; unknown types are ignored. */
export function parseConfig(data: unknown): FormType[] {
  const list = (data as { types?: unknown } | null)?.types;
  if (!Array.isArray(list)) return [GENERAL];
  const types: FormType[] = [];
  for (const t of list) {
    const o = (t ?? {}) as Record<string, unknown>;
    if (typeof o.key !== 'string' || !KNOWN.includes(o.key) || typeof o.name !== 'string') continue;
    if (types.some((x) => x.key === o.key)) continue;
    const fields: FieldDef[] = [];
    for (const f of Array.isArray(o.fields) ? o.fields.slice(0, 20) : []) {
      const fo = (f ?? {}) as Record<string, unknown>;
      if (typeof fo.key !== 'string' || typeof fo.label !== 'string') continue;
      fields.push({
        key: fo.key,
        label: fo.label.slice(0, 120),
        hint: typeof fo.hint === 'string' ? fo.hint.slice(0, 200) : null,
        max: typeof fo.max === 'number' && fo.max >= 1 && fo.max <= 5000 ? fo.max : 2000,
      });
    }
    types.push({ key: o.key, name: o.name.slice(0, 60), icon: typeof o.icon === 'string' ? o.icon.slice(0, 16) : null, fields });
  }
  // The comment-only fallback keeps the form usable whatever the project did to its types.
  const general = types.find((t) => t.key === 'general') ?? GENERAL;
  return [general, ...types.filter((t) => t.key !== 'general')];
}

export async function fetchConfig(api: string, project: string, doFetch: typeof fetch = fetch): Promise<FormType[]> {
  try {
    const res = await doFetch(`${api}/v1/projects/${project}/config`, {
      credentials: 'omit',
      referrerPolicy: 'no-referrer',
      signal: AbortSignal.timeout(6000),
    });
    if (!res.ok) return [GENERAL];
    return parseConfig(await res.json());
  } catch {
    return [GENERAL];
  }
}

/** Only the answers that belong to this type and are not blank (the Worker rejects anything else). */
export function collectAnswers(type: FormType, values: Record<string, string>): Record<string, string> {
  const out: Record<string, string> = {};
  for (const f of type.fields) {
    const v = (values[f.key] ?? '').replace(/\r\n?/g, '\n').trim();
    if (v) out[f.key] = v.slice(0, f.max);
  }
  return out;
}
