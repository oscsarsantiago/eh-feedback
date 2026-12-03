# wp-plugin: Eh? Feedback for WordPress

The self-hosted Eh? Feedback (the MVP since the 2026-11-30 pivot, `PLAN.md` section W). Everything lives inside the customer's WordPress: own database tables, screenshots in a private uploads folder (W2), WordPress logins. It makes **no outside connections** (a test checks this).

**Status (W2, 0.3.0):** tables, roles + permissions, settings page, the feedback button (built in), ticket intake with guest spam checks, private screenshots. No board yet (W3). Build the widget into the plugin first: `npm run build -w widget` (from the repository root).

## Install
1. Build the zip (below) or download it from CI.
2. WordPress: **Plugins → Add New → Upload Plugin**, choose the zip, **Install Now**, **Activate**. The tables are created on activation (and on the next page load after an update).
3. **Settings → Eh? Feedback** (owners only): who can do what, clients see own / all clients' feedback, guests on/off, delete data on uninstall.

## Who can do what
Every WordPress role on the site is listed, including custom ones from other plugins. Each maps to **Owner** (everything + settings), **Team member** (all feedback, moves, assigns, edits the board), **Client** (sends feedback, sees own; or all clients' if allowed) or **No access**. Roles nobody changed follow their WordPress capabilities: `manage_options` → Owner, `edit_others_posts` → Team, `read` → Client, else No access. Administrators are always Owners. Multisite: per site; super admins are Owners. Logged-out visitors are Guests (off by default).

The rules are in one file, `includes/class-eh-feedback-permissions.php`; plain-language version in `docs/permissions.md`.

## Files
| File | What |
|---|---|
| `eh-feedback/eh-feedback.php` | Entry: loads classes, activation, upgrade check |
| `includes/class-eh-feedback-schema.php` | Tables (dbDelta), version, default board, uninstall |
| `includes/class-eh-feedback-store.php` | Safe row helpers (sets UUID + times), ticket numbers |
| `includes/class-eh-feedback-roles.php` | Role mapping, our capabilities, guest-account safety |
| `includes/class-eh-feedback-permissions.php` | **Every permission rule** |
| `includes/class-eh-feedback-links.php` | Ticket codes (#142) and short links `site/?eh=142` (older `?eh=EH-142` still works) |
| `includes/class-eh-feedback-settings.php` | Settings option + cleaning |
| `includes/class-eh-feedback-admin.php` | Settings page |
| `includes/class-eh-feedback-visibility.php` | Who sees the button (logged in / everyone / `?feedback=1`) |
| `includes/class-eh-feedback-rest.php` | REST routes: session, tickets, uploads, screenshot file |
| `includes/class-eh-feedback-intake.php` | Every check of a ticket sent by the widget |
| `includes/class-eh-feedback-guard.php` | Guest spam checks + rate limits |
| `includes/class-eh-feedback-files.php` | Private screenshot folder, file type check, "reachable from outside?" |
| `includes/class-eh-feedback-scrub.php` | Removes secrets/emails from captured details |
| `includes/class-eh-feedback-frontend.php` | Adds the button + its settings block to pages |
| `assets/eh-widget.js` | The widget (built from `widget/`, not in git) |
| `uninstall.php` | Keeps data unless "delete all data" is ticked |

## Build the zip
```powershell
cd wp-plugin
node bin/build-zip.mjs      # writes dist/eh-feedback-<version>.zip; checks the version numbers match
```
Version lives in three places: plugin header + `EH_FEEDBACK_VERSION` in `eh-feedback.php`, `Stable tag` in `readme.txt`.

## Checks (CI)
- Job `wp-plugin`: PHP syntax, WordPress Coding Standards (`vendor/bin/phpcs`), plain-PHP tests (`php tests/run.php`: widget visibility + **no outside connections**), zip build.
- Job `wp-plugin-check` (W6): wordpress.org's Plugin Check on the built zip in a throwaway WordPress (wp-cli, no Docker); fails on errors. Report and manual steps: `docs/security-review-w6.md`.
- `eh-feedback/licenses.txt`: licences of the bundled libraries, made by `node wp-plugin/bin/third-party-licenses.mjs` (run it after a dependency update; CI fails if it is stale).
- Job `wp-plugin-tests`: PHPUnit integration tests in a real WordPress + MySQL (`tests/phpunit/`): tables, installer, uninstall, role mapping, every permission rule. Runs PHP 7.4 + WordPress 6.3, PHP 8.4 + latest, and latest as multisite.

To run the integration tests yourself you need PHP, Composer and MySQL (this PC has none; CI is the authority):
```bash
composer update
bash bin/install-wp-tests.sh wordpress_test root root 127.0.0.1 latest
vendor/bin/phpunit
```

## The board (W3)
- **Where:** wp-admin menu **Feedback**, and the shortcode `[eh_feedback]` on any page. Same screens, same rules; the REST routes are in `includes/class-eh-feedback-board.php` and the page/shortcode in `includes/class-eh-feedback-dashboard.php`.
- **Built from `dashboard/`:** `npm run build` (repo root) also writes `eh-feedback/assets/eh-dashboard.js` (git-ignored). The zip build refuses to run without it and without `eh-widget.js`. It runs inside a Shadow DOM and loads nothing from outside (checked by `tests/no-outside-connections.php`).
- **Short links:** `site/?eh=142` (change the number to open another ticket; older `?eh=EH-142` links still work) open the ticket in the board (clients on the shortcode page if there is one, else wp-admin). Filter `eh_feedback_ticket_view_url` changes the destination.
