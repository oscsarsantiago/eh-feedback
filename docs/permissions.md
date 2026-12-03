# Who can see and do what

Plain-language summary of the access rules. The rules themselves live in the database
(`supabase/migrations/`), are checked on **every** request, and are tested in
`supabase/tests/`. The dashboard only hides buttons people can't use; hiding is never the
security.

## The three kinds of people

| | Team member | Client | Guest |
|---|---|---|---|
| How they get in | Invited to the **workspace** by an owner | Invited to **one project** by any team member (or after sending feedback as a guest) | No account: name + email in the widget |
| Projects they see | Every project in their workspace | Only the projects they were invited to | None |
| Tickets they see | All of them, including "Team only" | Only tickets marked "Team and client", and only **their own** unless the project shows **all clients' feedback** | None (they can follow their ticket after registering) |
| Comments they see | All of them | Only comments marked "Team and client", on tickets they can see | None |
| Guest emails | Yes | Never | — |
| Other people's emails | Yes | Never | — |

## What each can do

| Action | Team member | Client |
|---|---|---|
| Send feedback (widget) | Yes | Yes |
| Comment | Yes, and choose "Team only" or "Team and client" (default: Team only) | Yes, always visible to the team |
| Move tickets, change columns, mark a column as Done | Yes | No |
| Assignee, reviewer, deadline, priority, visibility | Set them | See them, can't change them |
| Approve / Reopen a ticket in a Done column | Sees the result | Yes (Reopen moves it back to the first open column) |
| Invite clients to a project, cancel invites, remove clients | Yes | No |
| Invite team members | Owners only | No |
| "Who sees pins": own feedback only / all clients | Yes | No |
| Delete tickets | Yes (through the Worker, files deleted too) | No |

## Invites

- An invite is for **one email address** and one project (client) or the workspace (team member).
- The link works **once** and **expires after 7 days**. Sending a new invite to the same person cancels the old link. We only store a scrambled version (hash) of the link, so a database leak doesn't reveal working links.
- Accepting needs a login with **that same email**: forwarding the link to someone else doesn't work.
- If email isn't set up yet (Brevo), the dashboard shows the link so the member can send it themselves. Guests only get an automatic invite once email is set up.
- A guest who registers through their invite becomes the reporter of the ticket they sent, so they can follow it.

## Removing people

Removing a client from a project takes effect **immediately**: their next request finds nothing,
including their own old tickets. Their tickets stay in the project for the team.

## Share links

`/t/ACME-142` needs a login and uses the same rules as everything else. If you may not see the
ticket, or it doesn't exist, you get the same neutral "Not found", so links can't be used to find
out what exists.

## Column groups

A group is a stage that holds several columns (for example "Review"). Team members create, rename,
reorder and delete groups and decide which columns sit in them; clients see the same groups but
cannot change them. Folding a group is a personal choice: each person's own choice (and when they
last looked at the group, for the blue "new" badge) is saved in `column_group_prefs`, and nobody can
read or change anyone else's. A folded group still shows its ticket count and the red/yellow/blue
badges (clients do not get the yellow "unassigned" one). Deleting a group keeps its columns.

## The Worker

The API Worker holds the one key that bypasses these rules. It uses it only after its own checks
(widget: allowed website + Turnstile or login; dashboard: the person's own login, with the
database deciding). See `worker/README.md`.

## Search, tags, history, mentions, notifications (step 9)

- **Search** looks through ticket titles, text, answers and comments. It runs with the searcher's own rights, so a client never finds another client's ticket, a Team-only ticket, a Team-only comment, or anything in another project. Archived tickets are included.
- **Tags** are shared by a project. Team members create, rename, delete and attach them; clients can see the tags on tickets they can see, but cannot change anything.
- **History** shows who did what, in plain words. It now also records when a ticket arrived, text edits (without copying the text), tags, and automatic archiving. Clients see the history of tickets they can see.
- **@mentions** only offer people who can see that ticket. A Team-only comment can only mention team members. The database refuses a mention of anyone who could not see the comment, so it cannot be used to reveal a ticket.
- **Notifications** are only for you: assigned to you, asked for your review, mentioned, a client approved or reopened, and new feedback from a client (for the team). Nobody can create or read someone else's. You are never notified about your own actions, or about a ticket you cannot see (and if you lose access, the old notification disappears).
- **New activity markers** (blue dot) only count changes and comments you are allowed to see, so a Team-only comment never makes a ticket look new to a client.
- **Auto-archive**: when a project has "archive Done tickets after N days", a team member opening the board moves old Done tickets off it. Tickets still waiting for the client's sign-off stay. Archived tickets can be found by search and brought back by the team.


