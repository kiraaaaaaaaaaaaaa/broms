# BROMS — Static UI/UX Audit (Blade + CSS)

Date: 2026-11-17 · Scope: code-level read of `resources/views/**` and `public/css/*.css` · Nothing was run or rendered.
Reference: `..\reference-mockup.html` (v9). Treated as a direction, not a spec (see §1.7).

All paths are relative to `bro360/`. `file:Lnn` means a line in that file at the time of this audit. Other agents are editing routes, controllers and models in parallel, so recheck line numbers before you patch anything.

---

## 0. Executive summary

The app has a clean base: a dark-green sidebar, a white topbar, and a consistent green and gold palette. Underneath, it is 15k lines of CSS where each module re-invented its own components. There are 14 `*-summary-card` variants, 67 distinct button class names, 553 unique hex values and only 23 custom properties. Three icon systems are mixed. There are no permission-gated menus, no overdue signal anywhere, no ₱ amounts anywhere, and one `aria-*` attribute in the whole view layer. The dashboards are the most generic part: a gradient "Welcome to BROMS!" banner with 6–10 big-number tiles on top of every role's screen. The task detail page is the most important screen, and it hides the task's status. The best place to start is the cheap P1 items: broken CSS includes, missing page titles, the double calendar init, duplicate IDs on the liaison page, nav gating, and status badges. After that, rebuild the Staff dashboard as a "My Work" workspace.

---

## Status (2026-11-18, after Round 4)

This audit describes the code as it was on 2026-11-17. Line numbers below are out of date. The table shows where each item in §5 stands now. See also [CHANGELOG.md](CHANGELOG.md) (Rounds 2 to 4) and the status updates in [UI-IMPROVEMENTS.md](UI-IMPROVEMENTS.md).

**Key:**
- **Resolved:** done.
- **Partly:** the main problem is fixed; the note says what is left.
- **Open:** not started.
- **Planned:** scheduled for the next round.

| # | Item | Status | Notes |
|---|---|---|---|
| 1 | Global `errors.css` include | Resolved | Only the error layout loads it. |
| 2 | Dead `dashboard.css` links | Resolved | Removed. |
| 3 | Page titles | Resolved | Every page sets its title. `<x-page-header>` owns the one `<h1>`; a test checks it. |
| 4 | Calendar double init | Resolved | One FullCalendar instance, now self-hosted. A failed load shows an inline message, not `alert()`. |
| 5 | Liaison duplicate IDs | Partly | IDs and labels are unique per routing. The status list still offers Completed to the liaison. |
| 6 | Sidebar gating and active state | Resolved | `App\Support\Navigation`: plain-language sections, entries gated by permission and route, and Documents is a direct link (no expander). The review screen is the **Waiting for my review** tab of My Work. `SidebarRoleMatrixTest` covers every role. |
| 7 | Overdue signal | Resolved | Overdue and due-today flags on task lists, My Work, dashboards (`<x-dashboard.due>`), and an "Overdue only" task filter. |
| 8 | One status badge | Resolved | `<x-status>` everywhere; the dashboard copy was deleted. |
| 9 | Task detail priorities | Partly | Status pill, control number, reading order, controls hidden on finished tasks, one history timeline. **Planned:** the review stepper and "next step" bar (detail pages redesign). |
| 10 | One task progress formula | Resolved | `Task::getProgressAttribute()`. |
| 11 | Focus and contrast | Partly | `--muted` is `#5c6b62`. Form fields, the menu and tabs have a visible focus ring. Buttons and links rely on the browser's own ring, and a few module rules still set `outline: none`. |
| 12 | Inert or broken controls | Resolved | Report cards are real links (open, CSV, print). Modals use `<x-modal>` with labelled fields and reopen with their errors. |
| 13 | Token layer | Resolved | Tokens live in `base.css`, and undefined tokens are guarded. |
| 14 | Shared Blade components | Resolved | The shared set is `<x-page-header>`, `<x-panel>`, `<x-empty>`, `<x-modal>`, `<x-status>`, `<x-control-no>`, `<x-money>`, `<x-icon>`, `<x-pagination>`, `<x-column-toggle>`, `<x-filter-bar>` and `<x-confirm>`. There is no separate `<x-data-table>`: tables use `data-col-toggle` and `table-tools.js`. |
| 15 | Dashboards without slop | Resolved | Context strip, linked counts, one shared task queue, a dashboard per role (with a new Supervisor dashboard), the readiness matrix on the Division and Sector views, and an admin System console. |
| 16 | Topbar | Partly | Real role and unit, a labelled sign-out, `aria-expanded` menus, and a View Composer (`ShellComposer`). **Open:** a fiscal-year chip. |
| 17 | One icon system | Partly | `<x-icon>` everywhere. Font Awesome is self-hosted (solid set only), the CDN and the regular set are gone. |
| 18 | Personal work surfaces | Resolved | The **My Work** hub has three tabs, and old `/my-tasks` and `/my-reviews` links forward to them. |
| 19 | Tasks registry filters | Resolved | Search, status, assignee, PAP, division and an overdue toggle, with rows per page and column toggles. |
| 20 | Activities filters | Partly | PAP, status and quarter filters, and rows per page. **Open:** a date range. |
| 21 | Documents as a records log | Resolved | Round 3: logbooks, control numbers, the current holder and days in office. |
| 22 | Workflow templates | Resolved | One stage editor dialog, labelled move up / down buttons, and a "Used by task types" line on each workflow. |
| 23 | Org vocabulary | Resolved | Sector › Division › Section in org management, user forms and the setup wizard. |
| 24 | Forms | Resolved | Searchable multi-selects with chips replace Ctrl-click lists. Filter fields have labels (`<x-filter-bar>`). |
| 25 | Inline CSS | Resolved | Login and liaison have no `<style>` blocks; `app.css` is split and pruned. |
| 26 | Login copy and brand | Resolved | Office logo, office name, "Sign in". Demo accounts are listed only in Demo mode. |
| 27 | Notifications | Partly | Readable type labels; links go through `notifications.open`. **Open:** grouping by Today / Yesterday / Earlier. |
| 28 | Font | Resolved | Public Sans is self-hosted (`public/vendor/public-sans`). |
| 29 | Control numbers everywhere | Resolved | Formats are configurable (Settings › System mode › Numbering, `IdGenerator`). Tasks store `task_code`, PAP codes are automatic, and numbers show with `<x-control-no>`. |
| 30 | Received / Released stamps | Partly | On document routing (Round 3). Not yet on task reviewer cards or the liaison page. |
| 31 | Printable routing slip | Partly | An A5 slip for documents (Round 3). Tasks still print the QR code only. |
| 32 | Money formatting | Resolved | `<x-money>` on PAP budgets and reports. |
| 33 | Fiscal-year context in the topbar | Open | Fiscal-year filters stay on each list and report. |
| 34 | Dark mode | Planned | Light by default, with a per-account toggle. |
| 35 | Calendar | Partly | Self-hosted, a list view, and a "Showing …" scope line. **Planned:** office calendar entries with legend and filters. |
| 36 | Task history | Resolved | One merged, inline timeline on the task page. |
| – | My Work workspace (§5 spec) | Resolved | Built in Round 2: To-do, Board and Notes. |

---

## 1. Design system inventory

### 1.1 Tokens actually defined (`public/css/app.css:9-32`)

| Token | Value | `var()` uses | Literal-hex uses that should be the var |
|---|---|---|---|
| `--green-950` | `#102c20` | 77 | 3 |
| `--green-900` | `#153b2a` | 69 | **27** |
| `--green-800` | `#1c5038` | 55 | 9 |
| `--green-700` | `#286747` | 45 | **22** |
| `--green-100` | `#e8f1eb` | 30 | 2 |
| `--gold` | `#d8b65c` | 10 | 4 |
| `--bg` | `#f5f7f5` | **1** | 8 |
| `--white` | `#ffffff` | 21 | `#fff` ×118, `#ffffff` ×17 |
| `--text` | `#24352b` | 36 | 4 |
| `--muted` | `#829087` | 94 | 6 |
| `--border` | `#e7ece8` | 118 | 5 |
| `--radius-sm/md/lg` | 7/10/14px | 6/9/1 | (see radius below) |
| `--shadow-sm` | `0 2px 8px rgba(0,0,0,.04)` | 9 | — |
| `--sidebar-width` | 260px | 2 | — |

A second, parallel token set sits at `app.css:7922-7928` (`--pap-green`, `--pap-gold`, `--pap-text`, `--pap-muted` = `#78877e`, `--pap-border` = `#e5ebe6`, …). These duplicate the root tokens with slightly different values.

