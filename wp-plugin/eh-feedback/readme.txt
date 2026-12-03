=== Eh? Feedback ===
Contributors: ehfeedback
Tags: feedback, website feedback, client feedback, annotations, bug reporting
Requires at least: 6.3
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 0.15.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Got a problem? Just say Eh? Website feedback that stays on your own site.

== Description ==

Eh? Feedback lets your clients click the spot they mean on your website, type a sentence and send it. A ticket with a screenshot and technical details lands on a board inside your WordPress.

Everything stays on your own site: feedback, screenshots and people live in your WordPress database and uploads folder. The plugin does not send anything to the developer or any other service.

All features are free. Owners and team members see a small, friendly "support the developer" note above the board; dismissing it hides it for one hour.

* A board (menu item "Feedback" in wp-admin, and the shortcode `[eh_feedback]` on any page, so clients never need to see wp-admin): columns, tickets, the screenshot with the pin, comments (team-only notes stay hidden from clients), priority, assignee, reviewer, deadline, approve / reopen, and a "Copy link" button for each ticket. The board is part of the plugin and loads nothing from outside
* A feedback button on your pages: click the spot, type a sentence, send. A picture of the page and browser details are attached automatically (typed form fields are hidden in the picture)
* The last 15 seconds before someone pressed the feedback button can be attached as a short screen recording (page changes, not a video: usually 50-500 KB). By default only for people who opened a page with `?feedback=1` (remembered for an hour); you can switch it off or turn it on for everyone who sees the button. Only for people who may send feedback, only kept in their browser until they send, typed text and private areas hidden. It plays on the ticket in a locked-down player that cannot reach your site or anything else. Old recordings can be deleted after N months
* Show the button to logged-in people, to everyone, or only to people who open a page with `?feedback=1`
* Visitors who are not logged in can send feedback too if you switch it on (they give a name and email). Spam protection without any outside service: a hidden trap field, a "too fast to be human" check and limits per visitor and per email
* Visitors who send feedback get a one-time link by email (on by default, can be switched off). Pressing the button behind it creates their account and logs them in, so they can follow their ticket without picking a password. No account is made until they use the link, and unused requests are deleted after 7 days. Someone who already has an account is never logged in by this: they just get a "log in to follow your feedback" email. Uses your site's normal email sending
* Screenshots are kept in a private folder and only shown to people allowed to see the ticket. The settings page checks that the folder cannot be opened from outside
* Every WordPress role (including roles from other plugins) maps to Owner, Team member, Client or No access. Roles from other plugins that can only read (like a shop's Customer) have no access until you choose
* Clients see only their own feedback, or all clients' feedback if you allow it; team-only notes stay hidden from them
* Your data is kept when the plugin is deleted, unless you tick "Delete all Eh? Feedback data"

== Installation ==

1. Upload the plugin zip in Plugins > Add New > Upload Plugin, then activate it.
2. Go to Settings > Eh? Feedback and check who can do what.
3. Open Feedback in the wp-admin menu to see the board. To show it on a page of your site, add the shortcode `[eh_feedback]` to that page (logged-out visitors see a "Log in" link).

== Frequently Asked Questions ==

= Does it send data anywhere? =

No. Nothing leaves your site. The feedback button is part of the plugin (not loaded from anywhere else) and only talks to your own site. The settings page checks that the screenshot folder is private by asking your own site for a test file; that request never goes anywhere else.

= Does it send emails? =

Only when visitor feedback and visitor accounts are on: the visitor gets an email with a one-time link (or a "log in to follow your feedback" email if they already have an account). It goes through your site's normal email sending (the same as WordPress' own password emails), not through any outside service of ours.

= My site runs on nginx. Are screenshots private? =

nginx ignores the protection file the plugin puts in the screenshot folder. The settings page tells you if the folder can be opened from outside. If so, ask your host to add this rule: `location ^~ /wp-content/uploads/eh-feedback/ { deny all; }`

= My site answers on several addresses (www and non-www, one domain per language) and feedback is refused =

