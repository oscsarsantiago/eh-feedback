# widget

The Eh? Feedback button that goes on a client's website. One script tag; it adds a floating **Feedback** button. A visitor clicks it, clicks the spot they mean, types a sentence (guests also give name + email) and sends. The screenshot, browser, screen size, page address and recent errors are captured automatically.

Built with TypeScript + Vite into **one file** (`dist/widget.js`, about 18 KB gzipped; the build fails if it passes 30 KB). It lives in a closed Shadow DOM so it can't break the client's page or be drawn into screenshots, creates no globals, and holds **no secrets** (only the public project key and the public Turnstile site key).

## Put it on a website

```html
<script src="https://YOUR-WIDGET-HOST/widget.js"
        data-project="pk_xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx"
        data-turnstile-site-key="0xYOUR_TURNSTILE_SITE_KEY"
        data-api="https://YOUR-WORKER.example.com"
        async></script>
```

- `data-project`: the project's public key (from the dashboard). Required.
- `data-turnstile-site-key`: the public Turnstile key (see `worker/README.md`). Required for guests. The site's address must be listed on that Turnstile widget **and** in the project's allowed domains.
- `data-api`: the Worker's address. Optional; defaults to the address `widget.js` was loaded from.
- Hide anything private from screenshots with `data-feedback-private` on the element. Password, card and other form fields are always hidden.

## Try it without any accounts (2 minutes, no Docker)

A small pretend API saves tickets to the screen and screenshots to `widget/demo/out/`. Good for trying the look and feel. It does **not** test the real security checks.

1. Open two terminals in the `widget` folder.
2. Terminal 1: `npm run demo:api`
3. Terminal 2: `npm run dev`
4. Open http://localhost:5174/demo/index.html, click **Feedback**, click a spot, type, send.
5. Terminal 1 prints the ticket; open the saved `.webp` in `widget/demo/out/`: the form fields and the pink box should be grey.

## Try it for real (real Worker + local database)

Needs Docker Desktop (see `supabase/README.md`; there is no Docker on the main PC yet, so this path is **not tested yet**).

1. Start the local database (`supabase/README.md`) and the Worker (`worker/README.md`, "Local development"). Use Cloudflare's always-passes test secret for `TURNSTILE_SECRET_KEY` (already in `.dev.vars.example`).
2. The demo page runs at `localhost:5174`, so that exact address must be an allowed domain. In the local Supabase Studio (http://127.0.0.1:54323 → SQL editor) run:
   ```sql
   update projects set allowed_domains = allowed_domains || '{localhost:5174}' where ticket_prefix = 'ACME';
   select public_key from projects where ticket_prefix = 'ACME';
   ```
3. In the `widget` folder run `npm run dev` and open `http://localhost:5174/demo/index.html?key=PASTE_THE_PUBLIC_KEY_HERE`.
4. Send feedback. In Supabase Studio the new row appears in `tickets` (and `ticket_guest_contacts`); the screenshot is in the Worker's local bucket.

The demo page uses Cloudflare's published test site key (`1x00000000000000000000AA`), which always passes.

## Commands

From the repo root: `npm run lint | typecheck | test | build` (runs every workspace). In this folder: `npm run dev` (demo server on port 5174), `npm run demo:api` (pretend API on 8787).

## How it works (files in `src/`)

| File | Job |
|---|---|
| `index.ts` | Starts everything from the script tag; never throws into the page |
| `ui.ts`, `styles.ts` | Shadow DOM UI: button → pick a spot → form → thank-you or friendly error; focus trap, Esc, labels, touch |
| `selector.ts` | CSS selector + offset for the clicked element (ignores generated ids) |
| `capture.ts`, `fonts.ts`, `mask.ts` | Screenshot of the visible screen (modern-screenshot, WebP), 8 s limit, masking, font fix, scroll blocked meanwhile |
| `info.ts` | Browser, OS, device, screen and window size |
| `console-buffer.ts`, `scrub.ts` | Last 50 page errors, scrubbed and trimmed before sending |
| `form-types.ts` | Ticket types for the form: fetched from the Worker (`/config`), falls back to a plain General comment if that fails; wording of the main box per type |
| `content-edit.ts`, `text-edit-ui.ts` | Content change: click text on the page, rewrite it in our own floating box (the page is never edited). Refuses form fields and `data-feedback-private`; flags text the page changes by itself |
| `payload.ts`, `api.ts` | Builds the JSON the Worker expects; create ticket → upload screenshot; plain-language errors |
| `turnstile.ts` | Loads Cloudflare's check only when the form opens |

Flow: the screenshot starts the moment a spot is clicked (hidden behind the typing), then **ticket first, upload second**. A failed screenshot never blocks the ticket.