There are also undefined custom properties in use, all with hard-coded fallbacks: `--surface` (23 uses), `--text-primary` (22), `--text-muted` (18), `--text-secondary` (12), `--primary` (11, fallback `#174d3a`, which is not a defined green), `--surface-secondary` (8) and `--primary-dark` (2). Example: `app.css:4250, 4307, 4317`. These come from the Workflow Template block (`app.css:4243+`) and render in Tailwind gray (`#1f2937`, `#374151`), not the BRO palette.

There are no semantic status tokens: no success, warning, danger or info colors. Every module picks its own reds: `#dc2626` ×8, `#b42318` ×7, `#991b1b` ×3, plus `#fff1f0`, `#fcebea` and `#fee2e2` for soft backgrounds.

### 1.2 Color drift (app.css)

- 1,283 hex literals and **553 unique** values.
- **191 unique near-white/pale tints** (`#e?????` and `#f?????`), e.g. `#edf0ed` ×25, `#edf1ed` ×18, `#edf0ee` ×7, `#edf1ee` ×6, `#e9efeb`, `#e9eeea`, `#e8ede9`, `#e8ece9`, `#e7ece8`, `#e5ebe6`, `#e5eae6`. These are visually identical borders and backgrounds and should collapse into 2–3 tokens.
- 57 Tailwind slate/gray literals (`#64748b` ×13, `#e5e7eb` ×13, `#94a3b8` ×6, `#374151` ×5, …). Cool grays mixed into a warm-green UI make some modules look off-brand (Workflow Templates, Task Types, Calendar toolbar).
- Views add 235 more hex literals, including the 18 sidebar SVGs with `fill="#e3e3e3"` (`components/sidebar.blade.php:31-214`) and inline styles in `tasks/show.blade.php:96-112`.

### 1.3 Typography

- `body { font-family: Inter, "Segoe UI", Arial }` (`app.css:42`), but **Inter is never loaded**: there is no `@font-face` and no font `<link>` in `layouts/app.blade.php:11-13`. On government Windows PCs the app renders in Segoe UI. Elsewhere it renders in Arial.
- `public/css/errors.css` sets `body { font-family: 'Inter', sans-serif; background:#f3f6f3 }` plus a `*{margin:0;padding:0}` reset. **It is included on every page** from `components/sidebar.blade.php:1`, after app.css, so it overrides the body font stack (dropping the Segoe UI fallback) and the background. This is the most likely cause of "fonts look different on my PC".
- **39 distinct `font-size` values.** 12px ×180, 11px ×148, **10px ×98, 9px ×11**, 13px ×79 and then a long tail (15, 17, 19, 21, 22, 23, 25, 26, 27, 28, 29, 30, 32, 42 px, plus 1rem, 1.65rem and 1.8rem). Most data and labels in the UI are 10–12px.
- Font weights include 750 ×58, 650 ×28 and 800 ×30. These only render as intended with a variable font, and Inter isn't loaded, so Segoe UI snaps them to 600 or 700.
- **No `tabular-nums` anywhere** (0 hits). Dates, counts, percentages, task numbers and any future ₱ amounts jitter in columns.
- 25 `text-transform: uppercase` and 55 `letter-spacing` rules. Some views also hard-code caps in markup (`paps/index.blade.php:97-103`, `activities/index.blade.php:65-72`, `activities/show.blade.php:53-75`).

### 1.4 Radius and shadow

- Radius: 7px ×49, 8px ×42, **20px ×41** (pills), 6px ×31, 10px ×31, 12px ×20, 9px ×19, 5px ×17, 11px ×14, 14px ×8, 13px ×7, 4px ×6, 30px ×4, 3px, 16px, and a handful of per-corner values. The `--radius-*` vars are used only 16 times.
- Shadow: **50 distinct `box-shadow` declarations**, e.g. `0 2px 8px rgba(26,54,38,.035)`, `rgba(25,54,38,.035)`, `rgba(20,40,30,.025)` and `rgba(16,44,32,.035)` (same intent, four values). Modal shadows use `rgba(0,0,0,.2/.22/.25)`.

### 1.5 Component duplication (app.css, 286 section comments)

- Summary/stat cards: `.stat-card` (319), `.user-summary-card` (**twice**: 1362 and 2011), `.org-summary-card` 2556, `.fy-summary-card` 3641, `.workflow-summary-card` 4377, `.fs-summary-card` 5640, `.program-summary-card` 6500, `.program-output-summary-card` 7372, `.pap-summary-card` 8095, `.activity-summary-card` 8407, `.activity-show-summary-card` 8886, `.task-show-summary-card` 10619, `.task-index-summary-card` 11940, `.notification-summary-card` 12331. Org Management reuses the Role Management class (`organizational-management/index.blade.php:35` uses `role-summary-card`).
- Modals: 77 `*modal*` rule heads. `.btn-primary` is defined or overridden in 22 places (`app.css:801, 1942, 1957, 2867, 10528, 10795, 10823, 12736, …`).
- Buttons in markup: **67 distinct class names** containing btn/button (`btn`, `btn-primary`, `pap-btn-primary`, `fs-btn-primary`, `fy-primary-btn`, `program-btn-primary`, `program-output-primary-btn`, `task-index-primary-btn`, `task-show-btn-primary`, `workflow-btn-primary`, `notification-primary-btn`, `activity-create-btn`, …).
- The "ORGANIZATIONAL MANAGEMENT" block is written twice (`app.css:2534` and `app.css:2822`).
- `public/css/pap-management.css` (259 lines) is **orphaned**: nothing links it, and its rules duplicate `app.css:944+`. `reports.css` is pulled in by `@import` at `app.css:1`.
- Two views link `css/dashboard.css` (`dashboard.blade.php:9`, `dashboards/sector-head.blade.php:9`). **That file does not exist**, so every load returns a 404. The `<link>` also sits inside `<body>`.

### 1.6 Icon systems (four, mixed)

| System | Where | Count |
|---|---|---|
| Inline Material-style SVG paths, `fill="#e3e3e3"` hard-coded | `components/sidebar.blade.php` | 18 |
| Font Awesome 6.7.2 (CDN, loaded globally `layouts/app.blade.php:12`) | `fund-sources/index` (19), `programs/index` (20), topbar bell (`layouts/app.blade.php:69`) | ~40 |
| Unicode geometric glyphs as "icons" (▤ ▧ ☷ ◷ ◌ ✓ ⌛ ↻ ⟳ ⌕ ↙ ↩ Ⅱ ☰ ↪ ← ↑ ↓ × ⓘ ●) | all dashboards, `fiscal-years`, `workflow-templates`, `paps/index:154`, `organizational-management:65`, topbar `☰` and `↪` | ~70 |
| Emoji | `fiscal-years/index` 📅 ×2, `workflow-templates/index:288` 🔒 | 3 |

There is also a dead tag, `<icon name="map-pin" />`, at `components/dashboard/upcoming-activities.blade.php:48`. It renders nothing, which suggests someone expected an icon component.

The Calendar nav item at `sidebar.blade.php:72-78` lacks the `<span class="nav-icon">` wrapper, so its icon is mis-sized and mis-aligned relative to the other items.

### 1.7 Inline `<style>` blocks and inline styles

| File | Block | Size |
|---|---|---|
| `auth/login.blade.php` | L9–L337 | 328 lines / ~7.4 KB, 31 unique hex, own gradient brand panel |
| `tasks/liaison.blade.php` | L9–L349 | 340 lines / ~8.1 KB, 25 unique hex, standalone HTML doc (no layout) |
| `tasks/show.blade.php` | L1264–L1294 | ~0.8 KB, inside the JS `printTaskQr()` popup template |
| `welcome.blade.php` | L15–L17 | Laravel default page (unused?) |

`style="…"` attributes: `organizational-management/index` ×6, `tasks/show` ×4 (whole progress bar at L96-112), `sector-head` ×3, and others ×1–2. Most are dynamic widths (fine). The `show.blade.php:96-112` bar and `organizational-management:61,74,141,236,334` are static layout and should become classes.

### 1.8 Versus the v9 mockup

What to take from `reference-mockup.html`:

- Its token structure (L9-43): semantic `--danger/--warning/--info/--success` plus `-soft` pairs, `--surface`/`--surface-soft`, `--border-strong` and two shadow levels.
- Its global `:focus-visible` rules (L95-96).
- Its `html[data-theme="dark"]` override (L466+).
- Its persona/capability matrix (`state.personas`, ~L2275). It is the right model for nav gating.

What not to copy:

