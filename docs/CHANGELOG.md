# BROMS Changelog

## 2026-11-24: Renamed to BRO Monitoring System (BROMS), formerly BRO360

The system has a new name: **BRO Monitoring System**, or **BROMS** for short. Nothing else changes: same pages, data, accounts and permissions. Older entries below keep the old name.

- **Everywhere people see the name:** the sign-in page, the sidebar, browser tab titles ("… | BROMS"), the setup wizard, the User's Guide, the quick tour, messages, error pages and the offline page. The name is set in one place (`config/bro360.php`, `brand`).
- **Installed app:** now called "BROMS". Phones and PCs that installed the old app pick up the new name the next time it updates; reinstall it if the old name stays.
- **Demo accounts** now sign in as `…@broms.test` (for example `admin@broms.test`) instead of `…@bro360.test`. Run `php artisan migrate` once: the migration `2026_11_24_000100_rename_demo_account_emails` renames the existing demo accounts, keeping their passwords and work. The demo administrator is now "BROMS Administrator".
- **If you kept a demo account when you switched to Production** (for example `admin@bro360.test`), it now signs in as `admin@broms.test`, with the same password.
- **Google Drive:** a new root folder is named `BROMS`. An office that already has a `BRO360` folder keeps using it; nothing is moved or duplicated.
- **Report downloads (CSV)** are named `broms_<report>_FY<year>_<date>.csv`.
- **E-mails:** set `APP_NAME="BRO Monitoring System"` in `.env` (and `MAIL_FROM_NAME` if it is set; for Docker, in the environment the container uses), then run `php artisan config:clear`. Until then e-mails show "Laravel" as the sender name and in their header and footer.
- **Unchanged on purpose** (no visible effect, renaming them would break settings and scripts): the `php artisan bro360:*` commands, `config/bro360.php`, the `bro360_db` database, the `bro360-*` Docker containers, the `BRO360_DB_*` settings in `.env` and the project folder `bro360`.

## 2026-11-19, Round 5: Dark mode, office calendar, clearer detail pages and "Act as"

The four items planned at the end of Round 4. Administrators: the [README](../README.md) explains each feature and lists the [database updates to run](../README.md#after-updating-database-changes-to-run). Staff: the User's Guide (`/help`) has new sections on each of them.

**Checks:**
- 708/708 tests pass (20,610 assertions).
- 187 routes.
- New tests: `ThemeTest`, `CalendarEventTest`, `DetailPagesTest`, `ImpersonationTest`; `HelpPageTest` covers the new guide sections.

### Dark mode (everyone)
- **Account menu › Dark mode** switches between the light and the dark look at once. **My profile › Appearance** offers the same choice with a Save button.
- **Light stays the default.** BRO360 does not follow the computer's own dark setting; each person chooses.
- The choice is **saved to the account** (`users.theme`), so it follows the person to any PC or phone. The sign-in page uses the last choice made on that browser.
- Every screen has dark colours: tables, lists, dialogs, searchable dropdowns, the tour, the calendar, report charts, status pills, forms, error pages and the offline page. Dark colours were checked for WCAG AA contrast.
- **Printing always uses the light look.**

### Office calendar entries
- The Calendar now also shows **office events**: holidays, meetings, deadlines, trainings, events and other entries, each kind in its own soft colour. Click one to see when, where and any notes.
- Each entry is shown to **Everyone**, **one sector** or **one division**. People only see the entries meant for them.
- **Show** switches above the calendar hide or show activities, tasks and office events (remembered on that device). The next office events also appear on the dashboards' upcoming list.
- **People with `calendar.manage`** (Super / System Administrators by default; other roles can be given it in Roles & permissions):
  - press **Add calendar entry** or click a date, and fill in a short form (title, kind, colour, all day or times, who sees it, place, notes);
  - **drag** an entry to move it, or drag its edge to make it longer;
  - click an entry and choose **Edit** or **Delete** (deleting asks first, and keeps the record in the database as deleted);
  - see every entry in a list under **Settings › Setup › Office calendar**.

### PAP, activity and task pages
- All three pages start with a **summary** (code or control number with a Copy button, status, dates, people, progress) and split the rest into **tabs** with counts, for example *Tasks (12)*.
  - **PAP:** PAP information · Activities · Budget · Tasks · Linked documents · History.
  - **Activity:** Details · Tasks · Documents (a readiness checklist: Concept Note, APF, Memo, PAR) · Timeline.
  - **Task:** Overview · Files & documents · Review · Comments · History.
- Tabs work with the keyboard (arrow keys), scroll sideways on phones, remember the last tab per kind of page, and a copied link opens the same tab. Without scripts every section simply shows one under the other.
- **Task "Next step" bar:** says what should happen now and shows only the buttons the person may use (Start task, Forward for review, Revise and resubmit, Approve, Return with remarks, Mark as received, Reassign), each with a confirmation. On phones it stays at the bottom of the screen with **More actions** for the rest.
- **Review progress:** the Review tab lists every review step in order with its reviewers, dates and remarks, marked Done, Current step, Returned for revision or Not reached yet.
- **One History list** per task (task history and activity history merged). Completed tasks no longer show edit, upload or reassign controls.
- **Print summary** on all three pages; breadcrumbs and empty states with a clear next action.

### Act as another user (administrators)
- **Super and System Administrators** with the new `users.impersonate` permission can use BRO360 **as another person**, to help them or check their access: account menu › **Act as…**, or **Act as** on a row of **Users**. Pick a role, then the person, add an optional reason and confirm.
- **Rules:** nobody can act as an administrator, an inactive account or themselves.
- **While acting:** a blue strip on every page says "You are acting as …" with **Return to my account**, and the browser tab title starts with "[Acting as]". The person's profile and password, the tour, notifications' read state and device notifications, users and roles, System mode and settings, the Google connection and starting another act-as are blocked. **Sign out** returns to the administrator's own account.
- **Actions count as the person's own** (a review approved while acting is that person's approval), so workflows behave exactly as for them.
- **Everything is logged:** task history, comments, task routing, document routing stamps, document views and budget changes record the real administrator, shown as "Admin (acting as person)". Notifications sent while acting say so.
- **Settings › Access › Act-as history** lists every visit: who, as whom, when, for how long, the reason and how it ended.
- Acting stops by itself after 60 minutes without activity, or at once if the administrator loses the permission or is deactivated. Visits left open (browser closed) are closed by the scheduled `bro360:close-stale-impersonations` command (every 15 minutes).

