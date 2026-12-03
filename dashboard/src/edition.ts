// Which build this is. Chosen when building (like the widget), never at run time:
// the WordPress build is a different bundle that talks only to the site's own REST routes.
export const isWp: boolean = typeof __EH_WP__ !== 'undefined' && __EH_WP__;

/** Where the screens live: the page itself, or (WordPress build) a Shadow DOM so the theme's CSS can't reach them. */
export function appRoot(): Document | ShadowRoot {
  return document.getElementById('eh-feedback-root')?.shadowRoot ?? document;
}