- Its neutrals are Google Workspace grays (`#202124`, `#5f6368`, `#dadce0`) with `"Google Sans"`. That would make BRO look like Gmail.
- Its persona list (staff, supervisor, sector, admin) has no Division Head, so it does not match the five target roles.

---

## 2. Layout and navigation

### 2.1 Shell (`layouts/app.blade.php`)

- **Title defaults are wrong.** `<title>@yield('title','Dashboard')` (L7), page heading default `'Dashboard'` (L38) and subheading default `'Welcome to BROMS'` (L42). 15 views set no `page-title` (list in §3.0), so the Calendar, Activities, Notifications, Workflow Templates, Users and other pages show **"Dashboard / Welcome to BROMS"** in the topbar and "Dashboard | BROMS" in the browser tab.
- The page heading is a `<div class="page-heading">`, not an `<h1>`. Most pages then add their own `h1` or `h2` with a near-duplicate title, for example topbar "My Tasks" over in-page "My tasks" (`tasks/mytasks.blade.php:14`) and topbar "Task Management" over "Task List" (`tasks/index.blade.php:14`). Every page has two stacked titles.
- **The DB query runs inside the layout.** L53-65 calls `unreadNotifications()->count()` and `notifications()->latest()->take(5)` in a `@php` block on every request. That belongs in a View Composer, but the UI concern is that the dropdown has no loading or error state.
- Notification toggle (L67) has a `title` but no `aria-expanded` or `aria-controls`. The dropdown does not close on Esc (only on outside click, L197-204), and nothing manages focus.
- The user block (L141-164) shows the initial, the name and a hard-coded **"BROMS User"** (L153). It never shows role, division or section, even though the system's entire logic is role- and org-based.
- Logout is a bare `↪` glyph (L159-161) with only a `title`. There is no visible text and no `aria-label`.
- No breadcrumbs slot. Two pages hand-roll one: `tasks/show.blade.php:47-51` always says "My Tasks /" even when you arrived from Tasks, PAP or a dashboard, and `notifications/index.blade.php:9-11` is static text, not links.
- No fiscal-year context anywhere in the chrome, even though PAPs, reports and filters are FY-scoped.
- No global search.

### 2.2 Sidebar (`components/sidebar.blade.php`)

The structure, in order, with **no gating at all**: there is no `@can` or `@role` in the file, so every user (Staff included) sees every link.

| Section | Items (line) |
|---|---|
| Overview | Dashboard (L20) |
| Operations | PAP Management (L30), Activities (L36), Tasks (L42), My Tasks (L48), **Action Center** (L54-57, which goes to `tasks.my-reviews`) |
| Monitoring | Calendar (L72). Commented out: Monitoring, Analytics, Reports (L67-88) |
| Records | "Document" expandable (L102-135): Incoming, Outgoing, Digital |
| Administration | Fiscal Year Management (L144), Organizational Management (L150). Commented out: Budget Setup, Catalogs |
| System | Workflow Templates (L176), User Management (L188), Role Management (L194), Fund Source Management (L200), Program Management (L207), Task Types (L213). Commented out: Logbook Configuration, Audit Logs |
| Footer | "BROMS Internal Management System / Version 1.0.0" (L228-232) |

Problems:

- **Gating.** A Staff user sees eight admin and config links. Reports (`/reports`, route exists) and Notifications are not in the nav at all. The mockup's persona `pages` array is a good spec; §5 has a proposed matrix.
- **Active-state bug.** "Tasks" uses `routeIs('tasks.*')` (L42), which also matches `tasks.my`, `tasks.my-reviews` and `tasks.show`. On My Tasks, two items are highlighted. On a task opened from My Tasks, "Tasks" is highlighted instead.
- **Naming.**
  - "Action Center" in the nav becomes "My Reviews" in the topbar (`tasks/myreviews.blade.php:5`) and "Review Queue" in the H2 (L14): three names for one screen.
  - "Document" is singular.
  - Six labels carry a redundant "Management" suffix.
  - "PAP Management" and "Program Management" sit in different groups even though Programs are the parent of PAPs.
- The expandable "Document" parent is a `<div onclick>` (L104-105). It is not focusable and does not respond to the keyboard, and it has no `aria-expanded`. Fix: use a `<button>`.
- `asset('images\mfbm.png')` (L6) uses a backslash. It works on Windows dev but is fragile; use a forward slash.
- 18 inline SVG paths of 1–2 KB each make the sidebar about 25 KB of markup per page. Use a sprite or icon component instead.

### 2.3 Responsiveness

- **64 `@media` blocks** with ad-hoc breakpoints: 1100, 1050, 1000, 900, 768, 700, 650, 640, 600, 520, 480, 420 and **150px**. The 150px one (`app.css:928`) is a typo and its stats-grid single-column rule never fires.
- The sidebar becomes off-canvas at ≤900px (`app.css:853-880`) with an overlay. That works, but the off-canvas sidebar stays in the tab order and there is no Esc to close.
- `.stats-grid` is fixed at 6 columns (`app.css:312-317`). The admin and Sector Head dashboards have **7 tiles**, so the 7th wraps alone. The Division Head second row has 3 tiles and 3 empty slots.
- `.panel { min-height: 230px }` (`app.css:381-388`) forces tall empty panels for short lists and empty states.
- The Kanban board (`.mytasks-board`, `app.css:10215`) uses horizontal scroll for 5 columns on mobile, which is acceptable. The liaison page is the only page designed mobile-first (max-width 760px). That is correct, because it is used on a phone at another office.

### 2.4 Dark mode

None: there is no `prefers-color-scheme` and no `[data-theme]`. That is acceptable for now, but with 553 literals it is not achievable until the tokens are consolidated.

---

## 3. Per-screen findings

### 3.0 Views with no topbar title or description

These views have no `@section('page-title')`, so the topbar shows "Dashboard / Welcome to BROMS":

`activities/index`, `activities/show`, `activities/create`, `activities/edit`, `calendar/index`, `fiscal-years/index`, `google-drive/index`, `notifications/index`, `workflow-templates/index` (also have no `title`), `fund-sources/index`, `organizational-management/index`, `outputs/index`, `programs/index`, `roles/index`, `users/index` (have `title` only).

### 3.1 Dashboards

Dispatch (`app/Http/Controllers/DashboardController.php:16-40`):

| Role | View |
|---|---|
| Division Head | `dashboards/division-chief` |
| Sector Head | `dashboards/sector-head` |
| Staff + Reviewer | `dashboards/reviewer` |
| Staff | `dashboards/staff` |
| everyone else | `dashboard.blade.php` (office-wide admin overview) |

**There is no Supervisor (Section Head) branch.** A Supervisor without the Staff+Reviewer combination lands on the office-wide admin overview. `dashboards/management.blade.php` and `components/dashboard.blade.php` are 0-byte files.

#### Common to all five dashboards

- A gradient `welcome-banner` (`app.css:272`, `linear-gradient(115deg, green-900, green-700)`) with **"Welcome to BROMS!"** appears in `dashboard.blade.php:14-17`, `staff.blade.php:12-17`, `reviewer.blade.php:13-18`, `division-chief.blade.php:13-18` and `sector-head.blade.php:14-17`. It holds no information.
- Big-number tiles come before any actionable list: 7 (admin), 6 (staff), 6+4 (reviewer), 6+3 (division), 7 (sector). None of the tiles are links, yet `.stat-card:hover` lifts them (`app.css:327`), which is a false affordance. The numbers are wrapped in `<h3 class="stat-value">` (e.g. `staff.blade.php:28`), so headings are polluted with bare numbers.
- The icons are Unicode glyphs with no meaning (`◷` means "Pending" on one dashboard and "In Progress" on another: compare `staff.blade.php:26` and `division-chief.blade.php:52`).
- No overdue count, nothing "returned to me", no "due this week", even though these drive the daily work.

#### Admin overview (`dashboard.blade.php`)

- The "Task Overview" matrix (L150-214) shows PAP Activity × Concept Note / APF / Memo / PAR with status and current stage. **This is the best, most domain-grounded element in the app.** Keep it and promote it. Problems:
  - The status cells are plain text links with no status color.
  - A `—` dash means both "not required" and "not created" (L198).
  - The `title` attribute is the only way to see the task title.
- The PAP implementation list (L119-146) shows a percentage per PAP, but with no fiscal year, no division and no sorting.
- The "Upcoming Schedule" type pill (`Activity` or `Task`) is hidden below 520px (`app.css:~918`), so mobile loses the distinction.

#### Sector Head (`dashboards/sector-head.blade.php`)