### Permissions
- New `calendar.manage` and `users.impersonate`, added by additive migrations that grant them to the Super Administrator and System Administrator roles. Existing role settings are kept. See [PERMISSIONS.md](PERMISSIONS.md).

### Database updates (run `php artisan migrate` after updating)
- `2026_11_21_000100_add_theme_to_users_table`
- `2026_11_21_000200_create_calendar_events_table`
- `2026_11_21_000210_add_calendar_manage_permission`
- `2026_11_21_000400_create_impersonation_logs_table`
- `2026_11_21_000410_add_users_impersonate_permission`
- `2026_11_21_000420_add_acting_by_to_log_tables`
- `2026_11_21_000430_add_acting_by_to_task_comments_table`
- `2026_11_21_000500_add_acting_by_to_document_routings_table`
- `2026_11_21_000510_add_last_seen_at_to_impersonation_logs_table`

All are additive (new tables or new nullable columns) and can be rolled back.

### Still open
- The fiscal-year selector in the topbar ([UI-IMPROVEMENTS.md](UI-IMPROVEMENTS.md), #15).

## 2026-11-18, Round 4: Simpler screens, tour, installable app and System mode

A full pass to make BRO360 easier for non-technical staff, plus the new features requested. Administrators: the [README](../README.md) explains each feature in plain language.

**Checks:**
- 600/600 tests pass (6,003 assertions).
- 175 routes.
- New tests: table paging, lookups, tour, User's Guide, PWA, System mode, numbering, PAP codes, task creation flow, task type permissions, sidebar by role, confirmation dialogs, self-hosted assets, My Work redirects.

### Navigation and layout
- **The menu has plain-language sections:** Home (Overview, My Work, Notifications), Plans & work (PAPs, Activities, All tasks, Calendar), Records (Documents), Reports, and Settings (Setup / Access / System). The old name of each entry shows as a tooltip.
- **The menu follows the role.** Each entry shows only when the person can open it, so no one sees a link that leads to "access denied". Settings entries need an add/edit permission, not just view. A test checks the exact menu of every role and that each link opens.
- **My Work is one hub** with three tabs: My list, Assigned to me, and Waiting for my review. My Tasks and Action Center left the menu. Old `/my-tasks` and `/my-reviews` links (for example in older notifications) forward to the matching tab and keep their filters.
- **Documents is one menu entry.** The Incoming / Outgoing / Digital tabs are inside the page.
- **One heading per page** (`<x-page-header>`), with breadcrumbs on detail pages. The topbar shows a small module label on phones.
- **One role rule** (`App\Support\Roles`) and one menu definition (`App\Support\Navigation`), instead of copies in several files.

### Lists and forms
- **Rows per page (5, 10 or 50)** and "Showing 1–10 of 34" on every list. Filters stay when the page size changes. Org management keeps a separate page size per tab.
- **Column toggles:** a Columns button hides or shows columns. Identity and action columns always stay. Choices are remembered per person on that PC. Less important columns start hidden on small screens.
- **Short tables on detail pages** page 10 rows at a time on screen. Printing shows all rows.
- **Safe search:** `%` and `_` are searched as ordinary characters everywhere (`App\Support\Like`, `Searchable` trait).
- **Searchable dropdowns** (Tom Select, stored on the server): you can type to filter any dropdown with more than 7 choices. People and PAP pickers search the server as you type, and only return what the person may see (`/lookup/*`, permission- and scope-checked, rate-limited).
- **Confirmation dialogs** (`BroDialog`) replace the old "press twice" buttons and the browser's `confirm()` pop-ups. Deletes, deactivations, review decisions, submissions, reassignments, document routing and mode switches ask first. Dangerous actions start on Cancel, and the most dangerous ones ask you to type a word. Success and error messages also appear as short notices in the corner.

### Dashboards
- Shared task queue, PAP table and status pill components replace 9 copied lists. The record pop-up script is one file.

### Help
- **Quick tour:** a step-by-step walk through the screen, matched to the role. It starts by itself once per account (Skip counts as done) and can be taken again from the account menu or My profile. It works with the keyboard and on phones.
- **User's Guide** (`/help`): plain-language help with a table of contents. People only see the sections for what they can use; administrators also get an admin section.

### Installable app (PWA)
- BRO360 can be installed on Windows (Chrome / Edge), Android and iPhone / iPad: account menu › Install BRO360 app, with steps per device in the User's Guide.
- Installing needs HTTPS (or localhost). HTTPS options for the office network are in [DOCKER.md](DOCKER.md#install-as-an-app--https).
- Pages are never stored on the device (shared PCs). Only styles, scripts and images are kept, and an offline page shows when the network is down. Signing out clears what the browser kept.
- `php artisan app:pwa-icons` makes the icons from the office logo.

### System mode and setup wizard
- **Settings › System mode:** Demo (training data, an orange DEMO MODE strip, demo accounts listed on the sign-in page) or Production.
- **Load demo data** is refused once real work or real set-up records exist, so practice and real records never mix.
- **Switch to Production** empties everything except roles, permissions, status lists, the Google Drive connection and settings. It keeps only your account. You must confirm a backup, type `RESET` and enter your password. SQLite databases are copied to `storage/backups/` first.
- **Setup wizard** after the switch: Sectors → Divisions → Fiscal year → Numbering (optional) → Optional extras → Done. Until it is finished, other users see a "BRO360 is being set up" page.
- **`php artisan bro360:mode [demo|production --keep=email] [--force]`** for IT and Docker. `db:seed` follows the System mode (or `SEED_DEMO_DATA`) instead of `APP_ENV`.

### Control numbers and PAP codes
- **Settings › System mode › Numbering:** a format per record type (Incoming, Outgoing, Digital documents, Tasks, PAPs), built from pieces (`{PREFIX}`, `{YYYY}`, `{YY}`, `{MM}`, `{FY}`, `{DIV}`, `{SEQ:n}`). Each has a live "next number" preview and a reset rule (yearly, monthly, never).
- The defaults reproduce the old numbers exactly. Changes apply to new records only, and search recognises every configured format.
- **Tasks** now store their control number (`task_code`). Existing tasks were given the number they already showed.
- **PAP codes are given automatically on save.** Only Super / System Administrators can override one. Anyone else's submitted code is ignored. The counter skips codes typed by hand.

### Task creation
- **"What kind of task?":** General task (office or admin work, no PAP) or PAP-based task. The PAP picker is limited to PAPs you can see, and the activity must belong to the chosen PAP.
- General tasks show a General tag in lists, the task page, My Work, dashboards, reports and the calendar. They are visible to the creator, assignees, reviewers, the creator's division heads and administrators. Their Drive files go in a "General Tasks" folder.
- **Every active task type is listed.** Picking one shows a **review workflow preview** (who reviews, in what order).
- **A type without a workflow:** you can choose an existing workflow or build a custom one. "Use this workflow for all future … tasks" links it to the type, for people allowed to edit task types.
- Task Types shows each type's workflow. Review workflows shows which task types use each one.

### Permissions
- New `system.manage` (System mode, numbering, setup wizard) and `task-types.view/create/update`, granted by additive migrations so existing role settings are kept. The full map is in [PERMISSIONS.md](PERMISSIONS.md).

### Notifications
- Device push notifications (Web Push, optional `VAPID_*` keys) and a daily "coming up" reminder (`bro360:send-upcoming-reminders`).

### Assets and styles
- No CDN: FullCalendar, Tom Select, Font Awesome (solid only) and the Public Sans font are stored on the server in `public/vendor`. A test checks that pages load no scripts or styles from the internet.
- `app.css` was split into `base.css`, `components.css` and `legacy.css`, with shell rules moved to `shell.css`. Unused legacy rules were removed.

### Still open
- Planned next: dark mode, office calendar entries, redesigned PAP / Activity / Task detail pages with tabs, and "Act as" another user for administrators.
- See the status updates in [UI-IMPROVEMENTS.md](UI-IMPROVEMENTS.md) and [UI-AUDIT-STATIC.md](UI-AUDIT-STATIC.md) for what is still open from the audits.

## 2026-11-17, Round 3: Document tracking, and Reports & PAP monitoring

**Checks:**
- 58/58 tests pass.
- 133 routes.
- An HTTP smoke test as all 7 demo users found no 403 or 500 on any link shown to a role.
- Verified in the browser on the Docker build.

### Document tracking (`routes/documents.php`)
- **Document detail** (`/documents/{id}`):
  - The control number (`I-2026-11-0003`), subject, sender/recipient, owning unit and days in office.
  - A "Now with" box showing who holds the document.
  - An overdue flag after 3 days with no action.
- **Routing:** a new `document_routings` table records each hop with Received, Acted and Released/Returned stamps (date, time, initials).
  - Allowed moves: Received → Routed → Acted → Released / Filed. Return sends the document back to the previous holder.
  - Only the current holder's unit or the heads above it can act.
- **Versions:** upload new versions.
  - Files are kept on the BRO360 server and pushed to Google Drive once Drive is connected.
  - If Drive fails, the record and the local file are kept.
- **Visibility** is now based on Sector > Division > Section (owning unit, units it was routed to, heads above them, admins). It replaces the hard-coded "everyone sees everything".
- **Access log:** records view, preview, download and slip printing. Admins and heads of the owning unit can see it.
- **Printable A5 routing slip** with a QR code and a blank routing table (To / Action / Date-time received / Initials).
- **Logbooks** (Incoming / Outgoing / Digital): filters, open and overdue counts, current holder and days in office.
- **Safer control-number generation** (`document_sequences` with a row lock). The Drive upload happens only after the record saves.
- **Demo data:** 10 BRO documents with 23 routing hops (`DemoDocumentSeeder`).

### Reports & PAP monitoring (`routes/monitoring.php`)
- **The 5 reports** are scoped by role, with shared filters (fiscal year, unit, dates, status):
  - PAP Accomplishment (physical)
  - Activity Monitoring
  - Task Completion
  - Overdue Tasks
  - Budget Utilization (financial)
- **Budget:** budget lines by object code, with ORS/BURS obligations and DV disbursements (`budget_transactions`).
  - Shows allotment, obligations, disbursements, unobligated balance, utilization % and disbursement rate.
  - Amounts are in ₱ with tabular figures.
- **Exports:**
  - CSV in UTF-8 with a BOM, so Excel shows ₱ correctly.
  - A print view with the BRO header and a Prepared / Reviewed / Approved signature block.
- **PAPs:**
  - Edit and soft delete, with permission and scope checks. Delete is blocked when the PAP has tasks.
  - The PAP page shows physical and financial progress side by side, and has budget entry forms.
- **Overdue reminders:** `bro360:send-overdue-reminders` runs daily at 07:30 Asia/Manila (scheduler container). It notifies the assignee, and also their supervisor once a task is more than 3 days overdue, at most once per task per day.
- **Demo data:** budgets for the seeded PAPs (`DemoBudgetSeeder`).

### Other changes
- The app timezone is now `Asia/Manila` (`APP_TIMEZONE`). Rows created earlier in UTC display 8 hours early. This only affects demo data.
- `routes/web.php` now loads `routes/documents.php` and `routes/monitoring.php`, so each module owns its routes.

### Known limits
- "Overdue" for documents counts calendar days, not working days. Working days would need a holiday calendar.
- Documents, budget lines and ledger entries can't yet be edited or deleted.
- There is no server-side PDF; the print view relies on the browser.
- Activity pages are not yet scoped by division.

## 2026-11-17, Round 2: P1 UI fixes and My Work
See [UI-IMPROVEMENTS.md](UI-IMPROVEMENTS.md), "Status update".

## 2026-11-17, Round 1: Foundation
- 35+ missing tables were rebuilt as migrations, and the migration conflicts were fixed.
- Seeders for roles, permissions, statuses, the demo organization and demo users.
- Docker setup ([DOCKER.md](DOCKER.md)) against the host MySQL, using a dedicated `bro360` DB user.
- Security fixes: user/role/Drive routes, login for inactive users, rate limiting, missing views and routes, review bypass.