## WordPress edition (W1, 2026-11-30)

The self-hosted plugin uses the same rules, checked in PHP in one place:
`wp-plugin/eh-feedback/includes/class-eh-feedback-permissions.php` (tests in `wp-plugin/tests/phpunit/`).
Differences from the hosted version:

- **People are WordPress users.** Each WordPress role maps to Owner, Team member, Client or No access
  on the plugin's settings page (every role is listed, also ones added later by other plugins).
  Roles nobody changed get a default from what they can do in WordPress: administrators are always
  Owners, roles that can edit other people's posts are Team members, WordPress' own Subscriber,
  Contributor and Author are Clients, and roles added by other plugins that can **only read** (a
  shop's Customer, most membership levels) have **No access** until the owner chooses (since 0.7.0;
  before, they were Clients). A role from another plugin that can do more than read is a Client.
  No invites: giving someone a role is the invite; taking it away removes their access at once.
- **One site = one project.** Team members see all of it; clients see what the rules above allow.
- **Only owners** change the settings, including "clients see own / all clients' feedback".
- **Guests** (logged-out visitors) can only send feedback, and only if the owner switched that on
  (off by default). An account made for a guest is never more than a Client with reading rights.
- **Multisite:** each site is separate; network super admins are Owners on every site.
- **Ticket links** (`site/?eh=142`; older `?eh=EH-142` still works) work like the hosted share links: logged out → log in first;
  no access, no such ticket or a mistyped code → the same "not found"; otherwise the ticket opens.
- **Sending feedback (W2):** Clients, team members and owners, logged in, with WordPress' security
  code (REST nonce) on every request; without it the request is refused, never treated as someone else.
  "No access" roles never see the button and are refused. Guests only while switched on, and only
  after the spam checks (hidden trap field, "too fast" check, limits per visitor, per email and for
  all guests together). A guest's name and email are kept apart from the ticket (team only).
- **Screenshots (W2):** stored in a private folder with random names and only handed out after the
  same "may see this ticket" check (client A never gets client B's picture); "not yours" and "missing"
  look the same.
- **Guest accounts (W2b):** while guests are on and "give them an account" is on (default), a guest
  with a **new** email gets an email with a one-time link. No WordPress account exists until they
  press the button behind that link (that proves the email is theirs); then an account with the
  "guest role" (only a Client that can do nothing but read; otherwise none is made) is created and
  their guest tickets become their own. An email that **already has an account** is never logged in,
  changed or linked by this: that person gets a "log in to follow your feedback" email whose link
  only works after their own normal login, and only for them (on multisite it then adds them to this
  site as a Client). The widget's answer is the same either way, so nobody can find out who has an
  account.

- **The board (W3):** the dashboard's data comes through `Eh_Feedback_Board` (REST), which asks the
  same permission layer on every request (list, ticket, comments, moves, columns, sign-off). A ticket
  that doesn't exist and one you may not see answer the same 404. Clients never get emails; a guest's
  name and email are shown to the team only. Only the team moves tickets, edits columns and sets
  assignee/reviewer/deadline/priority/visibility (assignee and reviewer must be team members). Clients
  comment (always visible to the team), approve or reopen tickets in a Done column, and that is all.
  Team-only comments and tickets never reach a client, also not through the people list or the history.

## Not done yet

- Two-factor login for team members (planned, not enforced yet).
- Other open items from the security review: `docs/security-review-v1.md` section 4.
- Opening the live website with the pin highlighted from a share link.