- The page title is just "Dashboard" (L5) while the browser title says "Sector Head Dashboard".
- The PAP list has a nice clamp on progress width (L145). The admin view does not (`dashboard.blade.php:137`).
- "Current Reviews" (L317-366) prints the hard-coded "Current Stage: Your Review" (L346). Each item is a non-link `div` with a separate "View" link, which is inconsistent with the other dashboards, where the whole row is a link.
- Division Performance and Staff Workload tables are good, but the number columns are not right-aligned or tabular, and there is no sorting.
- `<x-dashboard.upcoming-activities>` empty state says "No upcoming activities **assigned to you**" (`components/dashboard/upcoming-activities.blade.php:76`). That copy is wrong for a Sector Head, who sees all activities.

#### Division Head (`dashboards/division-chief.blade.php`)

- 9 tiles in two rows. "In Progress" and "Completed" appear in row 1 and "Pending", "For Review" and "On Hold" in row 2, so the same status family is split across rows.
- "Current Reviews" badge text is `Stage {{ review_order }}`, styled `status-pending` (L135-137). It reads as a status but is a sequence number.
- 5 full-width tables follow, with no hierarchy between "needs my decision" and "FYI".

#### Staff (`dashboards/staff.blade.php`)

- 6 tiles, then three near-identical task tables: "Upcoming Deadlines" (L82-138), "My Pending Actions" (L154-210) and "My Assigned Tasks" (L216-280). The same task can appear in all three.
- The status badge logic is binary: `For Revision` gets `status-revision`, and **everything else, In Progress and Completed included, gets `status-pending`** (L116-118, L188-190).
- "My Assigned Tasks" shows status as plain text (L263) and `priority` raw (L250).
- There is no to-do, board or notes view. See §5 for the My Work spec.
- Stray duplicated comments (L77-81, L149-153) show copy-paste assembly.

#### Staff + Reviewer (`dashboards/reviewer.blade.php`)

- The page is titled "Staff & Reviewer Dashboard". The role name leaks into the UI.
- Review history badge: `Returned` gets `status-revision` and everything else gets `status-pending`, Completed included (L289-290).

### 3.2 Tasks

#### Task list (`tasks/index.blade.php`)

- The search is the only filter (L37-51). There is no status, PAP, assignee, task-type, FY or overdue filter on the office's main registry.
- **Every status renders the same color**: `.task-index-status` has a single style (`app.css:12091-12100`, 10px). In the most status-heavy table in the app, status is not visible at a glance.
- The reference is shown as `Task #{{ id }}` (L77), while My Reviews uses `TASK-0012` (`myreviews.blade.php:48`). There are two formats and no real control number.
- Delete sits in every row next to View, with a native `confirm()` (L149-158). That is a destructive action at the same visual weight as View, and there is no soft-delete or undo language.
- Progress is calculated in the view (L109-124) and **differs from task show**. The list counts routings with `Not Applicable` as done. Show counts routings only when `Completed` (`show.blade.php:30-32`). The same task can show different percentages on the two screens.
- Due date: no overdue styling, and it uses `Carbon::parse` inline (L140).

#### My Tasks (`tasks/mytasks.blade.php`)

- A Kanban board with 5 fixed columns: Pending, In Progress, For Review, "Returned Tasks" (that is, For Revision) and Completed (L53-59). Tasks that are **On Hold or Cancelled vanish**, because those statuses have no column.
- Filters (L22-41):
  - They hide cards but **do not update the column counts or the "No tasks in this stage" message** (L73-75, L165-169). With the default "Open" filter, the Completed column says "3" but shows nothing.
  - There is no "Overdue" filter, although cards already compute `data-due="past"` (L99). "Upcoming" uses `isFuture()`, so overdue tasks appear in no filter except "Open".
  - The filter buttons have no `aria-pressed`.
- Dead JS: `.mytasks-row` and `.mytasks-view-button` handlers (L189, L197-215) point at a list view that no longer exists.
- No drag and drop. Since status is workflow-governed, drag should be limited (see §5).
- The notice "You have N task(s) due within the next seven days." (L42-46) is useful copy. Make it a link that applies the filter.

#### My Reviews / "Action Center" (`tasks/myreviews.blade.php`)

- A simple table. Priority and review status are raw text (L60, L64). The count block "N Active Reviews" duplicates the table.
- "Review Task" uses `.btn-primary` in every row, so a column of identical primary buttons. A row link with a quieter action would read better.
- There is no "received on" or "days pending" column, which is the main signal for a reviewer queue (aging).

#### Task detail (`tasks/show.blade.php`, 1,440 lines)

This is the most important screen and has the most issues.

1. **The status is not shown in the header** (L45-85). The header shows only the title, PAP code and name, and buttons. The status appears only inside the "Revision" panel or on reviewer cards.
2. **Section order and numbering are wrong.** The order is 01 Task Information (L123), 02 Task Assignment (L192), Reassign (no number), **05** Attachments (L272), Forwarding (no number), "REVISION" (L434), **03** Reviewer Workflow (L504) and **04** External Routing (L694). For a staff member whose task was returned, the "Document Revision Required" panel, which is the reason they opened the page, comes 6th, after attachments.
3. **Weak error prevention in the workflow.** When the viewer is an assignee, every reviewer card gets a status `<select>` with Pending, Received, Completed, Returned and Not Applicable (L617-636). **The assignee can mark their own reviewers "Completed".** The same applies to external routing status (L773-806). Even if the backend allows it for paper-routing reasons, the UI should present it as "Record on behalf of reviewer (paper routed)" with a required reason, not as an inline select next to the reviewer's own action.
4. **Reassignment.** The block is visible to the creator and to the primary assignee (L224). Its dropdown runs `User::where(...)->get()` **in the view** (L245) and lists every user in the system, not the division or section. For staff this is a surprising and powerful control.
5. **The history modal dumps raw JSON** for non-routing log details: `json_encode($log->details)` (L971-977). It also says "Liaison / External User" when the user is null (L962).
6. Labels and controls:
   - `<label>` is used for read-only values (L159-179) instead of `<dl><dt><dd>`.
   - The reviewer and routing action selects and remarks inputs have no labels, only placeholders (L623-631, L645-656, L781-800).
   - The edit modal labels the task-type select **"Task Title"** (L1060), while Create calls the same field "Task Type" (`tasks/create.blade.php:85`).
7. Three modals (History L862, Attachment Preview L1007, Edit L1031) have no `role="dialog"`, `aria-modal` or `aria-labelledby`, and no focus trap. The close buttons are a bare `&times;` (L872-874, L1017-1019).
8. "Print QR Code" (L146, JS L1244-1310) opens a popup with just the task title and a QR. This is the natural place for a **printable Routing Slip**: control number, task type, PAP code, FY, and a route table with *Received / Released / Date-Time / Initials* columns plus the QR. That is exactly the paper artifact the office already uses.
9. The workflow progress bar is built from inline styles (L96-112) with hard-coded `#e8eee9`/`#286747`. The percentage counts "workflow items", not deliverable progress, and it does not say that.
10. "Back" uses `url()->previous()` (L80). After a POST redirect this goes back to the same page. Use a real parent route.
11. File size is always shown in KB (L311-313). A 15 MB file shows as "15,360.00 KB".

#### Create Task (`tasks/create.blade.php`)

- The form is well sectioned (Task Information, Assignment, Schedule, Workflow) and has proper `for` labels. It is good.
- "Assigned Personnel" is a native `multiple` select with the instruction "Hold Ctrl to select multiple" (L139-147). That is hostile on touch devices and for non-technical staff. Replace it with a searchable checkbox list grouped by Section.
- Start and due dates have no `min` relationship (L193-199), so error prevention is server-only.
- The workflow field is a read-only input with the placeholder "Workflow will be assigned automatically" (L221). Better: show the actual stage list preview once a task type is chosen.

#### Liaison portal (`tasks/liaison.blade.php`, public QR page)

- A standalone HTML page with a 340-line inline style that duplicates tokens. Its gradient header (L28-29) is another banner.
- **Duplicate IDs inside the `@forelse` loop**: `receiving_name` (L459-460), `photoProof` (L467), `photoPreview`, `previewImage` and `photoName` (L473-475), plus a single JS listener (L512). With 2+ destinations, the camera button and preview of destination 2 operate on destination 1, and `<label for>` targets the wrong input.
- The status select offers all 8 statuses from any state (L440-455), with no transition logic. A liaison at another office can set "Completed" or "Cancelled". The label has no `for` (L438).
- No timestamp field or confirmation step, and no explanation of what "Dispatched" versus "Received" means for the person holding the phone. This is the place for big "Mark RECEIVED" and "Mark RELEASED" stamp buttons that record name, time and an optional photo.
- The footer hard-codes "2026 ©" (L505), while the login page uses `date('Y')`.

