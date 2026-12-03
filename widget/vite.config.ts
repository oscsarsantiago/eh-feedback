import { defineConfig } from 'vitest/config';

// One self-contained file per build (everything inlined, no extra chunks, no CSS file).
//   vite build                  -> dist/widget.js, the hosted widget (Worker + Cloudflare Turnstile)
//   vite build --mode wp        -> ../wp-plugin/eh-feedback/assets/eh-widget.js, shipped inside the WordPress plugin:
//                                  talks only to the site's own REST routes, contains no Turnstile code.
//   vite build --mode recorder  -> ../wp-plugin/eh-feedback/assets/eh-recorder.js, the 15 s screen recorder (W4b,
//                                  rrweb). A separate file so the button stays small; the widget loads it only for
//                                  people the plugin allows to record.
export default defineConfig(({ mode }) => {
  const wp = mode === 'wp';
  const recorder = mode === 'recorder';
  const plugin = wp || recorder;
  return {
    define: { __EH_WP__: JSON.stringify(plugin) },
    build: {
      target: 'es2020',
      lib: recorder
        ? { entry: 'src/recorder/entry.ts', formats: ['iife'], name: 'EhFeedbackRecorder', fileName: () => 'eh-recorder.js' }
        : { entry: 'src/index.ts', formats: ['iife'], name: 'EhFeedback', fileName: () => (wp ? 'eh-widget.js' : 'widget.js') },
      outDir: plugin ? '../wp-plugin/eh-feedback/assets' : 'dist',
      minify: true,
      sourcemap: false,
      cssCodeSplit: false,
      // The plugin's assets folder holds other files too: never wipe it.
      emptyOutDir: !plugin,
    },
    test: { environment: 'jsdom', include: ['test/**/*.test.ts'] },
  };
});
