import { VISIBILITY_ORDER, VISIBILITY_WORDS } from '../types';

/** The "Who can see it" choices, the same words in every picker (shared/words.ts). */
export const VISIBILITY_PAIRS: [string, string][] = VISIBILITY_ORDER.map((v) => [v, VISIBILITY_WORDS[v]]);

export function VisibilityOptions() {
  return (
    <>
      {VISIBILITY_PAIRS.map(([v, label]) => (
        <option key={v} value={v}>
          {label}
        </option>
      ))}
    </>
  );
}