### 3.3 PAPs

#### PAP index (`paps/index.blade.php`)

- A good filter bar with real labels (L29-68: search, FY, Division, Status).
- The table headers are capitalized in the markup (L97-103). "STATUS" is a single-style pill (`app.css:1131`).
- **No edit or delete for PAPs anywhere in the UI** (no `paps.edit` reference in any view).
- **No ₱ amounts anywhere in the app.** A revenue office's PAP registry shows no appropriation, allotment or obligation. When budget data lands, see §5 for money formatting.
- Add-PAP modal (L177-316):
  - None of the 12 labels has `for` and none of the inputs has an `id` (L199-300).
  - The placeholder `e.g. BRO-2027-001` (L200) suggests an invented code format. Confirm it against the office's actual PAP/UACS coding before teaching it in the UI.
- The success flash is injected via a string in JS (L43-46 of the script). Verify it actually renders.

#### PAP show (`paps/show.blade.php`)

- The header shows the PAP code as a plain `<p>` (L20). It should be a monospace control number next to an FY chip.
- Two summary tiles ("Total Activities" and "Total Tasks", L93-104) repeat the counts already visible in the two tables below.
- Task progress reuses `task-index-*` classes from another module (L252).

### 3.4 Activities

- **Index** (`activities/index.blade.php`):
  - **No search or filters at all.** There is no FY, PAP, status or date-range filter.
  - A single "TOTAL ACTIVITIES" tile (L29-43) duplicates the "N Records" pill 10 lines later (L54-56).
  - The status class `activity-status status-{{ strtolower(status) }}` (L179) collides with the upcoming-activities component, which uses the same `.activity-status` with `status-ongoing`/`status-upcoming`.
- **Show** (`activities/show.blade.php`): four summary tiles (L51-85), one of which is a date range. "Back" uses `url()->previous()` (L30). Location is shown only as text. That is fine; the empty-state copy "Not specified" is good.
- No title or page-title sections in any of the four activity views (§3.0).

### 3.5 Documents (`documents/index.blade.php`)

- A registry of Incoming, Outgoing and Digital records, driven by `?classification=` (L3-13). The default is "Incoming", so `/documents` with no parameter shows Incoming, but no sidebar sub-item is highlighted.
- The table columns (L99-106) are Code, Number, Subject/Filename, Type, Document Date, **Date Received** (also shown for Outgoing), Uploaded By and Action. Missing for a records section:
  - **From/To (sender or addressee office)**
  - **Received by / Released by with time**
  - Linked task, PAP and routing status
  - Action taken
- The "Upload Document" button and the per-row "Preview" are `type="submit"` with no surrounding form (L39, L146).
- Upload modal (L179-260):
  - Labels have no `for` and inputs have no `id`.
  - There are no required markers, although 5 fields are `required`.
  - The label "Document Date Released" (L225) is shown even for Incoming.
  - There is no `$errors` handling or modal reopen in this view, so a failed upload loses everything silently.
- An empty search shows the copy "No incoming documents found. You can upload a document using the button above.", which is OK.

### 3.6 Workflow templates (`workflow-templates/index.blade.php`, 1,299 lines)

- Three summary tiles (Total, Active and Inactive, L60-88) with glyph icons. The Active/Inactive split is already visible in the list.
- **A full "View Steps" modal is rendered for every template in the page** (L251-658). With N templates there are N copies of the stage editor in the DOM. Load one modal on demand.
- Stage reorder uses the arrow glyphs `↑`/`↓` with only a `title` (L337-351).
- The "Deactivate to make changes" lock (L286-291, 🔒 emoji) is good error prevention, but it does not explain the consequence: can new tasks be created with this type while it is deactivated? What happens to in-flight tasks? Better: a draft/version model with "Edit creates v2; running tasks stay on v1".
- `ⓘ` info glyph (L762), `×` close ×8. Uses the undefined `--surface`/`--text-primary` vars, so this module renders in Tailwind gray.
- **Zero `aria-*`** in the file.

### 3.7 Users (`users/index.blade.php`)

- Permission-gated buttons (`@can` at L14, 176 and 195). Good: this is one of the few places with gating.
- The filter bar (L63-104) has **no labels at all**. It uses placeholder-only search and three bare selects.
- The organizational assignment in the modal is Office → Division → "Organizational Unit" → Position (L305-357). It does not use the office's vocabulary of **Sector → Division → Section**. The org units are a free-text "Unit Type" (`organizational-management:605-607`, placeholder "e.g. Section, Unit, Team").
- The roles column lists raw role names as tags. That is fine, but there is no "acting as" or primary-role notion.

### 3.8 Organizational management (`organizational-management/index.blade.php`, 1,011 lines)

- Tabs are Offices, Divisions, Units and Positions (L86-103), built from `<button>` without `role="tab"` or `aria-selected`. The tab is persisted in `sessionStorage` (script ~L706-716), which is good, but a deep link is not possible. Use `?tab=`.
- It has no Sector level and no tree view of the hierarchy. A Sector → Division → Section outline with headcount would explain the org better than four flat tables.
- Reuses the `role-summary-card` class (L35-58). Inline `style=` in L25, 61, 74, 141, 236 and 334.
- Status changes use native `confirm()` (L171, 268, 368, 454).

### 3.9 Calendar (`calendar/index.blade.php`)

- **FullCalendar is initialized twice on the same element** (first instance L64-102, second L105-158). That means two event fetches and two render passes. Only the second honors the "Show Tasks" toggle. Delete the first block.
- No page-title or title, so the topbar says "Dashboard".
- The eyebrow "PROGRAM IMPLEMENTATION" (L11) is decorative.
- Events have only two colors (activity versus task). There is no status color, no "mine only" filter, no division filter and no FY bounds.
- Load failure uses `alert()` (L83, L128).
- Loads FullCalendar from jsDelivr at runtime (L55, L61). This needs internet on an office LAN. Consider vendoring it.

### 3.10 Notifications (`notifications/index.blade.php`)

- No page-title. The "Dashboard / Notifications" breadcrumb is static text (L9-11).
- Two summary tiles (Total and Unread, L29-39). "Total notifications" is not a useful number.
- **The raw machine type is printed**: `{{ $data['type'] ?? 'General' }}`, which shows `task_returned` (L94).
- "View Task" links directly to `$data['url']` (L98-101). The topbar dropdown goes through `notifications.open`, which presumably marks the notification read, so the two paths behave differently.
- No grouping by day and no filter (unread, returned, assigned).

### 3.11 Reports (`reports/index.blade.php`, `reports/generate.blade.php`)

- **All five "Generate Report" buttons are inert** `<button type="button">` with no link or handler (`index:23-57`). Reports is also missing from the sidebar.
- "Budget Utilization Report" promises "allocations, obligations, expenditures, and balances" (L54), but no budget data exists in the UI.
- `generate.blade.php` renders only `pap-accomplishment` (L62-96). Other types show parameters and an empty "Report Preview". There is no export (PDF or XLSX) and no print layout. Government reports need a header block (agency, report title, FY, as-of date, prepared/reviewed/approved signatories).

### 3.12 Login (`auth/login.blade.php`)

- Uses a letter "B" tile as the logo (L346, L376), although `public/images/mfbm.png` exists and the sidebar uses it.
- Marketing copy: "INTEGRATED OFFICE MANAGEMENT / Everything in one place. One office. One system." (L354-358). Also "Welcome back" (L383) and the button text "Sign In to BROMS" (L443).
- No "Forgot password" or help contact. Since Google sign-in exists (L450-457), clarify which account to use (for example, "Use your @… government Google Workspace account").
- The password toggle button text SHOW/HIDE (L425-431) has no `aria-pressed` or `aria-controls`.
- The Google logo is hot-linked from gstatic (L452).
- Good: labels with `for`, `autocomplete="username"` and `current-password`, a single error line.

### 3.13 Other admin screens (skimmed)

`fiscal-years`, `fund-sources`, `programs`, `outputs`, `task-types` and `roles` all follow the same pattern: header, 3–4 summary tiles, filter, table and modal, each with its own prefixed CSS (fy-, fs-, program-, program-output-, task-type-). `fund-sources` and `programs` use Font Awesome. `fiscal-years` uses 📅 emoji. They are consistent in shape and inconsistent in implementation. These should be the first adopters of shared components.

---

## 4. "Slop" patterns present right now

