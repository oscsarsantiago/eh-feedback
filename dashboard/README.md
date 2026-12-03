# dashboard

The place where team members review feedback: sign in, pick a project, see tickets on a board, open one to read the comment, screenshot and technical details, and chat in its comment thread. React + Vite single-page app for Cloudflare Pages. Team members and clients use the same app; what each sees is decided by the database (see `docs/permissions.md`).

## What it does (v1a)
- **Magic-link login** (no password). Only people who already have an account can get a link; strangers cannot sign themselves up.
- **Workspace and project picker**, plus "New project" (name, ticket code, allowed website domains) and the code snippet to put on a website.
- **Board**: columns come from the database. Add, rename, move left/right and delete columns (deleting asks where its tickets go; tickets are never deleted with a column). Drag a ticket to another column or position. Without a mouse: focus a ticket and press **Alt + arrow keys**, or use the "Move" list on the ticket (also what works on a phone).
- **Ticket**: comment, screenshot with the pin drawn on it, browser/system/sizes/page/clicked element, console errors, comment thread, history (moves are written to `activity` by the database). Members set column, visibility (team only / team and client), priority, assignee, reviewer and deadline; clients see them read-only.
- **Clients (step 7):** see only projects they were invited to and the tickets the project lets them see; can comment (always visible to the team) and **Approve / Reopen** a ticket in a Done column. No moving, no column editing, no assigning (the controls are hidden, and the database refuses anyway).
- **Invites:** members invite clients per project ("Clients and settings" on the board), see open invites and cancel them, remove clients (instant). Owners invite team members from the projects page. If email isn't set up the invite link is shown to copy. The person opens `/invite#…`, gets a magic link for that email, and accepts.
- **Share links:** `/t/ACME-142` ("Copy link" on a ticket). Needs login; anything you can't see shows a neutral "Not found".
- **Done columns:** column menu → "Mark as Done column". Tickets moved there wait for client sign-off.

## Safety
- Everything people type is shown as **plain text**. The code never uses `dangerouslySetInnerHTML` (ESLint forbids it, and `innerHTML`). A test feeds hostile text through the screens.
- `npm run build` writes `dist/_headers` with a strict Content Security Policy (no inline scripts, no `eval`, data only to Supabase and the Worker, no framing). Cloudflare Pages applies it automatically.
- The only values in the app are the Supabase URL, the **anon (public) key** and the Worker URL. What a person may read or change is decided by the database rules, using their own login.
- Screenshots are never public: the app asks the Worker for a link that lives 5 minutes, and only loads it if it points at the Worker's own address.
- Members choose who sees each comment; the default is "Team only" (the safe choice). Clients' comments are always visible to the team.

## Run the checks
From the repo root: `npm run lint`, `npm run typecheck`, `npm test`, `npm run build` (these also run every other part). No accounts needed: tests fake the database.

## Run it on your computer (dashboard + Worker + database together)
You need once: **Docker Desktop** (https://www.docker.com/products/docker-desktop/, install and start it; the database runs inside it) and **Node 24**. The first database start downloads about 2 GB. Use three PowerShell windows, all starting in the repo folder.

**1. Database** (leave running)
```powershell
npx supabase@3.4.0 start
```
When it finishes it prints a list. Copy the **URL**, the **anon / publishable key** and the **service_role / secret key**. Then fill it with demo data:
```powershell
npx supabase@3.4.0 db reset
```

**2. Worker (the API)**: create `worker\.dev.vars` by copying `worker\.dev.vars.example` and filling in the keys from step 1 (the file explains each line; `DASHBOARD_ORIGIN` must stay `http://localhost:5173`). Then:
```powershell
npm run dev --workspace worker
```

**3. Dashboard**: create `dashboard\.env.local` by copying `dashboard\.env.example` and pasting the URL and anon key from step 1 (never the service key). Then:
```powershell
npm run dev --workspace dashboard
```
Open http://localhost:5173 and sign in as `member@eh.test`. No email is really sent: open the local mailbox at http://127.0.0.1:54324, click the link in the newest message. **Open it in the same browser** you asked for it in.

The demo data has two projects ("Acme website", "Bistro website") with a few tickets. Real tickets with screenshots arrive when you try the widget (see `widget/README.md`) against this Worker.

Magic links expire after 10 minutes, work once, and a new one can be requested once a minute.

## Putting it online (Cloudflare Pages), later
Create a Pages project from the GitHub repo: build command `npm ci && npm run build --workspace dashboard`, output folder `dashboard/dist`. Under Settings → Environment variables set `VITE_SUPABASE_URL`, `VITE_SUPABASE_ANON_KEY` (public key only) and `VITE_API_URL` **before building**, because the security headers are generated from the two addresses. Then add the Pages address to Supabase (Authentication → URL configuration: site URL and redirect URLs) and to the Worker's `DASHBOARD_ORIGIN`. Nothing is deployed yet.

## Known limits (on purpose, later steps)
- Names come from `profiles` (the name given when accepting an invite, else the part of the email before the @). There is no "edit my name" screen yet.
- Workspaces can't be created from the app (an owner is added in the database).
- Two-factor login for members is not asked for yet (moved to a later step).
- A share link opens the ticket in the dashboard, not the live page with the pin highlighted (later).
- Supabase must allow redirects to any dashboard path (`http://localhost:5173/**` locally; add `https://<pages-address>/**` in production) so magic links return to `/invite` and `/t/...`.
- New tickets appear after "Refresh" (no live updates).
- Not tried in a real browser against a real database yet (see HANDOFF.md).

## WordPress build (W3)
`npm run build` makes two bundles: `dist/` (hosted, Supabase + Worker) and `../wp-plugin/eh-feedback/assets/eh-dashboard.js` (`vite build --mode wp`, for the WordPress plugin). The WordPress build swaps `api.ts`, `auth.tsx`, `config.ts` and `supabase.ts` for `api-wp.ts`, `auth-wp.tsx`, `config-wp.ts` and `supabase-wp.ts` (Vite aliases in `vite.config.ts`), so the screens stay the same. `isWp` (`src/edition.ts`) hides the parts that do not exist there yet. A new data function must be added to **both** `api.ts` and `api-wp.ts` (a test and the type checker fail otherwise). Tests: `test/api-wp.test.ts`, `config-wp.test.ts`, `wp-shell.test.tsx`, `router-wp.test.tsx`.
