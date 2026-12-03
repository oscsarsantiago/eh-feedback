# Widget ↔ server API (v1)

What the widget sends and what the server answers, as the hosted Worker (`worker/src/widget.ts`, `validate.ts`, `index.ts`) does it today. The widget code is `widget/src/api.ts` + `payload.ts` + `config.ts`.

**Why this file exists:** the later self-hosted WordPress edition (PLAN.md v2.5) must serve the same format so the same widget works against both backends. **Rule: changes stay backward compatible** (see "Versioning").

## 1. How the widget is configured (script tag)

```html
<script src="https://HOST/widget.js" data-project="pk_…" data-turnstile-site-key="0x…" data-api="https://API-HOST" async></script>
```

| Attribute | Required | Meaning |
|---|---|---|
| `data-project` | yes | Public project key, `pk_` + 32 lowercase hex characters |
| `data-turnstile-site-key` | for guests | Public Cloudflare Turnstile key |
| `data-api` | no | Server address (default: the address `widget.js` was loaded from). https only, except `localhost`, `127.0.0.1`, `[::1]`, `*.localhost`, `*.test` |

No cookies, no credentials: every request is sent with `credentials: omit` and `Referrer-Policy: no-referrer`. A signed-in member may add `Authorization: Bearer <session token>`.

## 2. Common rules

- Base path `/v1`. All bodies are JSON (`Content-Type: application/json`) except the screenshot upload.
- **Origin check:** the browser's `Origin` header must be an allowed domain of the project (exact host, `*.example.com` for subdomains, optional port). https only, except local development hosts. Anything else → `403 origin_not_allowed` (`404 unknown_project` on ticket create for a key that does not exist).
- **CORS:** answered only for an accepted origin, with `Access-Control-Allow-Origin: <that origin>` (never `*`), headers `Content-Type, Authorization`, `Max-Age 600`, no credentials. Browsers first send `OPTIONS` (preflight): `204` if allowed, `403` (empty body) otherwise.
- **Errors:** `{ "error": "<code>" }` with the HTTP status. Codes are stable strings; the widget shows plain-language text, never the code. Unknown codes must be treated as generic failures.
- **Rate limits** (answered `429 rate_limited`): ticket create 10 per minute per IP and 120 per minute per project; config, uploads and preflights 60 per minute per IP.
- Every response has `Cache-Control: no-store` and `X-Content-Type-Options: nosniff`.

## 3. Endpoints used by the widget

### `GET /v1/projects/:publicKey/config`
Ticket types and their extra questions, so the widget can build its form. Same key + origin checks. No body, no auth.

`200`:
```json
{ "types": [ { "key": "bug", "name": "Bug", "icon": "🐞", "fields": [ { "key": "steps", "label": "What did you do?", "hint": "…", "max": 2000 } ] } ] }
```
`key` is one of `general, bug, content_change, design_tweak, question`. `icon`, `hint`, `max` may be missing/null. Errors: `403 origin_not_allowed`, `429`. If this call fails the widget hides the type picker and sends without a type (= General).

### `POST /v1/projects/:publicKey/tickets`
Create a ticket. `Content-Type` must be `application/json` (`415 unsupported_media_type`), body at most 256 KB (`413 too_large`), valid UTF-8 JSON (`400 invalid_json`).

Request body (**unknown fields are rejected**, every string has a length limit, control characters other than tab/newline are rejected):

| Field | Type | Notes |
|---|---|---|
| `type` | string or null | One of the five type keys; must exist for the project (`400 invalid_type`). Null = General |
| `title` | string, ≤ 200, optional | |
| `body` | string, ≤ 20 000 | The comment. Something must be said: `body`, `capture.content_after`, or one answered custom field (`400 invalid_body`) |
| `custom_fields` | object of string → string | ≤ 30 entries, keys `^[a-z][a-z0-9_]{0,31}$`, values ≤ 5000; checked against the type's questions (unknown keys and over-long answers rejected) |
| `guest` | `{ name ≤120, email ≤320 }` | Required when **not** signed in. Not allowed together with `Authorization` |
| `turnstile_token` | string ≤ 2048 | Required for guests; verified server-side against the sending site's hostname (`403 turnstile_failed`). Not allowed when signed in |
| `capture` | object | See below. Required |
| `screenshot` | `{ content_type, size }` or null | `content_type` is `image/webp` or `image/jpeg`; `size` 1 … 2 097 152 bytes. Announces the upload; the file is sent separately |