1. **Gradient welcome banner with "Welcome to BROMS!"** on 5 dashboards (`app.css:272`). The liaison and login pages have their own gradient hero panels too.
2. **Big-number tile rows on almost every screen**: dashboards (6–10 tiles), Users (3), Org (4), Workflow (3), Notifications (2), Activities (1 tile that repeats a pill), Activity show (4), PAP show (2), Task show (1). 14 separate CSS implementations. They hover-lift without being clickable.
3. **Decorative pseudo-icons**: Unicode geometric shapes inside rounded green squares (`.stat-icon`, `app.css:~262`), plus a 📅 and a 🔒 emoji. They carry no meaning, and the same glyph means different things on different pages.
4. **Identical rounded white cards everywhere**: `.panel` (11px radius, 1px border) and its twelve clones. There is no visual distinction between "needs your action", "reference info" and "history".
5. **Vague, cheerful or marketing copy**:
   - "Welcome to BROMS!"
   - "Here is your personal work overview."
   - "Everything in one place. One office. One system."
   - "Successfully completed" (`dashboard.blade.php:76`)
   - "Sign In to BROMS"
   - layout default "Welcome to BROMS"
   - "BROMS User"
6. **Doubled headings** on every page (topbar title plus an in-page h1/h2 with the same words), followed by a descriptive `<p>` that restates the title ("Task List / View and monitor all tasks recorded in BROMS").
7. **Eyebrow labels in tracked caps** ("BANGSAMORO REVENUE OFFICE", "PROGRAM IMPLEMENTATION", "INTEGRATED OFFICE MANAGEMENT").
8. **A percentage ring** for "Overall Implementation" (`dashboard.blade.php:106-110`): one big number with no denominator or period.
9. **Missing domain texture** where it matters: no control numbers in monospace, no Received/Released stamps, no ₱, no FY chip, no routing slip. The Task Overview matrix (Concept Note / APF / Memo / PAR) is the only element that feels like this office. Build outward from it.

---

## 5. Prioritized improvements

Legend: **P1** = broken, misleading or very cheap, do first. **P2** = system consistency and the main UX gains. **P3** = polish and the "grounded" layer.

### P1

1. **Remove the global `errors.css` include.** Delete `components/sidebar.blade.php:1`. `errors/layout.blade.php:10` already loads it for error pages.
2. **Remove the dead `dashboard.css` links** at `dashboard.blade.php:9` and `dashboards/sector-head.blade.php:9`.
3. **Fix page titles.**
   - In `layouts/app.blade.php`, change the defaults at L7, L38 and L42 to neutral values (`'BROMS'`, empty) and render the subheading only `@hasSection('page-description')`.
   - Add `title`, `page-title` and `page-description` to the 15 views in §3.0.
   - Make the topbar heading an `<h1>`, and change the in-page duplicates (`tasks/index:14`, `mytasks:14`, `paps/index:14`, `documents:26`, `notifications:13`, `calendar:12`, `activities/index:12`, `users:9`, `organizational-management:12`, `workflow-templates:14`) to section headings or remove them.
4. **Calendar double init.** Delete `calendar/index.blade.php:64-102`. Replace `alert()` with an inline error row.
5. **Liaison duplicate IDs.** In `tasks/liaison.blade.php:459-475`, suffix the IDs with `{{ $routing->id }}` (`photoProof-{{ $routing->id }}` etc.), give each label a `for`, and change the JS at L512 to delegate over `.camera-file-input`. Restrict the status options to valid next states (or to "Received" and "Released" only for liaisons).
6. **Sidebar gating and active state** in `components/sidebar.blade.php`.
   - Wrap the Administration and System sections (L140-224) and PAP create entry points in `@can(...)`, using the permission names already used in `users/index`, `roles/index`, `workflow-templates/index` and others.
   - Change `routeIs('tasks.*')` at L42 to `routeIs('tasks.index','tasks.create','tasks.show') && !routeIs('tasks.my','tasks.my-reviews')`, or simply `routeIs('tasks.index','tasks.create')`.
   - Rename "Action Center" to "For My Review" consistently: nav L57, `myreviews.blade.php:4-5, 14`.
   - Add Reports and Notifications links.
   - Wrap the Calendar icon at L74 in `.nav-icon`.
   - Change the `nav-parent` div at L104 into a `<button aria-expanded>`.

   Proposed visibility:

   | Nav | Admin | Sector Head | Division Head | Supervisor | Staff |
   |---|---|---|---|---|---|
   | Dashboard / My Work | ✓ | ✓ | ✓ | ✓ | ✓ |
   | PAPs, Activities | ✓ | ✓ | ✓ (own div) | ✓ (own div) | ✓ (read, own) |
   | Tasks (registry) | ✓ | ✓ | ✓ | ✓ | — |
   | My Tasks | ✓ | ✓ | ✓ | ✓ | ✓ |
   | For My Review | if reviewer | ✓ | ✓ | ✓ | if reviewer |
   | Calendar, Documents, Notifications | ✓ | ✓ | ✓ | ✓ | ✓ |
   | Reports | ✓ | ✓ | ✓ | ✓ | — |
   | Fiscal Years, Org, Users, Roles, Workflow, Fund Sources, Programs, Task Types | ✓ | — | — | — | — |

7. **Overdue and aging signal**, everywhere a due date appears.
   - Add an `isOverdue` accessor (backend) or a Blade helper, and a `<x-due-date :date :status>` component that renders "Overdue · 3 days" in danger color, "Due today" in warning and the plain date otherwise.
   - Apply it in `tasks/index:140`, `mytasks:109`, `staff:124,196,265`, `reviewer:152,230`, `division-chief:311` and `myreviews:68`.
   - Add an "Overdue" filter to `mytasks.blade.php:22-41`; `data-due="past"` already exists.
8. **One status badge.** Create `resources/views/components/status-badge.blade.php` with a single status→token map:
   - Pending: neutral
   - Received / In Progress: info
   - For Review: gold
   - For Revision / Returned: danger-soft
   - Completed: success
   - On Hold: neutral-dashed
   - Cancelled / Not Applicable: muted, struck

   Replace it in:
   - `tasks/index:102-104`
   - `staff:116-120, 188-192, 263`
   - `reviewer:145, 289-292`
   - `division-chief:135` (change "Stage N" to a plain "Sequence N" text, not a badge)
   - `myreviews:64`
   - `paps/index:145`
   - `activities/index:179`
   - `tasks/show:590, 730`
   - `liaison:429`
9. **Task detail priorities** (`tasks/show.blade.php`).
   - Add the status badge and the task reference to the header (L53-59).
   - When `For Revision` and the viewer is the assignee, move the Revision panel (L416-496) directly under the header.
   - Drop the section numbers or renumber them 01–06 in order.
   - Render the history `details` (L971-977) as key/value lines using a label map.
   - Hide the assignee review-status select (L617-636) and the routing select (L773-806) behind an explicit "Record paper routing on behalf of…" disclosure with a required reason, or remove them if the backend agents remove that capability.
   - Scope the reassign list (L245) to the same Section/Division, and move the query out of the view.
   - Rename the edit label at L1060 to "Task Type".
10. **Unify task progress math.** The list (`tasks/index:109-124`), show (`show:22-38`) and mytasks (`mytasks:82-97`) disagree on routings with "Not Applicable". Compute it once, in the model, and pass it down.
11. **Focus and contrast.**
    - Add a global `:where(a, button, input, select, textarea, [tabindex]):focus-visible { outline: 2px solid var(--green-700); outline-offset: 2px; }` near `app.css:57`.
    - Audit the 30 `outline: none` (e.g. `app.css:820, 1018, 1297, 1702, 2062`).
    - Darken `--muted` from `#829087` (≈3.3:1 on white, fails AA) to about `#5c6b62` (≈5.6:1 on white, ≈5.2:1 on `--bg`).
    - Raise the 9px and 10px sizes to at least 11px for labels and 12px for data.
12. **Inert or broken controls.**
    - Reports buttons (`reports/index:23-57`): turn them into `<a href="{{ route('reports.generate', '…') }}">` or hide the ones that aren't implemented.
    - Documents: `type="submit"` becomes `type="button"` (L39, L146).
    - Add `for`/`id` to the document modal (L201-240) and the PAP modal (`paps/index:199-300`).
    - Add `$errors` display and modal reopen to `documents/index`.

### P2

