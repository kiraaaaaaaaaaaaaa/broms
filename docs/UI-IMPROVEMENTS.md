# BROMS UI Improvements: Findings from the Running System

**Date:** 2026-11-17
**Build inspected:** Docker (`bro360-app` at http://127.0.0.1:8003) against the host MySQL `bro360_db`, with seeded demo data.
**Method:** Signed in as each demo role (Staff, Supervisor, Division Head, Sector Head, System Administrator) at 1440×900.
- Captured screenshots of the dashboard and key screens.
- Fetched every sidebar link with each role's session to record the HTTP status and page title.
- Read the browser console.

This document confirms or corrects the code-level audit in [UI-AUDIT-STATIC.md](UI-AUDIT-STATIC.md), which has file:line detail and the full P1–P3 list, and adds what only shows up at runtime. The analysis of the whole system is in [SYSTEM-ANALYSIS.md](SYSTEM-ANALYSIS.md).

---

## 1. What a person sees, role by role

| Role | Lands on | What works | What's wrong on screen |
|---|---|---|---|
| **Staff** (Jamal Usman) | "Staff Dashboard" | My Tasks is already a 4-column board (Pending, In Progress, For Review, Returned) with priority chips, due dates and progress bars. This is the best screen in the app. | The gradient "Welcome to BROMS!" banner takes up the first screen. There are 6 stat tiles you can't click. The Upcoming Deadlines table scrolls sideways at desktop width. **8 admin links in the sidebar all return 403.** |
| **Supervisor** (Norhaya Ibrahim) | the generic office dashboard | – | **No Supervisor dashboard exists.** The Supervisor sees office-wide totals: all 5 PAPs, all 8 tasks, and "Pending Reviews 14", which counts reviews across the whole office rather than their section. The 7th tile wraps alone onto a second row. |
| **Division Head** (Faisal Abas) | "Division Head Dashboard" | Division scoping works: 2 PAPs and 4 tasks. The PAP Implementation table and Division Task Monitoring are useful. | **The numbers contradict each other.** The "For Review" tile says 1, but the "Current Reviews" panel right below it says "There are no tasks currently undergoing review." Status is plain text in the monitoring table but a pill everywhere else. PAP codes wrap across three lines ("PAP-/2026-/002"). |
| **Sector Head** (Amina Salik) | the browser tab says "Sector Head Dashboard", but the topbar says "Dashboard" | – | It looks almost the same as the Supervisor's generic dashboard, and "Pending Reviews" shows 0 here against 14 for the Supervisor. **The Upcoming Activities panel has its own scroll area,** so scrolling the page with the mouse over it scrolls the panel instead. Nothing gives a sector-level view: no per-division comparison and no approvals queue. |
| **System Admin** | the generic dashboard | Workflow Templates and User Management render cleanly and are the most finished admin screens. | **The topbar says "Dashboard / Welcome to BROMS" on Workflow Templates, User Management and Calendar.** In the Users table, the Actions column is clipped ("Deact…"). The role label under every user's name is hard-coded "BROMS User". |

### Probe: sidebar links by role (Staff session)

| Result | Links |
|---|---|
| 200 | Dashboard, PAP Management, Activities, Tasks, My Tasks, Action Center, Calendar, Documents (Incoming, Outgoing, Digital) |
| **403** | Fiscal Year Management, Organizational Management, Workflow Templates, User Management, Role Management, Fund Source Management, Program Management, Task Types |

The access control added in this round works on the server. The sidebar just doesn't reflect it yet.

**Wrong page titles found by the probe:**
- `/activities` → `<title>Dashboard</title>`
- `/calendar` → `<title>Dashboard</title>`
- "Action Center" opens a page titled "My Reviews", one more name for the same screen.

### Console
- **404s:** two dashboards link `css/dashboard.css`, which doesn't exist.
- **Calendar** renders correctly. The FullCalendar instance is created twice (see static audit §3.9). It isn't visible, but events are fetched twice.
- **Stylesheets:** `errors.css` loads on every page through the sidebar component.

### Task detail (`/tasks/1`, a completed task, viewed as Staff)
- The header has no status. The task is 100% complete, but you only learn that from a progress bar.
- **Sections are out of order:** 01 Information, 02 Assignment, 05 Attachments, then a "Document Forwarding" panel, then 03 Reviewer Workflow.
- **Controls still show on a finished task.** The "Upload Attachment" form and "Reassign Task" still appear on a completed task, for a Staff user.
- **History is split** across two separate sections at the bottom (Task History and Task Activity History).

---

## 2. Where it reads as generic, and the BRO-specific fix

| Generic pattern on screen now | Replace with |
|---|---|
| A green gradient "Welcome to BROMS!" banner on all 5 dashboards | A one-line context strip: **"FY 2026 · Revenue Operations Division · Section A · Tuesday, 17 Nov"** plus the one thing needing action ("2 tasks returned to you"). |
| 6–10 identical white stat tiles with an icon chip, not clickable | **Four or fewer numbers per role, each a link to a filtered list.** Show state with a pill or stripe, not just a figure. The Division Head should see "1 for review →", not "For Review 1" next to an empty panel. |
| A big-number tile for every status | Draw status as one **segmented bar** (Pending, In Progress, For Review, For Revision, Done) with counts. One glance instead of six tiles. |
| A "Concept Note / APF / Memo / PAR" matrix hidden low on the generic dashboard | **Promote it.** It's the most office-specific thing in the app. Make it the main panel for Division Head and Sector Head, as a document-readiness grid per activity. |
| Tasks known only by title | Show a **control number on every task and document** (`TSK-2026-0042`, `I-2026-11-0007`) in a monospace face, everywhere they appear. |
| Status as plain text in some tables and pills in others | **One `<x-status>` component** used everywhere, with the same colour and wording. |
| Every role sees the same links | **A role-aware sidebar.** Staff see about 9 items, not 18. |
| "BROMS User" under every name | **Show the real role and unit:** "Supervisor · Taxpayer Services Section". |

---

## 3. Fix list, ordered by what the running app showed

### P1: wrong or misleading on screen today
1. **Role-aware sidebar.** Wrap each link in `@can` using the permissions the RoleSeeder now grants. Staff lose the 8 links that return 403. *(`components/sidebar.blade.php`)*
2. **Add a Supervisor dashboard,** scoped to the user's section: section tasks, the section review queue, team workload and overdue items. Today Supervisors see office-wide numbers. *(`DashboardController::index`, new `dashboards/supervisor.blade.php`)*
3. **Make dashboard counts agree.**
   - The Division Head's "For Review" tile and "Current Reviews" panel must use one query.
   - "Pending Reviews" must mean the same thing on every dashboard.
   - Move this into the shared `WorkflowProgressService` proposed in SYSTEM-ANALYSIS.
4. **Fix page titles.** Set the topbar title and description on Activities, Calendar, Workflow Templates, Users and the other 11 views that fall back to "Dashboard / Welcome to BROMS". Use one name for the review screen: **Action Center**.
5. **Task detail order and state.**
   - Put a status pill in the header.
   - Renumber sections in reading order.
   - Hide upload and reassign on Completed or Cancelled tasks, and hide reassign from Staff.
   - Merge the two history sections into one timeline.
6. **Remove the 404 `css/dashboard.css` links,** and stop loading `errors.css` from the sidebar.
7. **Fix nested scroll and overflow.**
   - Remove the inner scroll on the Sector Head's Upcoming Activities.
   - Keep PAP codes on one line (`white-space: nowrap`, tabular figures).
   - Stop the Users Actions column from clipping.
   - Stop the Staff Upcoming Deadlines table from scrolling sideways at 1440px.
8. **Show the real role and unit** under the user's name in the topbar.

### P2: from generic to BRO-specific
9. Replace the welcome banners with the context strip, and the stat tiles with clickable counts and segmented status bars (§2).
10. **Give each role a different dashboard layout:**
    - **Staff:** "My Work" (below).
    - **Supervisor:** a review queue first.
    - **Division Head:** the document-readiness grid and staff workload.
    - **Sector Head:** a per-division comparison and approvals.
    - **Admin:** a system console (users pending, workflows, Drive connection status, recent audit).
11. **Add shared Blade components:**
    - `<x-status>`, `<x-control-no>`, `<x-money>` (₱, tabular figures)
    - `<x-page-header>` (title, breadcrumb, primary action)
    - `<x-empty>` (states what will appear here and how to add the first item)
12. **Tidy the design system.** Adopt the token set already in `app.css:9-32`, define the 7 variables that are used but never declared, cut font sizes to one scale (no 9–10px text), pick one icon system, and give links and buttons visible focus.

### P3: what makes it feel like BRO's own system
13. **Documents:**
    - Control numbers, plus Received and Released stamps (date, time and initials) on the routing timeline.
    - A printable A5 routing slip with QR, made from the existing endroid/qr-code.
14. **Sector > Division > Section wording** everywhere ("Office" in the database is shown as "Sector").
15. **A fiscal-year selector** in the topbar, so that every list and count is clearly "FY 2026".

### Staff "My Work" workspace (requested)
This replaces the Staff dashboard body and builds on the existing My Tasks board, which already works.

- **Top strip:** "Returned to me (n)" and "Due this week (n)".
- **Three views over the same items.** The choice is remembered per user.
  - **To-do:** grouped by Today, This week, Later and No date. Personal to-dos can be ticked off. Official tasks show their workflow status and can't be "ticked done".
  - **Board:** Pending, In Progress, For Review, For Revision and Done.
    - Personal cards move freely.
    - Official tasks only make moves the workflow allows. Pending to In Progress calls the existing `tasks.start`. Dropping on For Review opens the submit dialog.
    - Any other drop snaps back with a reason.
  - **Notes:** sticky notes in four muted colours. They can be pinned and linked to a task or document, which shows as a control-number chip. Notes are labelled "Personal note, not part of the official record".
- **Quick add** works in every view: type, press Enter, and set an optional due date.
- **Backend:**
  - `personal_todos` table: `user_id`, `type` (todo/note), `body`, `due_date`, `status`, `color`, `pinned`, `position`, `task_id`, `document_id`, soft deletes.
  - `PersonalTodo` model with an owner-only policy.
  - `PersonalTodoController` (store, update, toggle, reorder, destroy, restore) under `my-work.*` routes.
  - Full spec: UI-AUDIT-STATIC.md §5.

---

## Status update (2026-11-17, second round)

All P1 items (1–8) and the Staff My Work workspace are built.

- **Checks:**
  - 12/12 feature tests pass.
  - An HTTP smoke test signed in as all 7 demo users: no sidebar or in-page link returns 403 or 500.
  - Verified in the browser on the Docker build.

| # | Item | Result |
|---|---|---|
| 1 | Role-aware sidebar | Links show only when the user passes both the module permission and the route's `can:` middleware. Staff now see 11 links instead of 18. Reference list pages (Fiscal Years, Programs, Fund Sources, Workflow Templates) are read-only for heads and supervisors. |
| 2 | Supervisor dashboard | New "Section Overview": review queue first, then team workload, overdue tasks, and open section tasks. |
| 3 | Consistent counts | `app/Services/WorkflowProgressService.php` is shared by every dashboard. Status counts link to `/tasks?status=…`. |
| 4 | Page titles | Every page sets its own title. The topbar holds the only `<h1>`. The review screen is called "Action Center" everywhere. |
| 5 | Task detail | The header shows a status pill, control number (`TSK-2026-0002`), PAP code, due date with an overdue warning, and priority. Sections are in reading order. Upload and reassign are hidden on finished tasks and limited to heads and supervisors. History is one merged timeline. |
| 6 | Stray CSS | `dashboard.css` and the `errors.css` leak are removed. CSS and JS links now carry a `?v=<mtime>` version, so browsers don't keep stale styles after a deploy. |
| 7 | Overflow and scroll | The nested scroll is gone, PAP codes no longer wrap, and the Users Actions column fits (with a two-step deactivate, no `confirm()`). |
| 8 | Real role and unit | The topbar shows e.g. "Supervisor · Assessment Section". A Sign out button with a text label replaces the bare icon. |
| – | My Work | `personal_todos` table, `PersonalTodo` model, an owner-only policy and `MyWorkController`. Three views:<br>• **To-do:** Returned to me, Today, This week, Later, No date, With reviewers.<br>• **Board:** drag or "Move to". Official tasks can only make workflow-legal moves.<br>• **Notes:** paper-style sticky notes, pinnable, linkable to a task or document.<br>Quick add in every view, and the chosen view is remembered. Staff land on it as their dashboard; every role can open it at `/my-work`. |

Still open: the P2/P3 items in §3 (context strips on the remaining dashboards, shared `<x-money>`/`<x-control-no>` components, routing slip, FY selector, Sector wording).

## Status update (2026-11-18, fourth round: UX overhaul)

The fourth round ([CHANGELOG](CHANGELOG.md), Round 4) resolved most of what was still open. The P1 items and My Work were already done in the second round (above).

- **Checks:**
  - 600/600 feature tests pass.
  - `SidebarRoleMatrixTest` checks the exact menu of each role and that every visible link opens without a 403 or 500.

| # | Item | Status |
|---|---|---|
| 1 | Role-aware sidebar | **Resolved, extended.** The menu is now one definition (`App\Support\Navigation`) with plain-language sections. Settings entries need an add/edit permission, so heads no longer see read-only reference pages. |
| 4 | Page titles | **Resolved, changed.** `<x-page-header>` now owns the page's only `<h1>`. The topbar shows a small module label on phones. "Action Center" became the **Waiting for my review** tab of My Work. |
| 5 | Task detail | **Resolved** as listed above. A review-workflow stepper and a "next step" action bar are planned (detail pages redesign, see Still open). |
| 9 | Context strip and clickable counts | **Resolved.** `<x-dashboard.context>` is on the Overview, Sector Head, Division Head, Supervisor and Reviewer dashboards. Counts are links (`<x-dashboard.count>`). The welcome banners are gone. |
| 10 | A different dashboard per role | **Resolved.** Staff land on My Work. The Supervisor dashboard starts with the review queue. The Division Head and Sector Head dashboards show the document-readiness grid. Admins get a System console (accounts, workflows, Google Drive, background jobs). The 9 copied queue lists are now one `<x-dashboard.task-queue>`. |
| 11 | Shared components | **Resolved.** The shared components are `<x-status>`, `<x-control-no>`, `<x-money>`, `<x-page-header>`, `<x-empty>`, `<x-panel>`, `<x-modal>`, `<x-pagination>`, `<x-column-toggle>`, `<x-filter-bar>`, `<x-confirm>` and `<x-icon>`. |
| 12 | Design system | **Mostly resolved.** Tokens live in `base.css`. `app.css` is split into `base.css`, `components.css` and `legacy.css`, and unused rules are pruned. Public Sans is self-hosted. Form fields have a visible focus ring. A few module rules still remove the focus outline (see [UI-AUDIT-STATIC.md](UI-AUDIT-STATIC.md), status). |
| 13 | Document control numbers, stamps, routing slip | **Resolved** in Round 3 (documents). All formats can now be set in **Settings › System mode › Numbering**. |
| 14 | Sector > Division > Section wording | **Resolved.** Org management uses Sectors, Divisions and Sections. The menu says "Offices & divisions". |
| 15 | Fiscal-year selector in the topbar | **Open.** Lists and reports filter by fiscal year on their own pages. |
| – | Navigation for non-technical users | **New.** The sidebar has sections Home, Plans & work, Records, Reports and Settings. My Tasks and Action Center are now My Work tabs, and old links forward to them. |
| – | Lists | **New.** Every list has rows per page (5 / 10 / 50), column toggles remembered per person, safe search and searchable dropdowns. |
| – | Help | **New.** The quick tour (once per account) and the User's Guide (`/help`). |
| – | Confirmation | **New.** Clear dialogs before deletes, review decisions and other hard-to-undo actions. They replace the "press twice" buttons and `confirm()`. |
| – | Installable app | **New.** PWA with install steps per device. HTTPS notes for IT are in [DOCKER.md](DOCKER.md#install-as-an-app--https). |
| – | System mode | **New.** Demo or Production mode, a setup wizard and `php artisan bro360:mode`. |
| – | Task creation | **New.** General or PAP-based task, a workflow preview, and choosing or building a workflow for a task type that has none. |

**Still open:**
- the fiscal-year selector in the topbar (#15)
- dark mode
- office calendar entries
- PAP / Activity / Task detail pages with tabs and a review stepper
- "Act as" another user, for administrators

The last four are planned for the next round.

## Status update (2026-11-19, fifth round: dark mode, calendar, detail pages, act as)

The fifth round ([CHANGELOG](CHANGELOG.md), Round 5) built the four items planned above and finished the task detail page.

**Task detail (`/tasks/{id}`), §1 findings: all resolved.**

| Finding on the running system | Status |
|---|---|
| The header has no status; completion is only visible from a progress bar | **Resolved.** The summary shows the control number (with Copy), a status pill, priority, due date (red when overdue), a General / PAP tag, the assignees and progress. |
| Sections are out of order (01, 02, 05, forwarding panel, 03) | **Resolved.** The page is split into tabs in reading order: Overview · Files & documents · Review · Comments · History. Each tab shows a count and can be linked to directly. |
| Upload and reassign still show on a completed task, even for Staff | **Resolved.** Edit, upload and reassign are hidden on completed tasks; the **Next step** bar only offers actions the viewer may take now, each with a confirmation. |
| History is split into Task History and Task Activity History | **Resolved.** One History tab merges both, and shows "Admin (acting as person)" for changes made while acting. |
| (planned in Round 4) a review-workflow stepper and a "next step" action bar | **Resolved.** The Review tab shows each step with its reviewers, dates and remarks (Done, Current step, Returned for revision, Not reached yet). The Next step bar stays at the bottom of the screen on phones. |

PAP and activity pages got the same summary-plus-tabs layout (PAP: information, activities, budget, tasks, linked documents, history; activity: details, tasks, document-readiness checklist, timeline).

| Item still open after Round 4 | Status |
|---|---|
| Dark mode | **Resolved.** Light by default; account menu › Dark mode or My profile › Appearance; saved per account; AA contrast checked; print stays light. |
| Office calendar entries | **Resolved.** Holidays, meetings, deadlines and other entries for everyone, one sector or one division; managed by people with `calendar.manage`. |
| PAP / Activity / Task detail pages with tabs and a review stepper | **Resolved** (above). |
| "Act as" another user | **Resolved.** For Super / System Administrators with `users.impersonate`, with a strip on every page, blocked account settings while acting, and an Act-as history. |
| #15 Fiscal-year selector in the topbar | **Open.** |

The User's Guide (`/help`) has a section for each of these.

## 4. How to reproduce this inspection
1. Run `docker compose up -d` (see [DOCKER.md](DOCKER.md)).
2. Sign in at http://127.0.0.1:8003 with the demo accounts. The password is `DEMO_USER_PASSWORD` in `.env`.
3. Check each role's dashboard, `/my-tasks`, `/tasks/1`, `/workflow-templates`, `/user-management` and `/calendar`.