`capture` (all optional except `page_url`):
`page_url` (≤ 2048, must be on the **same origin** as the request; query secrets are scrubbed), `element_selector` (≤ 2048), `pin_x`, `pin_y`, `element_offset_x`, `element_offset_y` (numbers, viewport coordinates), `viewport_w`, `viewport_h`, `screen_w`, `screen_h` (integers 0–100 000), `device_pixel_ratio` (0–20), `browser` (≤80), `browser_version` (≤40), `os` (≤80), `device` (≤80), `console_errors` (≤ 50 items of `{ message ≤2000, source?, line?, col?, at? }`), `capture_status` (`ok | failed | timed_out | manual_screen_share | skipped`), `capture_reason` (≤ 500), `content_before`, `content_after` (≤ 20 000; only for type `content_change`, where both are required and must differ), `content_dynamic` (boolean, only with `content_change`).
`capture_status` is `ok` or `manual_screen_share` exactly when a `screenshot` is announced.

Other errors: `400 invalid_<field>` (e.g. `invalid_capture.page_url`, `invalid_guest.email`), `400 guest_required`, `400 invalid_guest`, `401 invalid_session` / `bad_authorization`, `403 no_project_access`, `502 database_error`.

`201`:
```json
{ "ref": "ACME-12", "number": 12, "upload": { "url": "https://API-HOST/v1/uploads/<token>", "method": "PUT", "headers": { "Content-Type": "image/webp" }, "expires_at": "2026-11-29T12:00:00.000Z" } }
```
`upload` is `null` when no screenshot was announced. The link is valid for 5 minutes and for exactly one file. The widget only uploads to the same origin as its API address.

### `PUT /v1/uploads/:token`
Upload the screenshot to the link from the previous answer. Body = the raw image bytes, `Content-Type` exactly as announced. The server checks the real file type from its first bytes (`415 not_an_image`), the size against the announced size and 2 MB (`413 too_large`), that the `Origin` equals the origin the link was made for (`403 origin_not_allowed`), expiry/tampering (`403 invalid_upload_link`), a second upload to the same link (`409 already_uploaded`), an empty file (`400 empty_upload`). `204` on success, no body. The ticket exists even if the upload fails; the widget shows a friendly note.

## 4. Not used by the widget
Dashboard routes (`/v1/tickets/:id/screenshot`, `/v1/tickets/:id`, `/v1/invites`, `/v1/invites/start`, `/v1/files/:token`) are for the dashboard and are **not** part of this contract (see `worker/README.md`).

## 5. Versioning and compatibility
- The version is the path prefix (`/v1`). A breaking change gets `/v2` and `/v1` keeps working until every deployed widget is gone.
- **Allowed without a new version:** new endpoints, new *optional* request fields, new response fields, new error codes, new ticket type keys.
- **Not allowed in `/v1`:** removing or renaming a field, making an optional field required, changing a field's meaning, tightening a limit below what a published widget sends.
- Servers must ignore unknown **response** fields (the widget does). Today the server rejects unknown **request** fields, so a widget may only send fields the server already knows: deploy the server first, widget second.
- A self-hosted edition must implement the same endpoints, field limits, error codes and origin/Turnstile/rate-limit rules, so the same widget file works against either backend.

## 6. WordPress variant (self-hosted plugin, W2)

The plugin ships its own build of the widget (`vite build --mode wp` → `wp-plugin/eh-feedback/assets/eh-widget.js`) and serves the routes itself under the WordPress REST namespace `eh-feedback/v1` (code: `wp-plugin/eh-feedback/includes/class-eh-feedback-rest.php`). The hosted `/v1` routes above are unchanged. Same field names, limits and error codes, with these differences:

