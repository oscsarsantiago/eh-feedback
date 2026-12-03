import js from '@eslint/js';
import globals from 'globals';
import reactHooks from 'eslint-plugin-react-hooks';
import tseslint from 'typescript-eslint';

export default tseslint.config(
  { ignores: ['dist/', 'node_modules/'] },
  js.configs.recommended,
  ...tseslint.configs.recommended,
  reactHooks.configs.flat.recommended,
  {
    languageOptions: { globals: { ...globals.browser } },
    rules: {
      // api-wp.ts keeps the same argument lists as api.ts, so some are unused on purpose (named with a leading _).
      '@typescript-eslint/no-unused-vars': ['error', { argsIgnorePattern: '^_', varsIgnorePattern: '^_' }],
      // Loading data when a screen opens (fetch, then set state) is exactly what these effects do.
      'react-hooks/set-state-in-effect': 'off',
      // Stored XSS guard (PLAN.md section 5): user text is only ever rendered as plain text.
      'no-restricted-syntax': [
        'error',
        {
          selector: "JSXAttribute[name.name='dangerouslySetInnerHTML']",
          message: 'Never render raw HTML. Show user content as plain text.',
        },
        {
          selector: "MemberExpression[property.name=/^(innerHTML|outerHTML|insertAdjacentHTML)$/]",
          message: 'Never write raw HTML into the page.',
        },
      ],
    },
  },
  {
    // Browser check run by Node in CI (e2e/replay.e2e.mjs): Node globals, and it READS outerHTML to look for leaks.
    files: ['e2e/**'],
    languageOptions: { globals: { ...globals.node, ...globals.browser } },
    rules: { 'no-restricted-syntax': 'off' },
  },
);