13. **Token layer.** Extend `:root` (`app.css:9-32`) with:
    - semantic status pairs: `--success/--success-soft`, `--warning/…`, `--danger/…`, `--info/…`
    - `--surface`, `--surface-soft`, `--border-strong`
    - a 6-step type scale (12/13/14/16/20/24)
    - a 4-step radius scale (4/6/8/12)
    - two shadows

    Define the 7 currently undefined vars as aliases (or replace them). Replace the literal repeats: `#153b2a` ×27, `#286747` ×22, `#1c5038` ×9, `#fff`/`#ffffff` ×135, the Tailwind grays ×57, the 6 reds and the ~190 pale tints. Delete the `--pap-*` set (`app.css:7922-7928`).
14. **Shared Blade components**, introduced and then adopted module by module:
    - `<x-page-header>` (title, meta line, actions slot, optional breadcrumbs)
    - `<x-panel>` with a `tone` prop (action / reference / history) so "needs you" panels look different
    - `<x-data-table>` (sticky header, numeric-column right-align plus `tabular-nums`, empty-row slot)
    - `<x-empty-state>`
    - `<x-modal>` (on `<dialog>`, with `aria-labelledby`, Esc and a focus trap)
    - `<x-status-badge>`, `<x-due-date>`, `<x-control-no>` (monospace), `<x-money>` (see P3)
    - `<x-icon>`

    Collapse the 14 summary-card variants and the 67 button names into `.btn` plus `--primary`, `--secondary`, `--danger`, `--ghost` and `--sm`.
15. **Dashboards without slop** (all five files).
    - Delete the welcome banners.
    - Replace the tile rows with **one "attention line"** per role: a sentence of linked counts, e.g. "**2 returned to you** · 3 due this week · **1 overdue** · 4 awaiting your review". Each count links to a filtered list.
    - Keep at most 3–4 KPI figures only on the Sector and Division views, inline in a header strip rather than big boxes.
    - Lead with the actionable list for the role:
      - Staff: My Work (§5 below)
      - Supervisor: section queue + review queue + workload
      - Division Head: approvals waiting + division PAP progress table + overdue by section
      - Sector Head: per-division progress + items awaiting Sector Head approval + external routings outstanding
      - Admin: system health (users without roles, PAPs without focal person, inactive workflows in use)
    - Promote the Concept Note / APF / Memo / PAR matrix (`dashboard.blade.php:150-214`) to the Division and Sector views with status badges and "not required" versus "not started" states.
    - Add a Supervisor branch in `DashboardController@index` (backend agents) and a `dashboards/supervisor.blade.php`.
16. **Topbar.**
    - Replace "BROMS User" (`layouts/app.blade.php:153`) with the primary role and Section/Division.
    - Add a fiscal-year chip ("FY 2026") and a breadcrumb slot.
    - Change logout to a text button or a labelled menu item.
    - Add `aria-expanded` and Esc handling to the notification toggle (L67, L190-204).
    - Move the notification queries into a View Composer.
17. **One icon system.** Pick a single SVG set (for example Lucide or Material Symbols Outlined, the latter already matching the sidebar paths) served as a sprite via `<x-icon name>`, with `currentColor` (drop `fill="#e3e3e3"`). Remove the Font Awesome CDN (`layouts/app.blade.php:12`) after migrating `fund-sources` and `programs`. Remove all Unicode-glyph icons and the emoji. Fix `<icon name="map-pin" />` (`components/dashboard/upcoming-activities.blade.php:48`).
18. **Consolidate the personal work surfaces.** Staff currently has three overlapping lists on the dashboard plus My Tasks plus My Reviews. Fold them into **My Work** (below), with My Tasks becoming its "Board" tab.
19. **Tasks registry filters** (`tasks/index:37-51`): status, task type (Memo / APF / PAR / Concept Note), PAP, assignee, division/section, FY, overdue toggle. Use the column order Ref (mono) · Type · Title · PAP code · Assignee · Current stage/holder · Due · Status. Move Delete into a row overflow menu or onto the detail page.
20. **Activities filters** (`activities/index`): FY, PAP, status, date range. Remove the lone tile (L29-43).
21. **Documents as a real records log.** Add From/To office, Received by/at, Released by/at, linked task, and an "Action taken / Remarks" column. Label each date by direction (Incoming: Date Received. Outgoing: Date Released). Show the document number as `<x-control-no>`.
22. **Workflow templates.** Render one stage editor modal on demand instead of N (`workflow-templates/index:251-658`). Replace the ↑↓ glyphs with labelled buttons or drag handles. Explain the lock consequences (L286-291).
23. **Org vocabulary.** Present the hierarchy as Sector → Division → Section in `organizational-management` (tabs at L86-103, plus an outline view) and in the user modal (`users/index:305-357`, cascading selects). Coordinate with the backend agents, since they are editing models now. Add ARIA tab roles and a `?tab=` deep link.
24. **Forms.**
    - Replace the Ctrl multi-select at `tasks/create:139-147` and `show:1163` with a searchable checkbox list grouped by section.
    - Add `min` on the due date bound to the start date.
    - Add labels to the users filters (`users/index:66-96`) and the org filter (`organizational-management:66-77`); visually hidden labels are acceptable.
25. **Extract inline CSS.**
    - Move `auth/login.blade.php:9-337` to `public/css/auth.css` and `tasks/liaison.blade.php:9-349` to `public/css/liaison.css`, both consuming the shared tokens.
    - Move `tasks/show:96-112` into classes.
    - Delete orphaned `public/css/pap-management.css` and the duplicate org block at `app.css:2822+`.
    - Fix `@media (max-width:150px)` (`app.css:928`) to a real breakpoint.
    - Remove the hover-lift from non-link cards (`app.css:327`).
26. **Login copy and brand.**
    - Use `images/mfbm.png` instead of the "B" tile (L346, L376).
    - Replace the hero copy with factual identity: "Bangsamoro Revenue Office · Ministry of Finance, and Budget and Management — BARMM", then "Internal monitoring system for PAPs, tasks and document routing". Verify the exact ministry name with the client.
    - Change the button to "Sign in".
    - Add a help line such as "Account issues: ICT Unit, local ____".
27. **Notifications.** Map `type` to human labels (L94), route "View Task" through `notifications.open` (L98), group items by Today, Yesterday and Earlier, and drop the "Total" tile.
28. **Font.**
    - Either self-host the font you declare, or declare what you ship. Suggested: Public Sans or IBM Plex Sans for UI, plus IBM Plex Mono (or JetBrains Mono) for control numbers. Both are open and government-appropriate.
    - Load the font via `@font-face` from `public/fonts`, because LAN use may block CDNs.
    - Set `font-variant-numeric: tabular-nums` on tables, dates, amounts and counters.

### P3 — the grounded layer

29. **Control numbers everywhere.** Give tasks a real reference (e.g. `BRO-APF-2026-017` following the type code, as in the mockup) and render it with `<x-control-no>` (monospace, slightly letterspaced, copy-on-click). Use one format across `tasks/index:77`, `myreviews:48`, task show, documents and notifications.
30. **Received / Released stamps.** In reviewer cards (`show:596-607`), routing cards (`show:743-764`) and the liaison page, render receipt events as stamp chips: a double-ruled border, uppercase "RECEIVED", the date and time in tabular figures, and the receiver's initials. Keep them flat (no rotation or texture), sized like a badge. They should read as an official mark, not a skeuomorphic gimmick.
31. **Printable routing slip** (A5). Replace `printTaskQr()` (`show:1244-1310`) with a print view, ideally `tasks/{task}/routing-slip` with `@media print`. It should include:
    - the agency header, control number, task type, subject, PAP code and FY
    - a route table: seq · office/person · action required · received (date/time/initials) · released (date/time/initials) · remarks
    - the QR to the liaison page.
32. **Money formatting** (when budget fields land). Add an `<x-money :amount>` component that renders `₱ 1,234,567.89`:
    - right-aligned, `tabular-nums`, always 2 decimals
    - negatives in parentheses
    - zero as "–", never blank

    Use it in PAP index and show, reports and the Sector dashboard. Column headers should name the stage of funds explicitly (Appropriation, Allotment, Obligation, Disbursement, Balance).
33. **Fiscal-year context.** A topbar FY selector that scopes PAPs, activities, reports and dashboards, persisted per user. Show "FY 2026" chips next to PAP codes.
34. **Dark mode**, once P2 tokens exist. Mirror the mockup's `[data-theme="dark"]` override (`reference-mockup.html:466+`) and honor `prefers-color-scheme`.
35. **Calendar.** Color by status, add a "Mine / My section / All" filter and a list view on mobile, and vendor FullCalendar (`calendar/index:55,61`).
36. **Task history.** Render it as a vertical timeline with actor, verb, object and a time column (tabular), not a modal of `<p>` tags (`show:862-1004`). Consider showing it inline at the bottom of the page.