**Settings:** no `data-*` attributes. The plugin prints a JSON block (data, not code) before the widget file:
```html
<script type="application/json" id="eh-feedback-config">{"session":"https://site/wp-json/eh-feedback/v1/session","tickets":"https://site/wp-json/eh-feedback/v1/tickets","nonce":"0123456789","login":"https://site/wp-login.php","ajax":"https://site/wp-admin/admin-ajax.php"}</script>
```
Full addresses are given (sites without pretty permalinks use `?rest_route=`). `session` and `tickets` must be on the page's own origin or the widget does not start; `login`/`ajax` elsewhere are just left out. `nonce` is only printed for logged-in visitors (page caches stay safe). No Turnstile code is in this build.

Optional `recorder` and `record` (W4b): address of the plugin's screen recorder file (`assets/eh-recorder.js`) and the owner's recording mode. Printed only when recording is not off and this person may send feedback (logged in with a role that may send; logged out only while guests are on). `record`: `"link"` (default) = the widget loads the recorder only when the page address has `?feedback=1` or the 1-hour `eh_feedback=1` cookie such a link sets (the widget sets it); `"everyone"` = always; anything else is read as `"link"`. The recorder must be on the page's own origin. Older widgets ignore both.

**Requests:** `credentials: same-origin` (the WordPress login cookie) plus `X-WP-Nonce` when there is a nonce. A logged-in caller without a valid nonce gets `403 rest_cookie_invalid_nonce`; the widget then asks `admin-ajax.php?action=rest-nonce` for a fresh one (WordPress core) and otherwise carries on as logged out. POST requests must carry an `Origin` of this site (`403 origin_not_allowed`): the home and WordPress addresses, plus any added with the filter `eh_feedback_allowed_origins` (sites served under several host names). The page address must have the same origin as the request.

| Route | What |
|---|---|
| `GET session` | `{ logged_in, name, can_submit, guests_enabled, form_token, types?, team? }`. `types` (same shape as hosted `config`) only when the caller may send. `form_token` only for guests while guests are on. `team` (0.13.3) only for team members who may send: `{ people: [{ id, name, you }], actions: ["fix", "reply", "review", "decide"], columns: [{ id, name, done }] }` (the team, for "Assign to"; `columns` (0.14.3) are the board columns for "Status", in board order, at most 100). Public; never cached; older widgets ignore `team` |
| `POST tickets` | As hosted `POST …/tickets`. `guest` required when logged out, refused when logged in (`400 invalid_guest`). `turnstile_token` accepted and ignored. New optional fields: `form_token` (string ≤ 512, required for guests) and `hp` (string ≤ 200, the hidden trap field, must be empty). `screenshot.content_type` may also be `image/png`. The `upload` in the answer has `method: "POST"` (some hosts block PUT). New answer field `follow` (W2b): `"email"` when the guest was emailed a way to follow the ticket (the widget says "Check your email to follow your ticket"), else `null`. It is the same for new, existing and rate-limited emails (no account probing); older widgets ignore it. New optional field `team` (0.13.3, team members only, else `403 no_permission`): `{ priority?: low|normal|high|urgent, visibility?: members|client, assignee_id?, next_action? }`; `assignee_id` (a team member) and `next_action` (one of `actions`) go together; the ticket is then handed to that person like a handoff. Since 0.14.3 also `column_id?` (a board column id; badly formed: `400 invalid_team.column_id`, not on the board: `400 invalid_column`; the ticket starts in that column) and `due_date?` (`YYYY-MM-DD`, a real date, else `400 invalid_team.due_date`). Older widgets don't send them; the ticket then starts in the first column with no due date. New answer field `view` (0.11.1): the short ticket link (`site/?eh=n`; the older `site/?eh=EH-n` still works) for logged-in senders, else `null`; the widget shows a "View ticket" button only when it is on the page's own site (opening it runs the usual login + "may see this ticket" check); older widgets ignore it. `ref` is `#n` (was `EH-n`): only shown as text, so older widgets keep working |
| `POST uploads/<link>` | As hosted `PUT /v1/uploads/:token`, but POST. A logged-in sender needs the nonce again; the link only works for the person it was made for. Also takes the recording (W4b) on its own link: `Content-Type: application/gzip`, checked for real (gzip, at most 2 MB, at most 10 MB unpacked, JSON `{"v":1,"events":[{type,data,timestamp},...]}` with event kinds 0-4, a Meta event first, a full page copy, at most 50,000 events over at most 2 minutes), else `415 not_a_recording`. A screenshot link never takes a recording and the other way round |
| `GET tickets/<id>/screenshot` | Dashboard only (not used by the widget): the file, after the "may see this ticket" check; nonce via header or `?_wpnonce=` |
| `GET tickets/<id>/recording` | Dashboard only (W4b): the recording file as uploaded (`application/gzip`, download), same check as the screenshot |
| `GET player` | Dashboard only (W4b): the sandboxed recording player page (no data in it; nonce via `?_wpnonce=`). Its policy sandboxes it (`sandbox allow-scripts`), lets only `assets/eh-player.js` run and blocks every request except pictures and fonts from the site |