For safety the button only sends from your site's own address. A developer can add your other addresses with the `eh_feedback_allowed_origins` filter (a list of your other addresses, each starting with https and the host name). Only add addresses that show this same site.

= My site is behind a proxy or CDN and visitors hit the limits too soon =

The limits count visitors by network address. Behind a proxy every visitor can look like the same address. A developer can pass the real address with the `eh_feedback_client_ip` filter (only from a header your proxy sets and visitors cannot fake).

= What happens when I delete the plugin? =

Your feedback and settings are kept, so reinstalling brings everything back. Tick "Delete all Eh? Feedback data" on the settings page first if you want it all removed.

= Why do I see a "support the developer" note? =

Eh? Feedback is free. A short note with a "Buy me a coffee" style link shows above the board, to owners and team members only (never to clients or visitors, never on other wp-admin pages or on your public pages). "Dismiss" hides it for one hour. The note texts are part of the plugin files and change only when the plugin is updated; nothing is loaded from outside, and the link is a plain link that only opens if you click it.

= Where is my data kept? =

See "Privacy" below.

== Privacy ==

Eh? Feedback sends **nothing to the developer or any other service**. Its scripts, styles and fonts all ship inside the plugin; it loads no scripts, fonts, pictures or tracking from anywhere else. The only link to the outside is the support note's link, which opens only if you click it.

Network requests, exactly:

* The feedback button and the board talk only to your own site (the WordPress REST API, under `/wp-json/eh-feedback/v1/`).
* To draw a screenshot, the visitor's browser reads the pictures the page already shows again, from the same places the page itself loaded them (your site, or an image server your theme already uses). This happens in the visitor's browser and the result goes only to your site.
* Fonts for screenshots are taken only from your own site's stylesheets. Fonts from other sites (for example Google Fonts) are not downloaded; text in those fonts appears in a standard font in the screenshot.
* Screen recordings copy no fonts, pictures or scripts; the player shows pictures from where the page loaded them.

Where things are stored, all on your own site:

* Tickets, comments, people's names and emails (for visitors who send feedback), column settings and history: in your WordPress database, in tables that start with your database prefix followed by `eh_`.
* Screenshots and screen recordings: in the private folder `wp-content/uploads/eh-feedback/` (random file names, closed to direct visits, served only to people allowed to see the ticket). Recordings are page changes with typed text and private areas hidden.
* Attachments (pictures and files added to a ticket or a comment): in the same private folder, served only to people allowed to see that ticket or comment (a team-only comment's files are team only). Deleted with their ticket.
* Settings: in the WordPress options table. The time you dismissed the support note, and when you last looked at the board, are saved as user settings.
* Cookie: a short-lived cookie named `eh_feedback` (one hour) is set in the browser of someone who opens a page with `?feedback=1`, so the button stays visible on later pages. It holds no personal data.
* Emails (one-time links for visitors who send feedback) go through your site's normal WordPress email sending.

Each ticket also keeps the visitor's browser details and page address; guests' IP addresses are only used for spam limits, not shown on tickets. Tell your visitors about this in your privacy policy if they can send feedback.

Deleting the plugin keeps your data, unless you tick "Delete all Eh? Feedback data" first; then the tables, settings, user settings and the private folder are removed on every site of a network.

== External services ==

None. The plugin does not use any external service.

== Source code ==

The files in `assets/` (the feedback button, the board, the screen recorder and the recording player) are built and compressed from human-readable TypeScript. The full source and the build steps are in the plugin's public repository: https://github.com/oscsarsantiago/eh-feedback (folders `widget/` and `dashboard/`; `npm ci`, then `npm run build`). Building it gives byte-for-byte the same files. The PHP files are not compressed.

The built files include these open-source libraries, all under GPL-compatible licences (MIT, ISC, BSD-3-Clause): rrweb (screen recording and replay, with its parts rrweb-snapshot, rrdom and postcss) and modern-screenshot. Their full licence texts are in `licenses.txt` inside the plugin. The board uses the React that comes with WordPress (it does not ship its own copy).

== Changelog ==

= 0.15.4 =
* Board: In progress starts with General and Development, and there is a Notes column. Boards from an update get this once, on the first visit to wp-admin (boards you changed keep their own columns).
* Example tickets also appear after an update, on a site with no tickets yet.
* To do choices are one word: Fix, Reply, Review, Decide.
* Next step: finished work (Fix) has a "Ready for review" button instead of "Done". "Close ticket" closes in one click.
* "Team only" on cards is one small grey label. On a ticket, "Who can see it" sits beside the icons at the top.
* Tags moved into the filter row. "My work" tab removed (use the Assignee filter: Me).
* The feedback button and form use the board's colours and logo.
* Shorter credit note at the bottom of the board, no Dismiss.

= 0.15.3 =
* Storage cap: a client can upload at most 50 MB of attachments a day (the team has no limit). Change it with the `eh_feedback_daily_upload_bytes` filter.
* Fix: deleting the plugin with "delete all data" ticked no longer stops with an error.

= 0.15.2 =
* First install: five "Example:" tickets (one in each stage) show how the board works. Team only; delete them any time. Never added to a site that already has tickets, and they don't come back.
* The Notes & resources area is now just "Notes". The column ⋯ menu reads "Move to Notes" / "Move to In progress", without the extra text in brackets.
* Feedback button, "For the team" box: Assign to and To do come first, like on the ticket.

= 0.15.1 =
* Notes & resources: columns marked "No action needed" (e.g. Resources or Notes) now sit in their own frame at the far right, after Done, instead of inside In progress. You can have several; the frame only shows when there is one.
* Tickets there never move on their own: assigning, "Done ✓", "Needs changes" and Close leave them where they are (Close just ends the step). No ticket is ever moved into them.
* New, Ready for review and Done can't be marked "No action needed", and In progress keeps at least one normal column.
* Column menus: the ⋯ menu closes when you click outside it, press Escape or pick an option. "Mark as Done column" is gone (the board already has its Done stage); "No action needed" now reads "Move to Notes & resources".

= 0.15.0 =
* Fixed stages: every board now runs New, In progress, Ready for review, Done. Your own columns live inside In progress (shown in a dashed frame), so you can still split the work your way.
* Tickets move on their own: assigning work moves a ticket out of New into In progress; when the work is marked "Done ✓" it moves to Ready for review; "Needs changes" sends it back to In progress; assigning a review or check moves it to Ready for review; Close moves it to Done.
* New and Ready for review can be renamed but not moved, deleted or made Done. In progress and Done always keep at least one column.
* On update, existing boards get their stages without losing columns or tickets: a column with "review" in its name becomes Ready for review, the first open column becomes New, the rest go in In progress (missing stages are added).

= 0.14.3 =
* One wording everywhere: the feedback button's "For the team" box, the ticket and the board all say "Assign to", "To do" (with the same task words, e.g. "Review it") and "Who can see it", with the lists in the same order.
* The feedback button's "For the team" box now has the same fields as the ticket: Status (board column), Priority, Due, Who can see it, Assign to and To do. "To do" is always shown and can be picked once someone is assigned.
* Step buttons: the button that sends a step has the same name as the one that opened it ("Done ✓", "Needs changes", "Assign").
* After Done or Needs changes, the box says where the ticket went ("Sent to Olive: Decide.").
* "Close ticket" asks once ("Close this ticket? Yes, close it / Cancel").
* "Reply" is always shown on comments (Edit and Delete still appear when you point at a comment).

= 0.14.2 =
* The buttons at the top of the board now show who has how many open tickets ("You 30", "Mia 20"), for the team. Click one to see only that person's tickets; click again to see everyone. They replace the "Fix 2 / Review 1" task buttons.
* The screenshot and the recording now look and work the same: an "Enlarge" button in the corner when you point at them.
* "Comments (n)" counts only comments, not the step cards.
* Next step box is orange (needs action), step cards in the comments are teal (what happened). Both show the task in bold and the person as a name tag; no more "Assigned to" / "To do" labels.
* Board cards: the person is a small name tag beside the task; nothing is shown when nobody has the ticket (no "Unassigned"); tickets in a done column are green with a check, without the "approved" label.
* Fix: filtering the board by a person (Assignee / Reviewer in "+ Filter") did nothing in WordPress.

= 0.14.1 =
* Fix: on sites without "pretty" permalinks, @-mention suggestions and picture uploads in comments failed (the board built a broken address).
* Task buttons at the top of the board ("Fix 2", "Review 1"): your open tasks by what to do. Click one to see only those tickets; a "To do" chip shows the filter and removes it.
* The Next step box shows two plain facts: "Assigned to" and "To do". Steps in the conversation use the same words ("Assigned to Mia · To do: Fix it", with who did it and when underneath) in a small orange-tinted card; older steps are dimmed so the current one stands out.
* You can reply under a step. "Split into #25" notes now sit as a reply under the comment that was split.
* Pickers say "Assign to" (Next step and + New ticket).
* Replies sit in their own light grey box under the comment they answer. "Team only" is a small grey note instead of a pill.

= 0.14.0 =
* Reply to a comment: a Reply link on each comment opens a small box, and replies show indented under it (one level deep).
* A reply is never seen by more people than the comment it answers: a reply to a team-only comment is team-only. Clients never see or reply to team-only comments.
* Deleting a comment keeps its replies, shown under "Deleted comment".

= 0.13.8 =
* Ticket view: the side column is one tidy list (label on the left, value on the right). The deadline shows as a friendly date (Dec 14) and opens the date picker on click.
* A guest's ticket now says "Reported by <name> (guest)" instead of "a signed-in user". The guest's contact and the page are rows of the same list.

= 0.13.7 =
* Ticket view: the Next step box is back above the comments (between the request and the conversation).
* The screen recording has its Enlarge button back: it appears when you hover over (or tab to) the recording, and opens it big. Escape closes it.

= 0.13.6 =
* Ticket view: the Next step box is back under the comments. Reassign has a Remove button, so nobody has the ticket.
* The pills now have small labels (Type, Status, Priority, Seen by). "Request" is now a quieter "Request details".
* "To do" offers four short choices: Fix, Reply, Review, Decide (older tickets keep their action).

= 0.13.5 =
* Columns: new "No action needed here" option in the column menu (for example a Resources column). Tickets there show no Next step.
* Ticket codes are plain numbers: #23 (was EH-23). The short link is site/?eh=23 and the board address shows #/t/23. Old links still work.

= 0.13.4 =
* Text editor: new Highlight button (H).
* Attached pictures open full size on the board (with "Open in new tab"), instead of leaving the page.
* "Copy link" now also works on sites without https (for example a local test site).
* Comments: Delete next to Edit (your own comments; site owners any). Assign and step lines stay, as the ticket record.
* Each Assign starts a thread; the comments after it sit underneath it. The line now says "assigned this to".

= 0.13.3 =
* Feedback button: team members get "For the team" in the form: priority, who can see it, and "Ready for action by" / "To do what", like "+ New ticket" on the board.
* Ticket: the team can change the kind (Bug, Question…) and the page the ticket is about (a page of this site).
* Board: dragging a ticket works again while a filter is on (it goes to the end of the column), and a ticket can be dropped anywhere in a column.

= 0.13.2 =
* Ticket: the code (EH-16) shows once, at the top, not again beside the title.
* Next step: "Hand off" is now "Assign…", or "Reassign…" when someone has it (it starts from who has it now). The "Handed over by…" line is gone.

= 0.13.1 =
* New ticket on the board: hand it to someone on the team right away ("Ready for action by", then "To do what").
* Ticket: the screenshot is at the top of the right column. Kind, column, priority, deadline and who can see it are coloured labels; the team changes them by hovering and picking (no more "Change details").
* Ticket: Copy link, Archive and Delete are small icon buttons at the top; "Back to board" is at the top right, and a click on the board next to the ticket closes it.
* Ticket: the next step stands out more, with one main button.
* The Feedback menu in wp-admin has a Settings link (for people who may change settings).

= 0.13.0 =
* Fixed: the board on a page of your site (the shortcode) stopped with an error since 0.12.2.
* Attach files to a comment or to the ticket's request: pictures (PNG, JPEG, WebP, GIF), PDF and .txt files, up to 5 MB each and 10 per comment. Listed under the comment with a Download link.
* Add a picture inside the text: the Picture button, paste a screenshot, or drop a file into the box.
* Files are kept in the private folder and only shown to people who may see that ticket or comment; a team-only comment's files are team only. They are deleted with their ticket. Database update (new table).

= 0.12.3 =
* The team can add a ticket on the board ("+ New ticket"): a title, optional details, kind, priority, column and who can see it. New tickets are team only unless you choose otherwise.

= 0.12.2 =
* Ticket: the request sits right under the title; the facts (type, column, priority, who can see it, who reported it) and Change details are in the right column, above the screenshot. Screenshot and recording are two tabs; click the picture to enlarge it. Smaller play button.
* Board cards show the person's name instead of initials.
* Owners get a Settings link on the board.

= 0.12.1 =
* The feedback button first asks "What kind of feedback?" with big buttons (Something is broken, Change the words, Change how it looks, Question or idea, Something else); the questions follow the pick.
* Ticket: screenshot and recording at the top of the right column (click to enlarge); the ticket stays below the WordPress admin bar; quieter comment box; comment Edit buttons show on hover; no separate "Send back" for the team (use Hand off).
* Board: columns grow with their tickets; one "+ Add column or group" button.

= 0.12.0 =
* Tickets are handed from person to person: "Ready for action by Mia: fix it". That person presses Done (a client: Looks good or Needs changes), and the ticket goes back to whoever handed it over, who hands it on or closes it. Each step shows as a line in the conversation.
* New actions "review it" and "plan it". The "Who checks it" list and the Ready for review buttons are replaced by the handoffs.
* Sort the tickets in each board column by priority, deadline, person or date (remembered per board).
* The request is hidden when it only repeats the title.

= 0.11.3 =
* New setting "Also show the button inside wp-admin" (off by default): logged-in people who may send feedback get the button on wp-admin pages too (never on the Feedback board page). Screenshots then show admin screens, so only turn it on if everyone who sees tickets may see those.
* The board and an open ticket's comments update by themselves every few seconds (no Refresh needed).

= 0.11.2 =
* Screenshots no longer download fonts from other sites (for example Google Fonts); only your own site's fonts are used. The plugin now makes no requests to other sites of its own.
* The Privacy section of this readme lists every network request exactly.

= 0.11.1 =
* After sending feedback, logged-in people see a "View ticket" button that opens their new ticket on the board in a new tab.

= 0.11.0 =
* A new look for the board: a sidebar (Board, List, My work, Archive, the pages that got feedback), search with the "/" key, the headline numbers (open, overdue, awaiting sign-off, done this week) and filter chips. Calm colours and two fonts that ship inside the plugin (nothing is loaded from a font service).
* Archive: archived tickets in one list you can search; the team can bring one back with "Unarchive".
* Simpler review: the person who sent the feedback checks the fix by default (the team can change it). Whoever must act gets one big button: "Ready for review" for the assignee, "Done ✓" or "Needs more work" (with a short note) for the reviewer.
* The screen recording now loops its last 5 seconds while it is on screen, and stops when you scroll away or switch tabs (not with "reduce motion").
* The "support the developer" note is now a small card at the bottom of the sidebar (team and owners only; Dismiss still hides it for one hour).

= 0.10.0 =
* Two-column ticket: the title, request, comments, screenshot and recording on the left; the settings, details and history on a narrower right side (one column on small screens). Tags and history start folded.
* The title can be edited (by the person who reported it and by the team), with the old and new title kept in the history.
* "New ticket from this" on a comment: turns a new request inside a comment into its own ticket (first column, same page), and links both tickets.
* The screen recording loads only when you scroll to it, then plays once by itself from 5 seconds before the feedback button was pressed (not when your system asks for less motion), and stops when you scroll away.
* Fix: links with parentheses (like Wikipedia addresses) are no longer cut short.

= 0.9.0 =
* New ticket layout: the essentials first (status, priority, people, deadline, reporter, page, link), then the request and the comments, then the screenshot and the screen recording, then the technical details. Everything is shown at once.
* The screen recording loads straight away (showing its first picture) and both the recording and the screenshot have an "Enlarge" button.
* The request and comments can be edited: people edit their own comments, the reporter and the team edit the request, owners can edit any comment. "Edited" shows when, and the history keeps the old and the new text.
* Cleaner board cards: who it's assigned to, new and total comments, the browser, system and window size at a glance, and an "Overdue" mark. The "move to column" list on each card is gone (drag, Alt + arrow keys, or the Column list in the ticket).
* A small text editor for the request and comments: bold, italic, lists, links and code. Pasted text comes in as plain words. Links only to web and email addresses.

= 0.8.2 =
* Security review (no new features): the recording player refuses more tricks in hand-made recordings, clients only see the names of tags on their own tickets, a comment that fails to save leaves nothing behind, screenshots that claim an enormous picture size are refused, and "Delete all data" never follows a link out of the screenshot folder.
* Licence notes for the bundled libraries (`licenses.txt`) and where to find the source code.
* The board now uses the React that comes with WordPress instead of its own copy (smaller download, as WordPress.org asks). Works with WordPress 6.3 and later.

= 0.8.1 =
* Fix: screen recordings now play. The player showed "Loading the recording..." forever and the page never appeared; recorded pages also lost their styles.
* If a recording can't be played (for example a security plugin blocks the player), the ticket now says so after a few seconds instead of showing an empty box.

= 0.8.0 =
* A small "support the developer" note above the board for owners and team members. "Dismiss" hides it for one hour. Its texts ship inside the plugin; nothing is loaded from outside.
* Settings page tidied: the board page and finished-tickets options are grouped under "The board".
* Delete-all-data now also removes leftover options, per-person settings, scheduled events and stored capabilities, on every site of a network.
* Added a Privacy section (where data, screenshots and recordings are kept; no outside connections).

= 0.7.0 =
* Screen recording: the last 15 seconds before the feedback button was pressed, attached to the ticket and played in a locked-down player (play, pause, slider). Typed text and private areas are hidden; only people who may send feedback are recorded; nothing leaves their browser unless they send.
* Settings: "Screen recording" off / only after a ?feedback=1 link (default) / everyone who sees the button; delete recordings older than N months; disk use of screenshots and recordings.
* Behaviour change: roles added by other plugins that can only read (for example a shop's Customer or a membership level) now have no access by default, so they no longer get the feedback button. WordPress' own Subscriber, Contributor and Author stay clients. Roles you already chose on the settings page keep your choice.
* Deleting a ticket deletes its recording too.

= 0.6.0 =
* Column groups, tags, search (title, text, answers and the comments you may read), archive and delete tickets, history, @mentions, a notification bell and blue "new activity" dots.
* "Finished tickets" setting: move tickets out of the Done columns after N days.
* The "follow your feedback" email subject now includes the ticket code.
* Everything is still checked on the server for every request; team-only tickets and comments never show up in search, mentions, notifications or history for clients.

= 0.5.0 =
* The board: a "Feedback" page in wp-admin and the shortcode `[eh_feedback]`. Columns, tickets with screenshot and details, comments, priority, assignee, reviewer, deadline, approve / reopen, and "Copy link" (short links like ?eh=EH-142 now open the ticket).
* Everything on the board is checked on the server for every request; clients only get what they may see.

= 0.4.0 =
* Visitors who send feedback get a one-time link by email; using it creates their account and opens their ticket. No account is made before the link is used. Existing accounts are never logged in by this link.

= 0.3.0 =
* The feedback button is back, now built into the plugin: tickets and screenshots are saved on your own site.
* Visitors who are not logged in can send feedback (off by default), with spam protection that needs no outside service.
* Private screenshot folder with a "can it be opened from outside?" check on the settings page.

= 0.2.0 =
* Self-hosted: own database tables, roles and permissions, new settings page.
* Removed the connection to the hosted Eh? Feedback service.

= 0.1.0 =
* First version (connector to the hosted service).

== Upgrade Notice ==

= 0.15.4 =
Starter columns (General, Development, Notes), one-word To do, tidier board and button. No database change.

= 0.15.3 =
Daily upload cap for clients; "delete all data" works again. No database change.

= 0.15.2 =
Example tickets on new installs, "Notes" wording, team box order. No database change.

= 0.15.1 =
"No action needed" columns get their own Notes & resources area after Done. Re-sorts your columns once (no table change); tickets are not moved.

= 0.15.0 =
Fixed stages (New, In progress, Ready for review, Done) and tickets that move on their own. Updates the database: your columns are kept and sorted into the stages.

= 0.14.3 =
Same words everywhere, clearer step buttons, Close asks first. No database change.

= 0.14.2 =
"Who has what" buttons on the board; screenshot and recording look the same. No database change.

= 0.14.1 =
Task buttons on the board and a calmer conversation. No database change.

= 0.14.0 =
Replies to comments. Small database update, done automatically.

= 0.13.8 =
Tidier ticket side column and the right "Reported by" for guests. No database change.

= 0.13.7 =
Next step box moves back above the comments. No database change.
The recording can be enlarged again. No database change.

= 0.13.6 =
Small ticket view tidy-up, and a way to remove who has a ticket. No database change.

= 0.13.5 =
Columns can be marked "No action needed", and ticket codes are plain numbers (#23). Small database update, done automatically.

= 0.13.4 =
Highlight in the editor, full-size pictures, a Copy link fix, deleting comments, and Assign threads. No database change.

= 0.13.3 =
Team fields in the feedback button, change kind and page on a ticket, dragging fixed.

= 0.13.2 =
Clearer wording for assigning a ticket.

= 0.13.1 =
Tidier ticket view, and new tickets can be handed to someone right away.

= 0.13.0 =
Attachments, and a fix for the board on a page of your site. Database update (new table).

= 0.12.3 =
Add tickets on the board yourself. No database change.

= 0.12.2 =
Tidier ticket layout and a Settings link on the board. No database change.

= 0.12.1 =
Simpler feedback form and a tidier ticket view. No database change.

= 0.12.0 =
Handoffs between people, and sorting in board columns. Small database change (added on the next page load).

= 0.11.3 =
Optional feedback button inside wp-admin; the board updates by itself. No database change.

= 0.11.2 =
Privacy: screenshots no longer download fonts from other sites. No database change.

= 0.11.1 =
"View ticket" button after sending feedback. No database change.

= 0.11.0 =
New board look, an Archive view, one-button review ("Done ✓"), and a looping recording. No database change.

= 0.10.0 =
Two-column ticket, editable titles, "New ticket from this" on comments, a lighter recording player. Adds one column to the plugin's tickets table (done automatically on the next page load).

= 0.9.0 =
New ticket layout, editable request and comments with a small text editor, recordings shown straight away with "Enlarge". Adds two columns to the plugin's tables (done automatically on the next page load).

= 0.8.2 =
Security hardening from a full review. No database change.

= 0.8.1 =
Fixes screen recordings that never appeared on the ticket.

= 0.8.0 =
Adds a dismissible "support the developer" note above the board (owners and team only, hidden for one hour when dismissed) and a more complete clean-up when you delete the plugin with "Delete all data" ticked. No database change.

= 0.7.0 =
Adds the 15-second screen recording (by default only after a ?feedback=1 link). Roles from other plugins that can only read (like a shop's Customer) no longer get the feedback button unless you choose so in the settings. No database change.

= 0.6.0 =
Adds groups, tags, search, mentions, notifications and archive/delete to the board. A small database change (notifications remember who caused them) runs by itself on the next page load.

= 0.5.0 =
Adds the board (wp-admin > Feedback, and the [eh_feedback] shortcode). Short ticket links now open it.

= 0.4.0 =
Visitors who send feedback now get a one-time link by email that creates their account (only while visitor feedback is on; can be switched off in the settings).

= 0.3.0 =
Brings the feedback button back (built in, no outside service). The board arrives in the next version.

= 0.2.0 =
Development version: the feedback button is not included yet. The old connection settings are removed.
