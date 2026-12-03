# Eh? Feedback

**Got a problem? Just say Eh?** Website feedback that stays on your own WordPress site.

Clients click the spot they mean on your website, type a sentence and send it. A ticket with a
screenshot and technical details lands on a board inside your WordPress. Nothing is sent to the
developer or any other service.

This repository is the readable source of the WordPress plugin, including the source of the
compressed JavaScript files it ships.

## What is where

| Folder | What |
|---|---|
| `wp-plugin/eh-feedback/` | The WordPress plugin itself (PHP, readme.txt). |
| `widget/` | Source of the feedback button and screen recorder (`assets/eh-widget.js`, `assets/eh-recorder.js`). TypeScript. |
| `dashboard/` | Source of the board and the recording player (`assets/eh-dashboard.js`, `assets/eh-player.js`). TypeScript + React (the plugin uses the React that ships with WordPress). |
| `shared/` | Words used by both the board and the button. |
| `wp-plugin/tests/` | PHPUnit tests (need a WordPress test install with MySQL). |
| `docs/` | Who may do what (`permissions.md`) and the button-to-server format (`widget-api.md`). |

## Build the plugin

Needs Node.js 24 and npm.

```sh
npm ci
npm run build                      # builds the button, recorder, board and player into wp-plugin/eh-feedback/assets/
node wp-plugin/bin/build-zip.mjs   # makes wp-plugin/dist/eh-feedback-<version>.zip
```

Checks: `npm run lint`, `npm run typecheck`, `npm test`. PHP coding standards: `composer install`
in `wp-plugin/`, then `vendor/bin/phpcs`.

## Licence

GPL-2.0-or-later (see `LICENSE`). Bundled open-source libraries and fonts and their licences are
listed in `wp-plugin/eh-feedback/licenses.txt`.

## Security

Please report security problems privately: see `SECURITY.md`.