### Staff "My Work" workspace (spec only, do not build here)

#### Where it goes

`resources/views/dashboards/staff.blade.php` becomes the My Work page. The Staff+Reviewer `dashboards/reviewer.blade.php` gets the same page plus a "For my review" lane. Optionally expose it at `/my-work` so non-staff roles can use it too.

The page layout:

- **Header line** (no banner): "My Work — Farhan M. Ali · Revenue Operations Section · FY 2026".
- **Attention strip**: "**2 returned to you** · **1 overdue** · 3 due this week". Each count is a filter link.
- **"Returned to me" block**, pinned on top when non-empty. It is fed from `For Revision` tasks with the returning reviewer's remarks, as already queried in `mytasks.blade.php:134-154`. These are the most urgent items, so they get their own panel tone.
- A **segmented control** with three views, `[ To-do | Board | Notes ]`, implemented as `role="tablist"`. The selection is remembered in `localStorage` (a per-viewer convenience) or in the user settings column.

#### The three views

- **To-do (list):** two groups.
  - (a) **Official tasks** assigned to me, sorted overdue → due today → due soon → no date. Each row shows the type code (MEMO / APF / PAR / CN), control number, title, PAP code, due-date component and status badge, and links to the task.
  - (b) **Personal to-dos**: checkbox rows with inline add ("Add a to-do… ⏎"), an optional due date, and an optional link to an official task ("for BRO-APF-2026-017"). Completed items collapse under "Done today (n)".
- **Board (Kanban):** columns To do · Doing · Done. Personal to-dos are draggable between columns.
  - Official tasks appear as cards in a read-only swimlane above the board, grouped Pending / In Progress / For Review / For Revision / On Hold, because workflow status must not be changed by dragging.
  - The only drag-enabled official transition is Pending → In Progress, which calls the existing `tasks.start` route with a confirm.
  - This replaces the current `tasks/mytasks.blade.php` board, fixes its missing On Hold column (L53-59) and its stale counts (L73-75).
  - Keyboard alternative: each card has a "Move to…" menu.
- **Notes (sticky notes):** a grid of short notes, up to 500 characters, in 4 muted paper tints mapped to tokens (manila, green, blue, rose). Each note has a pin toggle, an optional link to a task or activity, and an "updated 2h ago" stamp. Keep the notes flat with no rotation or handwriting fonts. The "sticky" quality comes from the tint and the pin, not from a skeuomorphic style.

#### Backend it needs (for the backend agents to build)

- **Migration** `create_personal_todos_table`:
  - `id`
  - `user_id` (FK users, cascade on delete)
  - `kind` enum(`todo`, `note`), default `todo`
  - `title` string(200), nullable for notes
  - `body` text, nullable (notes up to 500 characters, validated)
  - `board_column` enum(`todo`, `doing`, `done`), default `todo`
  - `position` unsigned int, for ordering within a column or grid
  - `color` enum(`manila`, `green`, `blue`, `rose`), nullable (notes)
  - `is_pinned` bool, default false
  - `due_date` date, nullable
  - `task_id` (FK tasks, nullable, null on delete)
  - `pap_activity_id` (FK, nullable, null on delete)
  - `completed_at` timestamp, nullable
  - timestamps and `softDeletes`
  - Indexes: `(user_id, kind, board_column, position)` and `(user_id, due_date)`
- **Model** `App\Models\PersonalTodo`: `belongsTo(User)`, `belongsTo(Task)` and `belongsTo(PapActivity)`; casts for dates and bool; scopes `todos()`, `notes()`, `open()` and `forUser($id)`. Add `User::personalTodos()` hasMany.
- **Policy** `PersonalTodoPolicy`: owner only for view, update and delete. Supervisors do not see personal items, which are private by design. Say so in the UI ("Only you can see these").
- **Controller** `PersonalTodoController` (JSON for in-place updates, redirect fallback for no-JS):
  - `index`, which returns the user's todos and notes
  - `store`
  - `update` (title, body, due, color, pin, board_column)
  - `toggle`, which sets or clears `completed_at` and moves to or from `done`
  - `reorder`, which takes `[{id, board_column, position}]` in a single transaction
  - `destroy` (soft delete, with an "Undo" toast that calls `restore`)
- **Routes** (auth group):

  ```
  Route::prefix('my-work')->name('my-work.')->group(function () {
      Route::get('/', [MyWorkController::class, 'index'])->name('index');
      Route::post('/items', [PersonalTodoController::class, 'store'])->name('items.store');
      Route::patch('/items/{todo}', [PersonalTodoController::class, 'update'])->name('items.update');
      Route::patch('/items/{todo}/toggle', [PersonalTodoController::class, 'toggle'])->name('items.toggle');
      Route::patch('/items/reorder', [PersonalTodoController::class, 'reorder'])->name('items.reorder');
      Route::delete('/items/{todo}', [PersonalTodoController::class, 'destroy'])->name('items.destroy');
      Route::post('/items/{todo}/restore', [PersonalTodoController::class, 'restore'])->name('items.restore');
  });
  ```

  Register `reorder` before `{todo}` routes, or constrain `{todo}` to be numeric.
- **Data for the official-task half**: reuse the queries behind `DashboardController@staffDashboard` (L~400-487) and `TaskController@myTasks`, but compute `is_overdue`, `days_overdue` and a single `progress` in the model.
- **Front end**: plain JS with `fetch` and the CSRF header (the layout already exposes `meta[name=csrf-token]`, `layouts/app.blade.php:9`). For drag, use SortableJS (vendored) with a keyboard fallback. No framework is required.

---

## 6. What to screenshot when the app runs

Capture each at 1366×768 (a typical office laptop) and 390px wide (a phone). For the liaison page, phone width only.

#### All roles

- Topbar plus sidebar on Dashboard, Calendar, Activities and Notifications. Confirm the "Dashboard / Welcome to BROMS" mis-title, the mis-aligned Calendar nav icon and the double active state on My Tasks.
- Body font: on Windows, check DevTools → Computed → font-family on `body`. Expect `Inter, sans-serif` (from errors.css), rendering as Arial.
- Keyboard pass: Tab from the page top. Is focus visible on nav links, buttons and the Document expander? Can you open the notifications dropdown and close it with Esc?

#### System Administrator

- `dashboard.blade.php`: 7th stat tile wrapping alone; percentage ring; Task Overview matrix (check status-cell readability).
- Workflow Templates: open View Steps (it may be slow with many templates); check the gray-vs-green palette drift.
- Users: filter bar without labels; user modal with the Office/Division/Unit vocabulary.
- Organizational Management: tabs; the tab after saving a record.
- Reports: click "Generate Report". Expect nothing to happen.

#### Sector Head

- Dashboard: banner, 7 tiles, Division Performance number alignment, Current Reviews "View" links, upcoming-activities empty copy ("assigned to you").
- Network tab: 404 for `/css/dashboard.css`.

#### Division Head

- Dashboard: two tile rows (3 empty slots), "Stage N" badges, five stacked tables (scroll length).

#### Supervisor (Section Head)

- Which dashboard do they land on? Expect the office-wide admin overview. Confirm.
- Sidebar shows admin links. Click User Management and record whether the controller blocks it (403) or lets it through.

#### Staff

- Dashboard: three duplicate tables; In Progress and Completed tasks shown with the "pending" badge color.
- My Tasks:
  - Default "Open" filter. Check whether the Completed column count disagrees with the visible cards.
  - Click "Due today" when there are none; empty columns don't say so.
  - An On Hold task disappears.
  - An overdue task: is there any visual marker?
- Task show as **assignee while Pending**: what is hidden; Start Task flow.
- Task show as **assignee while For Revision**: how far down the Revision panel sits; whether the assignee review-status selects are visible on reviewer cards.
- Task show → History modal: raw JSON in details.
- Task show → Reassign dropdown length (all users).
- Documents → Upload with a missing required field: is the error shown, and is the input kept?

#### Staff + Reviewer

- "Action Center" vs "My Reviews" vs "Review Queue" naming on one screen.
- Reviewer action form on task show: unlabeled select and remarks.

#### Liaison (public QR page, phone)

- A task with **2+ external routings**: tap "Take Photo" on the second destination and check whether the preview appears under the first.
- Status select offers Completed and Cancelled to an external user.

#### Login

- "B" tile vs the real logo; hero copy; behavior at 390px; SHOW/HIDE toggle with a screen reader.

#### Print

- Task show → Print QR Code (A5). Compare against a routing-slip expectation.