**Screen recording (W4b), new optional fields, backward compatible:** `POST tickets` may carry `recording: { "content_type": "application/gzip", "size": 1..2097152 }` (announced like the screenshot; anything else: `400 invalid_recording.content_type` / `invalid_recording.size`). The answer always has `recording_upload`: an upload link like `upload` (`method: "POST"`, `headers: {"Content-Type": "application/gzip"}`, 5 minutes, one file) when a recording was announced, recording is not off and this person may send feedback (`Eh_Feedback_Recordings::may_record()`; the server can't see the `?feedback=1` link, the widget decides that part), else `null`. Older widgets send no recording and ignore the field. The hosted Worker is unchanged (the hosted widget never records).

**Ticket text format (0.9.0), widget unchanged:** everything the widget sends stays plain text (`body_format` `'text'` on the server; the widget's form has no rich text). Only the WordPress board writes rich text (`'md'`, a small Markdown subset, see `dashboard/src/richtext.ts`) when someone edits a ticket's text or writes a comment, through dashboard-only routes (`POST tickets/<id>/text`, `POST tickets/<id>/comments/<cid>/update`, and an optional `format` on `POST tickets/<id>/comments/add`). Nothing in sections 3-6 changed for the widget.

**Errors:** WordPress' shape `{ "code": "...", "message": "...", "data": { "status": 400 } }`; `code` holds the same stable codes as `error` does hosted (the widget reads either). Extra codes: `login_required` (401, guests switched off), `no_project_access` (403, role without access), `rest_cookie_invalid_nonce` (403), `spam_suspected` (400, trap filled or missing/forged form token), `too_fast` (400, sent < 3 s after the form token was issued), `form_expired` (400, token older than 2 h), `rate_limited` (429), `rest_invalid_json` (400, WordPress' own check of broken JSON).

**Rate limits (defaults, filter `eh_feedback_rate_limits`):** guests 5 per 10 min and 30 per day per visitor address (IPv6 per /64), 5 per hour and 20 per day per email (no shared cap for all guests together); logged-in people 30 per 10 min; `session` 120 and uploads 80 per 10 min per address (a ticket can have two files since W4b). Guest sign-ups (W2b): at most 10 tickets per visitor address per day start or join a sign-up; follow-up emails at most 3 per hour and 6 per day per email and 10 per hour per visitor address; login-link button presses 20 per 10 min and "send me a new link" requests 10 per hour per address; at most 3 working links per email at once. Over a limit the ticket is still saved and the answer is unchanged; only the sign-up or email is skipped.

**Login links (W2b, not REST):** `site/?eh-login=<64 hex>` (new emails; opening shows a button that POSTs back to the same address, which creates the account; single use, 15 minutes), `site/?eh-new-link` (form to ask for a new one) and `site/?eh-claim=<hex claims>.<signature>` (existing accounts; log in first, 14 days). Code: `class-eh-feedback-accounts.php`.
