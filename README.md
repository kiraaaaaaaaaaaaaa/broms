# BROMS: BRO Monitoring System

BROMS (BRO Monitoring System) is the Bangsamoro Revenue Office's internal system for monitoring programs, activities and projects (PAPs), tasks and their reviews, and incoming / outgoing documents. It runs on the office network (Laravel 13, Blade pages, no internet needed for the screens themselves).

This page is for **administrators and IT**. Staff learn the system from the **quick tour** and the **User's Guide** inside BROMS (account menu › User's Guide, or `/help`).

**More documents**

| Document | What it covers |
|---|---|
| [docs/DOCKER.md](docs/DOCKER.md) | Running BROMS with Docker, everyday commands, HTTPS and installing as an app |
| [docs/PERMISSIONS.md](docs/PERMISSIONS.md) | Roles and permissions: who can do what |
| [docs/GOOGLE-DRIVE-SETUP.md](docs/GOOGLE-DRIVE-SETUP.md) | Connecting Google Drive for attachments and document files |
| [docs/CHANGELOG.md](docs/CHANGELOG.md) | What changed, round by round |
| [docs/DESIGN-SYSTEM.md](docs/DESIGN-SYSTEM.md) | Colours, components and page patterns (for developers) |

---

## Contents

1. [Getting started](#getting-started)
2. [System mode: Demo or Production](#system-mode-demo-or-production)
3. [First-time setup wizard](#first-time-setup-wizard)
4. [Installing BROMS as an app (and why it needs HTTPS)](#installing-broms-as-an-app-and-why-it-needs-https)
5. [Quick tour and User's Guide](#quick-tour-and-users-guide)
6. [Control numbers and PAP codes](#control-numbers-and-pap-codes)
7. [Creating a task: General or PAP-based](#creating-a-task-general-or-pap-based)
8. [PAP, activity and task pages](#pap-activity-and-task-pages)
9. [Dark mode](#dark-mode)
10. [Office calendar entries](#office-calendar-entries)
11. [Act as another user](#act-as-another-user)
12. [Working with lists and forms](#working-with-lists-and-forms)
13. [The menu (sidebar) by role](#the-menu-sidebar-by-role)
14. [After updating: database changes to run](#after-updating-database-changes-to-run)
15. [Commands for IT](#commands-for-it)
16. [For developers](#for-developers)

---

## Getting started

**With Docker (recommended for the office server):** follow [docs/DOCKER.md](docs/DOCKER.md). BROMS then opens at **http://127.0.0.1:8003**.

**Without Docker (a developer PC):** you need PHP 8.3 or newer (with the GD, SQLite / MySQL and OpenSSL extensions), Composer and Node.js.

```bash
composer install
cp .env.example .env          # then fill in the values below
php artisan key:generate
php artisan migrate
php artisan db:seed           # roles, permissions and status lists (+ demo data, see below)
php artisan serve
```

Settings in `.env` that matter most:

| Setting | What it does |
|---|---|
| `APP_URL` | The address people type, e.g. `https://bro360.office.lan`. |
| `DB_CONNECTION`, `DB_*` | The database (MySQL on the server, SQLite on a test PC). |
| `DEMO_USER_PASSWORD` | Password of every demo account. Without it, **Load demo data** is refused. |
| `SEED_DEMO_DATA` | `true` / `false` forces `db:seed` to add or skip demo data. Leave it empty to follow the System mode. |
| `APP_TIMEZONE` | `Asia/Manila`. Reminders and due dates use it. |
| `SESSION_SECURE_COOKIE` | `true` once BROMS is served over HTTPS. |
| `VAPID_*` | Keys for push notifications on phones and PCs (`php artisan webpush:vapid`). Optional. |

All screens, fonts, icons, the calendar and the searchable dropdowns are **stored on the server** (`public/vendor`), so BROMS works on an office network with no internet access. Only Google sign-in and Google Drive need the internet.

---

## System mode: Demo or Production

BROMS runs in one of three modes. Change it in **Settings › System › System mode** (administrators only, permission `system.manage`).

| Mode | When to use it | What people see |
|---|---|---|
| **Not chosen yet** | A fresh install. | BROMS works normally. |
| **Demo** | Training and trying things out. | An orange **DEMO MODE** strip at the top of every page. The sign-in page lists the demo accounts (one per role). |
| **Production** | Real work. | No strip, no demo accounts. |

**Load demo data** adds a sample office (sectors, divisions, sections), one account per role, and sample PAPs, activities, tasks, documents and budgets. To keep practice records away from real ones, it is refused when:
- the system is already in Production, or
- real work already exists (PAPs, activities, tasks or documents not made by demo accounts), or
- sectors, divisions or fiscal years exist that are not part of the demo.

**Switch to Production** empties BROMS so the office can start real work:
- **Deleted:** every PAP, activity, task, document, budget, sector, division, section, fiscal year, uploaded file and every account **except yours**. Real records are deleted too, not only demo data.
- **Kept:** roles and permissions, status lists, the Google Drive connection and the system's own settings. Files already in Google Drive are not touched.
- **To confirm** you tick "I have a backup of the database" (MySQL), type `RESET` and enter your current password. On SQLite, BROMS first saves a copy of the database in `storage/backups/`.
- **It cannot be undone.** Ask IT for a database backup first.

After the switch, the **setup wizard** opens (next section).

The same can be done from the command line (for IT and Docker). See [Commands for IT](#commands-for-it).

---

## First-time setup wizard

In Production mode, until setup is finished:
- **Administrators** who sign in are taken to the setup wizard.
- **Everyone else** sees a friendly "BROMS is being set up" page and can only sign out.

The wizard has short, plain steps with a progress bar:

1. **Sectors**: the big parts of the office (at least one).
2. **Divisions**: each belongs to a sector (at least one). Sections inside a division are optional.
3. **Fiscal year**: add one and make it active. PAPs, budgets and reports are filed under it.
4. **Numbering** (optional): shows the control-number formats. Most offices keep the defaults.
5. **Optional extras**: positions, fund sources and programs. You can skip this and add them later in Settings.
6. **Done**: a summary, then BROMS opens and the quick tour starts.

Next, add the staff accounts in **Settings › Access › Users** and give each person one role.

---

## Installing BROMS as an app (and why it needs HTTPS)

BROMS can be installed like an app on Windows PCs (Chrome or Edge), Android phones and iPhones / iPads. It then opens in its own window with the office logo, without the browser's address bar.

- People install it from **account menu › Install BROMS app**, or follow **User's Guide › Install the app**, which has steps for each device.
- **Browsers only allow this on a secure address:** `https://…` with a certificate the device trusts, or `http://localhost` on the server itself. On a plain `http://192.168.x.x` address BROMS still works in the browser but **cannot be installed**; the User's Guide tells people this.
- The app **never stores pages** (they hold personal data and office PCs are shared). It only keeps the styles, scripts and images so pages load faster, and shows a "You are offline" page when the network is down. Signing out clears what it kept.

How to set up HTTPS on the office network (Caddy with its own certificate authority, the office's certificate authority, or mkcert for testing), and the `.env` settings that go with it: [docs/DOCKER.md › Install as an app & HTTPS](docs/DOCKER.md#install-as-an-app--https).

---

## Quick tour and User's Guide

- **Quick tour:** a short, step-by-step walk through the screen (menu, search, notifications, account menu, the page itself). The steps match the person's role, so staff and administrators see different stops.
  - It starts by itself **once per account**, the first time someone opens their home page (Overview or My Work). Pressing **Skip tour** also counts as done.
  - It works with the keyboard (arrow keys, Esc to close) and on phones.
  - Anyone can take it again from **account menu › Take the tour** or **My profile › Show me the tour again**.
- **User's Guide** (`/help`, also in the account menu): plain-language help with a table of contents: getting started, finding things, My Work, reviews, PAPs, activities, tasks, PAP / activity / task pages, calendar, documents, reports, notifications, your account, dark mode, installing the app and questions and answers. People only see the sections for the parts of BROMS they can use; administrators also see a **For administrators** section, and people who may act as others an **Act as another user** section.

---

## Control numbers and PAP codes

Every document, task and PAP gets its own **control number**. Administrators set how they look in **Settings › System › System mode › Numbering** (or in step 4 of the setup wizard).

**Defaults** (the same numbers BROMS always printed):

| Record | Default format | Example | Counter starts again |
|---|---|---|---|
| Incoming document | `{PREFIX}-{YYYY}-{MM}-{SEQ:4}` (prefix `I`) | `I-2026-11-0007` | every year |
| Outgoing document | same, prefix `O` | `O-2026-11-0003` | every year |
| Digital document | same, prefix `D` | `D-2026-11-0012` | every year |
| Task | `{PREFIX}-{YYYY}-{SEQ:4}` (prefix `TSK`) | `TSK-2026-0043` | every year |
| PAP | `{PREFIX}-{YYYY}-{SEQ:3}` (prefix `PAP`) | `PAP-2026-007` | every year |

**Building a format.** Click the pieces to add them; the screen shows the **next number** as you type.

| Piece | Means |
|---|---|
| `{PREFIX}` | the prefix you set (letters and digits) |
| `{YYYY}` / `{YY}` | year, e.g. `2026` / `26` |
| `{MM}` | month, `01` to `12` |
| `{FY}` | the active fiscal year |
| `{DIV}` | the division's code (`GEN` when there is none) |
| `{SEQ:4}` | the running number with 3 to 6 digits, e.g. `0043` (**required**) |

- Other allowed characters: capital letters, digits and `- / _ .` (at most 40 characters).
- The counter can start again **every year**, **every month** or **never**.
- **Changes only apply to new records.** Numbers already given out never change, and search still finds records by their old numbers.
- BROMS never gives the same number twice, even after a restore or when someone typed a code by hand.

**PAP code rule.**
- The PAP code is **given by BROMS when the PAP is saved**. The form shows "Assigned automatically when you save" with the next code.
- Only **Super Administrators and System Administrators** see a PAP code box with **Override automatic code**, on both the add and edit forms. A typed code must be unique; the automatic counter then skips it.
- Everyone else cannot set or change a PAP code; BROMS ignores any code they try to send. Existing PAP codes are kept as they are.

---

## Creating a task: General or PAP-based

**All tasks › New task** opens one form, in this order:

1. **What kind of task?**
   - **General task**: office or admin work not linked to a PAP or activity. It shows a **General** tag everywhere tasks are listed, and appears as "General" in reports. People who can see it: whoever created it, its assignees and reviewers, the heads of the creator's division, and administrators. Its Google Drive files go in a "General Tasks" folder.
   - **PAP-based task**: counts toward a program, activity or project. Choosing the **PAP** is required (only PAPs you are allowed to see are listed); the **activity** is optional and must belong to that PAP.
2. **Task type** (all active types are listed). As soon as you pick one, a **review workflow preview** shows who checks the task and in what order, e.g. "1. Section Supervisor → 2. Division Head → 3. Sector Head".
3. **If the type has no review workflow yet:**
   - **Choose an existing workflow** from the searchable list, or
   - **Create a custom workflow** (people allowed to build workflows): the workflow builder opens in a new tab; activate the workflow there, come back and press **Refresh the list**.
   - **Use this workflow for all future … tasks** (people allowed to edit task types) links the workflow to the task type, so the next person doesn't have to choose.
4. Assignees, schedule and description as before.

In **Settings › Setup › Task types**, each type shows its linked workflow and a shortcut to create one. **Review workflows** shows which task types use each workflow.

---

## PAP, activity and task pages

Opening a PAP, an activity or a task shows the same layout:

- **A summary at the top:** the code or control number (with a **Copy** button), status, dates, the people responsible and progress. **Print summary** prints the main facts.
- **Tabs** for the rest, with a count on each tab:
  - **PAP:** PAP information · Activities · Budget · Tasks · Linked documents · History
  - **Activity:** Details · Tasks · Documents (readiness checklist: Concept Note, APF, Memo, PAR) · Timeline
  - **Task:** Overview · Files & documents · Review · Comments · History (one merged list)
- Tabs work with the keyboard (arrow keys) and scroll sideways on phones. BROMS remembers each person's last tab per kind of page, and a copied link opens the same tab.
- **Task "Next step" bar:** tells the person what should happen now and shows only the buttons they may use at that moment (Start task, Forward for review, Revise and resubmit, Approve, Return with remarks, Mark as received, Reassign). Each one asks for confirmation. On phones the bar stays at the bottom of the screen.
- **Review progress:** the Review tab lists each review step in order with its reviewers, dates and remarks: Done, Current step, Returned for revision or Not reached yet.
- Completed tasks no longer show the edit, upload and reassign controls.

---

## Dark mode

- Everyone can switch BROMS to a **dark look**: **account menu › Dark mode**, or **My profile › Appearance**.
- **Light is the default.** BROMS does not follow the computer's own dark setting; each person chooses for themselves.
- The choice is saved to the **account** (column `users.theme`), so it follows the person to every PC and phone. Printed pages always use the light look.
- No permission is needed and there is nothing to set up.

---

## Office calendar entries

The Calendar shows **office events** (holidays, meetings, deadlines, trainings, events, other) next to activities and task due dates.

- **Who sees an entry:** each entry is for **Everyone**, **one sector** or **one division**. People see only the entries meant for them. Upcoming entries also appear on the dashboards.
- **Who can add, change and delete entries:** people whose role has **`calendar.manage`**. Super and System Administrators have it by default; give it to another role (for example an administrative officer's role) in **Settings › Access › Roles & permissions**.
- **How:** on the Calendar page press **Add calendar entry** or click a date; drag an entry to move it or drag its edge to lengthen it; click an entry for **Edit** or **Delete** (deletes ask first and keep the record as deleted in the database). All entries are listed in **Settings › Setup › Office calendar**.
- Everyone can hide or show activities, tasks and office events with the **Show** switches above the calendar.

---

## Act as another user

**Super Administrators and System Administrators** whose role has **`users.impersonate`** can use BROMS as another person, to help them or to check what their role can see.

- **Start:** account menu › **Act as…**, or **Act as** on a row in **Settings › Access › Users**. Pick a role, then the person; a reason is optional but recommended.
- **Rules:** nobody can act as an administrator (Super or System), an inactive account or themselves.
- **While acting:** a blue strip on every page says **You are acting as …** with a **Return to my account** button (also in the account menu), and the browser tab title starts with "[Acting as]". Their profile and password, the tour, notifications' read state and device notifications, users and roles, System mode and settings, the Google connection and starting another act-as are blocked. **Sign out** returns to the administrator's own account.
- **What it does to data:** actions are done as that person (an approval counts as theirs), so workflows behave exactly as they would for them. Use it with care.
- **Logging:** every change made while acting also stores the real administrator (`acting_by`) and shows "Admin (acting as person)" in task, document and PAP histories; notifications sent while acting say so. **Settings › Access › Act-as history** lists every visit with who, as whom, when, how long, the reason and how it ended.
- **Automatic stop:** after 60 minutes without activity, or at once if the administrator loses the permission or is deactivated. Visits left open when a browser was closed are ended by `php artisan bro360:close-stale-impersonations` (scheduled every 15 minutes).

---

## Working with lists and forms

**Tables (lists).**
- **Rows per page:** every list has a "Rows per page" choice of **5, 10 or 50** (10 by default) and shows "Showing 1–10 of 34". Filters and search stay when you change it.
- **Columns:** the **Columns** button above a table hides or shows columns. Identity and action columns always stay. The choice is remembered per person on that computer, so shared PCs keep each person's own setup. **Show all columns** puts everything back. On small screens, less important columns start hidden.
- **Search** treats `%` and `_` as ordinary characters, so searching for "50%" finds "50%".
- Short tables inside detail pages (activities of a PAP, document versions and the like) page 10 rows at a time with Previous / Next. Printing always shows all rows.

**Searchable dropdowns.**
- Any dropdown with more than 7 choices (and the ones marked for it) can be **typed into to filter** the list. Lists where you pick several people show each choice as a small chip you can remove.
- People and PAP pickers that could be long **search the server as you type**, and only offer people and PAPs you are allowed to see.
- If the script cannot load, the plain dropdown still works.

**Confirmation dialogs.**
- Deleting, deactivating, approving or returning a review, submitting for review, reassigning, routing or releasing a document, switching modes and other actions that are hard to undo ask first in a clear dialog with **Cancel** and a coloured confirm button.
- For dangerous actions the dialog starts on **Cancel**, so pressing Enter does not delete anything. The most dangerous ones (like **Switch to Production**) ask you to type a word first.
- After you confirm, the button shows that it is working and cannot be pressed twice.
- Success and error messages also appear for a few seconds in a corner of the screen.

---

## The menu (sidebar) by role

The menu only shows what each person can actually open, so nobody sees a link that leads to an "access denied" page.

| Section | Items | Who sees them |
|---|---|---|
| **Home** | Overview | Everyone except Staff and people with no role (their home page is My Work) |
| | My Work (with tabs **My list**, **Assigned to me**, **Waiting for my review**) | Everyone. The review tab and the badge appear only for people who have reviews or assignments. |
| | Notifications | Everyone |
| **Plans & work** | Programs & projects (PAPs), Activities, All tasks, Calendar | Everyone with a role |
| **Records** | Documents (Incoming / Outgoing / Digital tabs inside the page) | Everyone with a role |
| **Reports** | Reports | Sector Heads, Division Heads, Supervisors and administrators |
| **Settings › Setup** | Fiscal years, Offices & divisions, Programs, Fund sources, Task types, Review workflows | Only people who can add or edit them (administrators by default) |
| | Office calendar | People with `calendar.manage` (administrators by default) |
| **Settings › Access** | Users, Roles & permissions, Google Drive | Administrators by default |
| | Act-as history | Super / System Administrators with `users.impersonate` |
| **Settings › System** | System mode (with Numbering) | People with `system.manage` (administrators) |

Lists inside each page are further limited by **scope** (sector, division, section, assignment), so a Division Head sees their own division's PAPs and tasks. Details per permission: [docs/PERMISSIONS.md](docs/PERMISSIONS.md).

Old addresses such as `/my-tasks` and `/my-reviews` (for example in older notifications) still work; they forward to the matching My Work tab.

While an administrator acts as another user, the menu is exactly that person's menu (Settings entries that are blocked while acting are hidden).

---

## After updating: database changes to run

After copying a new version of BROMS to the server, run the database updates once (Docker: prefix with `docker compose exec app`):

```bash
php artisan migrate
```

Round 5 (dark mode, office calendar entries, act as) adds these. All of them only add new tables or new empty columns, keep existing data and role settings, and can be undone with `php artisan migrate:rollback`:

| Migration | What it adds |
|---|---|
| `2026_11_21_000100_add_theme_to_users_table` | `users.theme` (light / dark) |
| `2026_11_21_000200_create_calendar_events_table` | `calendar_events` (office calendar entries) |
| `2026_11_21_000210_add_calendar_manage_permission` | permission `calendar.manage`, given to Super / System Administrator |
| `2026_11_21_000400_create_impersonation_logs_table` | `impersonation_logs` (Act-as history) |
| `2026_11_21_000410_add_users_impersonate_permission` | permission `users.impersonate`, given to Super / System Administrator |
| `2026_11_21_000420_add_acting_by_to_log_tables` | `acting_by` on task, routing, document access and budget logs |
| `2026_11_21_000430_add_acting_by_to_task_comments_table` | `acting_by` on task comments |
| `2026_11_21_000500_add_acting_by_to_document_routings_table` | `acting_by` per routing stamp on document routings |
| `2026_11_21_000510_add_last_seen_at_to_impersonation_logs_table` | `impersonation_logs.last_seen_at` (automatic stop after no activity) |

Then clear cached settings so the new menu entries and permissions show: `php artisan optimize:clear`. Make sure the scheduler is running (see below): it now also ends act-as visits nobody stopped.

The rename to BROMS (BRO Monitoring System) adds one data update. It changes only the demo accounts, and `php artisan migrate:rollback` puts them back:

| Migration | What it changes |
|---|---|
| `2026_11_24_000100_rename_demo_account_emails` | The seven demo accounts' emails move to `…@broms.test` (same accounts, passwords and work; skipped for an account whose new email already exists) |

If you kept a demo account when you switched to Production (for example `admin@bro360.test`), it now signs in as `admin@broms.test`, with the same password.

Also set `APP_NAME="BRO Monitoring System"` in `.env` (and `MAIL_FROM_NAME` if it is set; for Docker, in the environment the container uses), then run `php artisan optimize:clear`. E-mails use it as the sender name and in their header and footer; until it is set they say "Laravel".

---

## Commands for IT

Prefix with `docker compose exec app` when running in Docker.

| Command | What it does |
|---|---|
| `php artisan bro360:mode` | Shows the current mode, whether setup is finished, and record counts. |
| `php artisan bro360:mode demo [--force]` | Loads demo data (same rules as the button). `--force` skips the question. |
| `php artisan bro360:mode production --keep=admin@example.org [--force]` | Switches to Production, keeping only that administrator account. `--force` skips the questions and counts as "I have a backup". |
| `php artisan app:pwa-icons` | Makes the app icons from `public/images/mfbm.png`. Run again only when the logo changes. |
| `php artisan bro360:send-overdue-reminders [--dry-run]` | Overdue task reminders (scheduled daily at 07:30). |
| `php artisan bro360:send-upcoming-reminders [--dry-run]` | Reminders for tasks due soon, activities starting soon and personal to-dos due today (scheduled daily). |
| `php artisan bro360:close-stale-impersonations` | Ends act-as visits left open (no activity for 60 minutes). Scheduled every 15 minutes. |
| `php artisan bro360:check-links [--user=email] [--js]` | Opens every page as each demo user and reports broken links, forms and scripts. Changes are rolled back. |
| `php artisan webpush:vapid` | Creates the keys for push notifications (once per server). |

Scheduled reminders need the scheduler (`php artisan schedule:work`, or a cron entry for `php artisan schedule:run` every minute) and a queue worker. The Docker setup runs both.

If you keep a demo account when switching to Production (for example `--keep=admin@broms.test`), its password is the shared demo password: sign in and change it in **My profile** straight away.

---

## For developers

- **Tests:** `php artisan test --compact` (SQLite in memory, takes a few minutes). Keep it green before every commit.
- **Code style:** `vendor/bin/pint --dirty`.
- **No CDN:** third-party files are installed with `npm install -D <package>@<exact version>`, copied into `public/vendor/`, and loaded with `asset('…')?v=filemtime` so browsers pick up new versions.
- **Where things live:**
  - roles: `app/Support/Roles.php`
  - menu: `app/Support/Navigation.php`
  - shared page data: `app/View/Composers/ShellComposer.php`
  - tour steps: `app/Support/TourSteps.php`
  - control numbers: `app/Services/IdGenerator.php`
  - System mode: `app/Services/SystemModeService.php`
  - dark mode: `app/Support/Theme.php`, `public/js/theme.js` (dark tokens under `:root[data-theme="dark"]` in `base.css` / `shell.css`)
  - office calendar entries: `App\Models\CalendarEvent`, `CalendarEventController`, `CalendarEventPolicy`
  - act as: `app/Services/Impersonation.php`, `ImpersonationController`, middleware `HandleImpersonation` and `not-impersonating`
  - safe search: `app/Support/Like.php` and the `Searchable` model trait
  - lookups for searchable dropdowns: `LookupController` (`/lookup/*`)
- **Shared page pieces:**
  - Blade components: `<x-page-header>`, `<x-pagination>`, `<x-column-toggle>`, `<x-filter-bar>`, `<x-confirm>`, `<x-modal>`, `<x-status>`, `<x-control-no>`, `<x-tabs>` / `<x-tabs.panel>`
  - scripts: `table-tools.js`, `select.js`, `dialog.js` (`window.BroDialog`), `tour.js`, `pwa.js`, `tabs.js`, `theme.js`, `calendar-events.js`, `act-as.js`
  - patterns and tokens: [docs/DESIGN-SYSTEM.md](docs/DESIGN-SYSTEM.md)
