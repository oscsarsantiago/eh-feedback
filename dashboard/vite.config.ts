import react from '@vitejs/plugin-react';
import { fileURLToPath } from 'node:url';
import { defineConfig, loadEnv } from 'vite';
import { buildHeadersFile } from './csp.ts';

const here = (path: string) => fileURLToPath(new URL(path, import.meta.url));

// Two builds of the same screens, like the widget:
//   vite build            -> dist/, the hosted dashboard (Supabase + Worker, Cloudflare Pages)
//   vite build --mode wp  -> ../wp-plugin/eh-feedback/assets/eh-dashboard.js, shipped inside the WordPress
//                            plugin: the data comes from the site's own REST routes (src/api-wp.ts replaces
//                            src/api.ts), the login is WordPress', and there is no Supabase code in it.
export default defineConfig(({ mode }) => {
  const wp = mode === 'wp';
  const env = loadEnv(mode, process.cwd(), 'VITE_');
  const test = { environment: 'jsdom', include: ['test/**/*.test.{ts,tsx}'], setupFiles: ['test/setup.ts'] };

  if (mode === 'player') {
    // ../wp-plugin/eh-feedback/assets/eh-player.js: the screen-recording player (W4b). Runs only inside the ticket's
    // sandboxed frame (the plugin's /player page). No React, no data access: it gets the recording from the board.
    return {
      define: { 'process.env.NODE_ENV': JSON.stringify('production') },
      build: {
        target: 'es2022',
        sourcemap: false,
        minify: true,
        cssCodeSplit: false,
        lib: { entry: here('src/player/main.ts'), formats: ['iife'], name: 'EhFeedbackPlayer', fileName: () => 'eh-player.js' },
        outDir: '../wp-plugin/eh-feedback/assets',
        emptyOutDir: false,
      },
      test,
    };
  }

  if (wp) {
    return {
      plugins: [react()],
      define: { __EH_WP__: 'true', 'process.env.NODE_ENV': JSON.stringify('production') },
      resolve: {
        // The screens import ./api, ./auth, ./config and ./supabase: in this build they get the WordPress versions.
        alias: [
          // React comes from WordPress (see `external` below); JSX goes through src/wp-jsx-runtime.ts.
          { find: /^react\/jsx-(?:dev-)?runtime$/, replacement: here('src/wp-jsx-runtime.ts') },
          { find: /^(?:\.\.?\/)api$/, replacement: here('src/api-wp.ts') },
          { find: /^(?:\.\.?\/)auth$/, replacement: here('src/auth-wp.tsx') },
          { find: /^(?:\.\.?\/)config$/, replacement: here('src/config-wp.ts') },
          { find: /^(?:\.\.?\/)supabase$/, replacement: here('src/supabase-wp.ts') },
        ],
      },
      build: {
        target: 'es2022',
        sourcemap: false,
        minify: true,
        cssCodeSplit: false,
        // One self-contained file (the styles are inside it, for the Shadow DOM). The plugin's
        // assets folder also holds the widget: never wipe it.
        lib: { entry: here('src/main-wp.tsx'), formats: ['iife'], name: 'EhFeedbackDashboard', fileName: () => 'eh-dashboard.js' },
        // W6: React is NOT bundled. The plugin loads WordPress' own copy (script handles 'react' and
        // 'react-dom', globals React / ReactDOM; 18.x on WordPress 6.3+, newer on newer WordPress), as
        // wordpress.org's Plugin Check requires. `npm run e2e -w dashboard` runs this file on React 18 and 19.
        rollupOptions: {
          external: ['react', 'react-dom', 'react-dom/client'],
          output: { globals: { react: 'React', 'react-dom': 'ReactDOM', 'react-dom/client': 'ReactDOM' } },
        },
        outDir: '../wp-plugin/eh-feedback/assets',
        emptyOutDir: false,
      },
      test,
    };
  }

  return {
    plugins: [
      react(),
      {
        // Writes dist/_headers (Cloudflare Pages) with the strict Content Security Policy.
        name: 'eh-security-headers',
        generateBundle() {
          this.emitFile({
            type: 'asset',
            fileName: '_headers',
            source: buildHeadersFile(env.VITE_SUPABASE_URL ?? '', env.VITE_API_URL ?? ''),
          });
        },
      },
    ],
    define: { __EH_WP__: 'false' },
    build: { target: 'es2022', sourcemap: false },
    test,
  };
});
