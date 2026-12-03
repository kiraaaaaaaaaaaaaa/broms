# BRO Monitoring System (BROMS): Analysis, Modules & Features

**System:** BROMS, the monitoring system of the Bangsamoro Revenue Office (BRO)
**Codebase:** `bro360/` (Laravel 13)
**Date:** 2026-11-17

## 1. Summary

BROMS is a web application for monitoring the Bangsamoro Revenue Office's Programs, Activities and Projects (PAPs), the activities and tasks under them, multi-step task review workflows, external document routing with liaison proof, an incoming/outgoing/digital document registry, and supporting configuration (organization, users, roles, fiscal years, fund sources, programs and outputs). Files are stored in one central Google Drive account in a fiscal-year folder tree. Much of the business logic is written: tasks, the workflow review chain, PAP and activity management, the document registry, workflow templates, organization and user management. **The system cannot run yet.** The configured MySQL database (`bro360_db`) has 0 tables. Most core tables (offices, divisions, roles, permissions, paps, tasks, documents, notifications and others) have no `CREATE` migration, and the migrations that do exist conflict with one another. Beyond that, User and Role management and the Google Drive connection have no authorization checks, several screens point to views or routes that do not exist, and the code's role model (Super Administrator / Sector Head / Division Head / Staff / Reviewer) does not match the target five-role model in this document.

Paths below are relative to `bro360/`. `file:line` references were checked against the code on the date above.

Status legend used throughout:

| Symbol | Meaning |
|---|---|
| ✅ Built | Implemented and works as intended (subject to the database being created) |
| 🟡 Partial | Works, but is incomplete, unscoped or has a defect that does not stop the main flow |
| 🔴 Broken | Code exists but errors (missing view/route/table) or behaves incorrectly in its main flow |
| ⬜ Missing-planned | Not implemented; part of the target design (mockup v9 / target role model) |

---

## 2. Tech Stack and Runtime Requirements

| Area | Current | Notes |
|---|---|---|
| Framework | Laravel 13, PHP 8.3+ | `composer.json` |
| Database | MySQL 8.0.43 on host, database `bro360_db` | `.env`. Currently 0 tables. `root` is localhost-only, so a container cannot use it. A dedicated `bro360` DB user is needed |
| Sessions / cache / queue | `database` drivers | Notifications are sent synchronously. No queue worker or scheduler is needed today (one will be needed for overdue reminders) |
| Auth | Session auth plus Google OAuth via Laravel Socialite | Google login only works for existing accounts |
| File storage | Google Drive API, one central account (offline OAuth, encrypted tokens, auto refresh) | Settings row `google_drive_settings.id = 1` |
| Frontend | Blade, hand-written `public/css/app.css` (~287 KB) plus inline styles | Tailwind v4 and Vite are configured but only `welcome.blade.php` uses them. There is no `public/build` |
| Frontend libs (CDN) | Font Awesome 6.7.2, FullCalendar 6.1.19 | Loaded from CDN at runtime |
| QR codes | PNG generation for task tracking | `TaskController@qrCode` (`TaskController.php:1829`) |
| Tests | Only the Laravel example tests | No feature coverage |
| URLs | `APP_URL=http://...:8000`, Google redirect URIs use `127.0.0.1:8003` | Mismatch. The target runtime is port 8003 |

**Runtime requirements for a working deployment:** PHP 8.3 with `pdo_mysql`, `gd`/`imagick` (QR), `openssl`, `mbstring` and `curl`; Composer; MySQL 8 with a dedicated user granted on `bro360_db`; Google Cloud OAuth client (login + Drive scopes) with redirect URIs matching the served port; outbound HTTPS to Google APIs; `APP_DEBUG=false` and a fixed `APP_KEY` in production (tokens are encrypted with it).

---

## 3. Modules and Features

### 3.1 Auth and Accounts

| Feature | Status | Notes |
|---|---|---|
| Email/password login | 🟡 Partial | `Auth/AuthenticatedSessionController.php:16`. Does not check `is_active` and has no rate limiting |
| Google sign-in (existing accounts only) | 🟡 Partial | `Auth/GoogleAuthController.php:24`. Always "remember me", no Workspace domain restriction, no `is_active` check |
| Logout | ✅ Built | `web.php:50` |
| Block deactivated accounts at login | ⬜ Missing-planned | `is_active` is not in `User` fillable (`Models/User.php:16`), and neither login path checks it |
| Login throttling / lockout | ⬜ Missing-planned | No `throttle` middleware on login routes |
| Forgot / reset password | ⬜ Missing-planned | `password_reset_tokens` table exists, but there are no routes or views |
| Login screen per mockup | 🟡 Partial | `auth/login.blade.php` exists. Mockup v9 styling is not applied |

### 3.2 Dashboards

| Feature | Status | Notes |
|---|---|---|
| Role-based dashboard dispatch | 🟡 Partial | `DashboardController.php:21-31` checks hard-coded role names in order: Division Head, then Sector Head, then Staff+Reviewer, then Staff, then generic |
| Staff dashboard | 🟡 Partial | `dashboards/staff.blade.php`. Task categories are matched by title substring. Stat cards are not clickable |
| Reviewer dashboard | 🟡 Partial | `dashboards/reviewer.blade.php`. To be folded into Supervisor/Division Head (Reviewer stops being a role) |
| Division Head dashboard | 🟡 Partial | `dashboards/division-chief.blade.php`. Includes staff workload (`DashboardController.php:1107-1138`) |
| Sector Head dashboard | 🟡 Partial | `dashboards/sector-head.blade.php`. PAPs and tasks are not filtered to the user's sector (office) |
| Supervisor (section) dashboard | ⬜ Missing-planned | No section-scoped dashboard |
| System Administrator dashboard (system health, config status, Drive connection, audit summary) | ⬜ Missing-planned | Super Administrator falls through to the generic `dashboard.blade.php` |
| Management dashboard | ⬜ Missing-planned | `dashboards/management.blade.php` and `components/dashboard.blade.php` are empty files |
| Clickable stat cards and drill-down | ⬜ Missing-planned | All cards are static |
| Efficient dashboard queries | 🟡 Partial | Loads all PAPs, with N+1 progress accessors |

### 3.3 PAP Management

| Feature | Status | Notes |
|---|---|---|
| PAP list with filters | ✅ Built | `PapController@index` (`PapController.php:21`). Not scoped by sector |
| Create PAP with Drive folder tree (FY / PAP / Activities, General Documents, Proof of Liaison) | ✅ Built | `PapController@store` (`PapController.php:110`) |
| PAP detail | ✅ Built | `PapController@show` (`PapController.php:149`), `paps/show.blade.php` |
| Edit PAP | ⬜ Missing-planned | No `edit`/`update` method or route |
| Delete / archive PAP | ⬜ Missing-planned | No `destroy` |
| PAP status lifecycle (Draft, Approved, Ongoing, Completed) | ⬜ Missing-planned | `PapStatus` model is an empty stub with no migration |
| PAP approval by Sector Head | ⬜ Missing-planned | Target design |
| PAP assignments (division/staff) | ⬜ Missing-planned | `PapAssignment` is an empty stub |
| Budget allocation per PAP / fund source | ⬜ Missing-planned | `BudgetAllocation` is an empty stub |
| PAP progress / accomplishment % | 🟡 Partial | Computed by accessors. Ignores external routings. N+1 queries |
| Authorization and sector scoping | ⬜ Missing-planned | Any authenticated user can create and view all PAPs |

### 3.4 Activities

| Feature | Status | Notes |
|---|---|---|
| Activity list | ✅ Built | `ActivityController@index`. No division scoping |
| Create activity under PAP | ✅ Built | `ActivityController@create/store` |
| Activity detail | ✅ Built | `activities/show.blade.php` |
| Edit / update activity | ✅ Built | `ActivityController@edit/update` |
| Delete / cancel activity | ⬜ Missing-planned | No `destroy` |
| Assign activity to division/section | ⬜ Missing-planned | Target design |
| Authorization and division scoping | ⬜ Missing-planned | No policy or gate |

### 3.5 Tasks

| Feature | Status | Notes |
|---|---|---|
| Task list and search | ✅ Built | `TaskController@index` (`TaskController.php:45`) |
| Create task from Task Type (title from type, workflow from type's template) | 🟡 Partial | `TaskController@create/store` (`:77`, `:140`). `task_type_id` is missing from `Task` fillable (`Models/Task.php:17`), so the link to the type is dropped |
| Task detail with active review group | 🟡 Partial | `TaskController@show` (`:523`). No access check (any user can open any task). `tasks/show.blade.php` is 1,440 lines with about 10 stacked sections |
| Start task | ✅ Built | `TaskController@startTask` (`:1804`) |
| Reassign task | ✅ Built | `TaskController@reassign` (`:1868`) |
| My Tasks | ✅ Built | `TaskController@myTasks` (`:116`) |
| Edit task | 🔴 Broken | `TaskController@edit` (`:1969`) returns `tasks.edit`, which does not exist (`:1990`) |
| Update task | 🔴 Broken | `TaskController@update` (`:2000`) can only be reached from the missing edit view |
| Delete task | 🟡 Partial | `TaskController@destroy` (`:2149`) hard-deletes. No soft delete, no audit, no authorization |
| Upload attachment to Google Drive | ✅ Built | `TaskController@uploadAttachment` (`:976`) |
| Download / preview attachment | 🟡 Partial | `:1044`, `:1076`. Builds `Content-Disposition` with `addslashes` (`:1071`, `:1121`) |
| Task comments | 🔴 Broken | `TaskComment` model and `task_comments` usage exist, but there is no route to add a comment |
| Task documents and versions | ⬜ Missing-planned | `TaskDocument` and `TaskDocumentVersion` models are unused |
| QR code (PNG) for task | 🟡 Partial | `TaskController@qrCode` (`:1829`). No access check |
| Task activity log (history) | 🟡 Partial | `TaskActivityLog::create` (`:503`, `:865`). Shown in two separate history sections on the show page |
| Task progress % | 🟡 Partial | Ignores routings |
| Overdue detection and reminders | ⬜ Missing-planned | No scheduled job |
| Task routes | 🟡 Partial | `web.php:292-314` registers index/create/store/show twice |

### 3.6 Task Workflow, Review and Routing

| Feature | Status | Notes |
|---|---|---|
| Build review chain from template steps at task creation | ✅ Built | `TaskController@store`. Steps become `TaskReview` rows grouped by step order |
| Resolve reviewers by user / role / position / division / org unit / office | ✅ Built | `resolveReviewers` in `TaskController` |
| Division/office destinations become external routings with QR token | ✅ Built | `TaskRouting` rows plus a token |
| Compute active review group | 🟡 Partial | Works, but the logic is copied in about 6 places (`TaskController.php:592`, `:745`, `:1334`; `DashboardController.php:291`, `:621`, `:990`) |
| Submit for review (forward to group, status For Review, notify) | ✅ Built | `TaskController@submitForReview` (`:683`) |
| Reviewer action Received / Completed / Returned | ✅ Built | `TaskController@reviewerAction` (`:1385`) |
| Return for revision (status For Revision, notify assignee) | ✅ Built | `TaskReturnedToAssignee` notification |
| Resubmit with mandatory new attachment | ✅ Built | `TaskController@resubmitForReview` (`:1541`) |
| Group completion rule "all" | ✅ Built | |
| Group completion rule "any" | 🔴 Broken | Groups set to "any" never auto-complete, so the workflow stalls |
| Assignee updates reviewer status | 🔴 Broken | `TaskController@updateReviewerStatus` (`:1128`) lets any assignee mark any reviewer Completed, which bypasses review |
| Assignee updates routing status | 🟡 Partial | `TaskController@updateRoutingStatus` (`:1200`). No transition rules |
| Distinct final-approval step (Sector Head) | ⬜ Missing-planned | Every step is treated as a generic review |
| Unified review/routing timeline on task page | ⬜ Missing-planned | History is split across two sections today |

### 3.7 Action Center and My Reviews

| Feature | Status | Notes |
|---|---|---|
| My Reviews list | ✅ Built | `TaskController@myReviews` (`:1273`), `tasks/myreviews.blade.php` |
| Action Center (one inbox for pending reviews, returned tasks, routings to approve, overdue items) | ⬜ Missing-planned | Mockup v9 screen |
| Inline return / forward with remarks from the list | ⬜ Missing-planned | Actions are only available on the task page |
| Team workload and overdue panel | 🟡 Partial | Only on the Division Head dashboard. No section (Supervisor) version |
| Task monitoring screen (filter by section/division/status/overdue) | ⬜ Missing-planned | Mockup v9 screen |

### 3.8 Liaison and External Routing

| Feature | Status | Notes |
|---|---|---|
| Create external routing to division/office with QR token | ✅ Built | At task creation |
| Liaison portal by token | 🟡 Partial | `TaskController@liaisonView` (`:1656`), `web.php:371`. Sits inside the `auth` group, so the liaison needs an account |
| Liaison status update with photo proof uploaded to Drive | 🔴 Broken | `TaskController@liaisonUpdateRouting` (`:1670`). Accepts any status in the full list, including Completed and Cancelled, with no transition rules (`:1686-1689`). Uses strict `===` on `task_id` (`:1682`), which can 404 when the driver returns IDs as strings |
| Routing logs | ✅ Built | `task_routing_logs` |
| Sector Head approval before external routing is dispatched | ⬜ Missing-planned | Target design |
| Printable QR tracking slip | ⬜ Missing-planned | Only a raw PNG exists today |

### 3.9 Documents (Incoming / Outgoing / Digital Logbook)

| Feature | Status | Notes |
|---|---|---|
| Document registry list filtered by visibility | ✅ Built | `DocumentController@index` (`DocumentController.php:21`), `visibleTo` scope |
| Register document (modal) with auto-generated I/O/D code | 🟡 Partial | `DocumentController@store` (`:93`). Code generation can race (no lock or unique retry). The Drive upload happens before the DB transaction, so a failure leaves orphan files |
| Upload to Drive FY / General Documents / {Incoming, Outgoing, Digital Files} | ✅ Built | |
| Preview PDF/JPG/PNG | 🟡 Partial | `DocumentController@preview` (`:263`). `addslashes` in the header (`:294`) |
| Create page | 🔴 Broken | `DocumentController@create` (`:75`) returns `documents.create`, which does not exist (`:87`) |
| Visibility levels | 🟡 Partial | Hard-coded to `'System'` on save |
| Document detail / edit / delete | ⬜ Missing-planned | No routes |
| Document versions (upload new version, history) | ⬜ Missing-planned | Only version 1 is written. No new-version route |
| Document categories UI | ⬜ Missing-planned | `DocumentCategory` has no UI and no migration |
| Link documents to PAP / activity / task | ⬜ Missing-planned | `DocumentLink` is unused |
| Document access log | ⬜ Missing-planned | `DocumentAccessLog` is unused |
| Document routing between sections/divisions with timeline | ⬜ Missing-planned | Target design |
| QR tracking slip for documents | ⬜ Missing-planned | Target design |
| Digital logbook view (daily incoming/outgoing log) | ⬜ Missing-planned | Mockup v9 screen |
| Logbook integration (external logbook sync settings) | ⬜ Missing-planned | Mockup v9 screen |

### 3.10 Calendar

| Feature | Status | Notes |
|---|---|---|
| Calendar view (FullCalendar) | ✅ Built | `calendar/index.blade.php` |
| JSON events feed of activities and tasks | 🟡 Partial | `CalendarController@events`, `web.php:425`. Returns all events with no role scoping |
| Role-scoped events and filters (mine / section / division / sector) | ⬜ Missing-planned | |

### 3.11 Notifications

| Feature | Status | Notes |
|---|---|---|
| Task notifications (Assigned, Reassigned, Returned to Assignee, Submitted for Review) | ✅ Built | 4 classes, `database` channel, synchronous |
| Notification storage | 🔴 Broken | There is no `notifications` table migration, so every notify call fails until one is added |
| Notification center (list) | ✅ Built | `NotificationController@index` (`:11`) |
| Mark one as read | 🟡 Partial | `NotificationController@markAsRead` (`:28`). Strict `===` without an int cast (`:31`) can return 403 |
| Mark all as read / open | ✅ Built | `:41`, `:53` |
| Overdue and due-soon reminders | ⬜ Missing-planned | Needs a scheduler |
| Notifications for routing, approval and document events | ⬜ Missing-planned | |
| Email channel | ⬜ Missing-planned | |

### 3.12 Reports and Analytics

| Feature | Status | Notes |
|---|---|---|
| Reports index | 🟡 Partial | `ReportController@index` (`:14`). The sidebar link is commented out |
| PAP accomplishment report | ✅ Built | `ReportController@generate` (`:19`) |
| Activity monitoring report | ⬜ Missing-planned | Type is listed but empty |
| Task completion report | ⬜ Missing-planned | Type is listed but empty |
| Overdue tasks report | ⬜ Missing-planned | Type is listed but empty |
| Budget utilization report | ⬜ Missing-planned | Type is listed but empty. Needs budget allocations |
| Export (PDF / Excel) | ⬜ Missing-planned | |
| Analytics screen (division performance, trends) | ⬜ Missing-planned | Mockup v9 screen |
| Role-scoped reports | ⬜ Missing-planned | |

### 3.13 Workflow Templates

| Feature | Status | Notes |
|---|---|---|
| Template list / create / update | ✅ Built | `WorkflowTemplateController` (`:28`, `:106`, `:156`), gated by `workflow-templates.*` |
| Activate / deactivate (each stage needs an assignee) | 🟡 Partial | `toggleStatus` (`:198`) builds its error message from `$step->name` (`:211`), which does not match the step-name column used elsewhere (`step_name`) |
| Delete template | 🟡 Partial | `destroy` (`:235`) checks the nonexistent `workflow_instances` table (`:242`), so the "template in use" guard never fires |
| Add / edit / delete / reorder stages | ✅ Built | `:264`, `:308`, `:353`, `:387` |
| Completion rule per group (all/any) | 🟡 Partial | Configurable (`:278`), but "any" is broken at runtime (see 3.6) |
| Add / remove stage assignees | 🟡 Partial | `storeAssignee` (`:442`) does not check whether the template is active or validate `assignment_id` against the chosen type |
| Assignee relations | 🟡 Partial | `WorkflowTemplateAssignee` relations apply a `where` to the wrong table |
| Template versioning (in-flight tasks keep their version) | ⬜ Missing-planned | |

### 3.14 Task Types

| Feature | Status | Notes |
|---|---|---|
| List / create / update / deactivate | ✅ Built | `TaskTypeController` |
| Link type to workflow template | ✅ Built | |
| Show route | 🔴 Broken | `Route::resource(...)->except(['create','edit'])` (`web.php:112-113`) still registers `show`, but there is no `show` method |
| Standalone create page | 🟡 Partial | `task-types/create.blade.php` is not used (creation is done in a modal) |

### 3.15 Organization (Sector / Division / Section / Positions)

| Feature | Status | Notes |
|---|---|---|
| Sectors (table `offices`) create / update / toggle | ✅ Built | `OrganizationalManagementController`. Labelled "Office" in the UI |
| Divisions create / update / toggle | ✅ Built | |
| Sections (table `organizational_units`) with parent hierarchy | ✅ Built | |
| Positions create / update / toggle | ✅ Built | |
| Rename "Office" to "Sector" and "Org Unit" to "Section" in the UI | ⬜ Missing-planned | Target hierarchy: Sector > Division > Section |
| Head assignment per Sector/Division/Section | ⬜ Missing-planned | Needed for scoping and approval routing |
| Org chart view | ⬜ Missing-planned | |

### 3.16 Users

| Feature | Status | Notes |
|---|---|---|
| User list with filters | ✅ Built | `UserManagementController@index` |
| Create user with office/division/unit/position | 🟡 Partial | `phone` and `is_active` are not in `User` fillable (`Models/User.php:16`), so they are silently dropped |
| Update user | 🟡 Partial | Same fillable problem |
| Activate / deactivate | 🟡 Partial | `toggleStatus` (`UserManagementController.php:187`) flips the flag, but login never checks it |
| Assign role(s) | 🟡 Partial | Works, but the route has no authorization (see 7.1) |
| Route authorization | 🔴 Broken | `web.php:59-69` has no `can:` middleware, although `user-management.*` gates are defined |
| Admin password reset / invite email | ⬜ Missing-planned | |
| Bulk import | ⬜ Missing-planned | |

### 3.17 Roles and Permissions

| Feature | Status | Notes |
|---|---|---|
| Role CRUD | ✅ Built | `RoleManagementController` |
| Permission sync per role | ✅ Built | |
| Protect system roles from edit/delete | ✅ Built | |
| Route authorization | 🔴 Broken | `web.php:71-81` has no middleware, so any user can grant themselves any role |
| Gates for fund-sources / programs / outputs | 🔴 Broken | Used as `can:outputs.*` (`web.php:248-263`) and similar, but never defined in `AppServiceProvider`, so only Super Administrator (via `Gate::before`, `AppServiceProvider.php:24-30`) passes |
| Permission seeders | 🟡 Partial | 8 permission seeders exist, but `DatabaseSeeder` does not call them, and they only grant to Super Administrator |
| Role seeder (five target roles) | ⬜ Missing-planned | No seeder creates roles |
| Sidebar gating with `@can` | ⬜ Missing-planned | `components/sidebar.blade.php` has 0 `@can` directives |
| Data scoping by sector / division / section / own | ⬜ Missing-planned | No policies or query scopes |

### 3.18 Fiscal Years

| Feature | Status | Notes |
|---|---|---|
| Create / update fiscal year (Draft / Active / Closed) | ✅ Built | `FiscalYearManagementController`, gated by `fiscal-year-management.*` |
| Activate (closes all others) | ✅ Built | |
| Drive folder per fiscal year | ✅ Built | Migration `2026_11_04_060711` adds the folder-id columns. The base `fiscal_years` table has no CREATE migration |
| Year-end close checklist / carry-over | ⬜ Missing-planned | |

### 3.19 Fund Sources

| Feature | Status | Notes |
|---|---|---|
| CRUD and toggle | 🟡 Partial | `FundSourceManagementController`. Its gates are undefined, so only Super Administrator can use it |
| Budget classifications (mockup) | ⬜ Missing-planned | Mockup v9 "Budget Classifications" screen |

### 3.20 Programs and Outputs

| Feature | Status | Notes |
|---|---|---|
| Programs CRUD and toggle | 🟡 Partial | `ProgramManagementController`. Gates are undefined |
| Outputs list per program | ✅ Built | `OutputManagementController.php:34` |
| Outputs create / update / toggle | 🔴 Broken | Redirect to `route('outputs.index')` (`:62`, `:84`, `:97`). The real route name is `programs.outputs.index`, so each write ends in a 500 error |
| Output categories | ⬜ Missing-planned | `output_categories` table has no migration and no UI |
| Operational catalogs (mockup) | ⬜ Missing-planned | Mockup v9 screen |

### 3.21 Google Drive Integration

| Feature | Status | Notes |
|---|---|---|
| Connect central account (OAuth offline) | 🟡 Partial | `GoogleDriveController` (`web.php:268-278`). Any logged-in user can re-point the central account |
| Encrypted tokens and automatic refresh | ✅ Built | `google_drive_settings` row `id=1` |
| Folder tree (FY / PAP / Activities / General Documents / Proof of Liaison) | ✅ Built | `GoogleDriveService` |
| Root-folder creation and folder browser | 🟡 Partial | `GoogleDriveFolderController` (`web.php:280-290`). No authorization |
| Drive settings page | 🟡 Partial | `google-drive/index.blade.php` is not linked from the sidebar |
| Redirect URI configuration | 🟡 Partial | Uses `127.0.0.1:8003` while `APP_URL` uses `:8000` |
| Legacy per-user connection | 🟡 Partial | `GoogleDriveConnection` model and table are legacy and unused (tech debt) |

### 3.22 Audit Logs

| Feature | Status | Notes |
|---|---|---|
| System-wide audit trail (who / what / when / before-after) for config and data changes | ⬜ Missing-planned | Only task-level `TaskActivityLog` exists |
| Audit log viewer with filters (user, module, date) | ⬜ Missing-planned | Mockup v9 screen |
| Login / security event log | ⬜ Missing-planned | |
| Document access log | ⬜ Missing-planned | `DocumentAccessLog` model is unused |

### 3.23 Profile

| Feature | Status | Notes |
|---|---|---|
| View own profile (role, section, position) | ⬜ Missing-planned | Mockup v9 screen |
| Edit own contact details | ⬜ Missing-planned | |
| Change password | ⬜ Missing-planned | |
| Notification preferences | ⬜ Missing-planned | |
| Topbar role label | 🟡 Partial | Hard-coded to "BROMS User" (`layouts/app.blade.php:153`) |

### 3.24 Cross-cutting (Navigation, Search, UI Shell)

| Feature | Status | Notes |
|---|---|---|
| Layout and sidebar | 🟡 Partial | Logo path `asset('images\mfbm.png')` uses a backslash (`components/sidebar.blade.php:6`) and breaks on Linux. No role-based menu |
| Global search (tasks, documents, PAPs by code/title/QR) | ⬜ Missing-planned | Target design |
| Custom error pages (403/404/419/429/500/503) | ✅ Built | `resources/views/errors/` |
| Asset pipeline | 🟡 Partial | Tailwind/Vite are configured but unused. Styling comes from `public/css/app.css` |

### 3.25 Feature count by status

| Status | Count |
|---|---|
| ✅ Built | 50 |
| 🟡 Partial | 49 |
| 🔴 Broken | 13 |
| ⬜ Missing-planned | 68 |
| **Total** | **180** |

---

## 4. Role Access Matrix (Target)

Target organization hierarchy: **Sector** (table `offices`) > **Division** (`divisions`) > **Section** (`organizational_units`).

Cell values: **Full** = all records plus configuration; **Scope (x)** = create/act within that scope; **View** = read-only (all records unless a scope is stated); **—** = no access.

| Feature / Screen | System Admin | Sector Head | Division Head | Supervisor | Staff |
|---|---|---|---|---|---|
| Dashboard | Full (system health) | Scope (sector) | Scope (division) | Scope (section) | Scope (own) |
| PAP list / detail | View | Scope (sector) | View (division's PAPs) | View (section's PAPs) | View (assigned) |
| PAP create / edit / approve | — | Scope (sector) | — | — | — |
| Activities manage | View | Scope (sector) | Scope (division) | View (section) | View (assigned) |
| Tasks create / assign | — | Scope (sector) | Scope (division) | Scope (section) | Scope (own, from Task Type) |
| Task start / submit / resubmit / attach | — | — | — | Scope (own) | Scope (own) |
| My Tasks | — | Scope (own) | Scope (own) | Scope (own) | Scope (own) |
| Review: return / forward | — | Scope (sector) | Scope (division) | Scope (section) | — |
| Final approval step | — | Scope (sector) | — | — | — |
| Action Center / My Reviews | — | Scope (sector) | Scope (division) | Scope (section) | — |
| Task monitoring / overdue / workload | View | Scope (sector) | Scope (division) | Scope (section) | — |
| External routing: request | — | Scope (sector) | Scope (division) | Scope (section) | Scope (own) |
| External routing: approve | — | Scope (sector) | — | — | — |
| Liaison status update + proof | — | — | — | Scope (section) | Scope (own) |
| Documents register (incoming/outgoing) | View | Scope (sector) | Scope (division) | Scope (section) | Scope (own) |
| Documents route / track | View | Scope (sector) | Scope (division) | Scope (section) | View (own) |
| Digital logbook | View | Scope (sector) | Scope (division) | Scope (section) | Scope (own) |
| Calendar | View | Scope (sector) | Scope (division) | Scope (section) | Scope (own) |
| Notifications | Scope (own) | Scope (own) | Scope (own) | Scope (own) | Scope (own) |
| Reports & analytics | View | Scope (sector) | Scope (division) | Scope (section) | — |
| Workflow templates | Full | View | View | — | — |
| Task types | Full | View | View | View | View |
| Organization (Sector/Division/Section/Positions) | Full | View | View | — | — |
| Users | Full | View (sector) | View (division) | View (section) | — |
| Roles & permissions | Full | — | — | — | — |
| Fiscal years | Full | View | View | View | View |
| Fund sources / budget classifications | Full | View | View | — | — |
| Programs & outputs / operational catalogs | Full | View | View | View | — |
| Google Drive connection | Full | — | — | — | — |
| Logbook integration config | Full | — | — | — | — |
| Audit logs | Full | View (sector) | — | — | — |
| Profile | Scope (own) | Scope (own) | Scope (own) | Scope (own) | Scope (own) |

"Reviewer" stops being a role. It becomes a capability held by Supervisor (first-level review), Division Head (division-level review) and Sector Head (final approval). Workflow template steps keep assigning reviewers by role, position, section, division or sector.

### 4.1 Current vs Target Role Mapping

| Current role in code | Where used | Target role | Migration action |
|---|---|---|---|
| Super Administrator | `Gate::before` bypass (`AppServiceProvider.php:24-30`); generic dashboard | **System Administrator** | Rename, or alias both names in `Gate::before`. Give it a system-health dashboard. Its read access to operational data is View-only, not an operational actor |
| Sector Head | `DashboardController.php:25` → `sector-head` | **Sector Head** | Keep. Scope data to `user.office_id` (sector). Add PAP approval, final approval and routing approval |
| Division Head | `DashboardController.php:21` → `division-chief` | **Division Head** | Keep. Add division-scoped policies |
| Staff + Reviewer | `DashboardController.php:30-31` → `reviewer` | **Supervisor** (if section head) or **Staff** | Remove the Reviewer role. Move users who head a section to Supervisor |
| Staff | `DashboardController.php:30` → `staff` | **Staff** | Keep |
| (none) | — | **Supervisor** | New role. Section scope, first-level review, section dashboard |

---

## 5. Role Scenarios (Mockup Walkthroughs)

Legend: ✅ supported by current code · 🟡 partly supported · ⬜ not supported. All of these assume the database exists, which it does not yet (see section 6).

### 5.1 Staff: task from Task Type through revision

| # | Step | Current support |
|---|---|---|
| 1 | Log in (password or Google) | 🟡 Works, but no `is_active` check |
| 2 | Open "Create Task", pick a Task Type; title and workflow fill in from the type | 🟡 Works. `task_type_id` is not saved (not fillable) |
| 3 | Attach files (uploaded to Drive) | ✅ |
| 4 | Start the task | ✅ |
| 5 | Submit for review; the first workflow group is notified | ✅ (needs `notifications` table) |
| 6 | Receive "Returned for revision" notification with remarks | ✅ |
| 7 | Upload a revised attachment | ✅ |
| 8 | Resubmit (blocked without a new attachment) | ✅ |
| 9 | Track the task on a unified timeline | ⬜ History is split into two sections |

### 5.2 Supervisor: review in the Action Center

| # | Step | Current support |
|---|---|---|
| 1 | Open the Action Center inbox | ⬜ Only "My Reviews" exists. No Supervisor role |
| 2 | Open a section task under review | 🟡 Works. Not limited to the section |
| 3 | Mark Received | ✅ |
| 4a | Return with remarks (task becomes For Revision) | ✅ |
| 4b | Complete own review so the task forwards to the next workflow group | 🟡 Works for "all" groups. "any" groups stall |
| 5 | Check team workload and overdue tasks | ⬜ No section dashboard or overdue view |

### 5.3 Division Head: assign, approve, monitor

| # | Step | Current support |
|---|---|---|
| 1 | Create a new task and assign it to section staff | 🟡 Works. Assignee list is not limited to the division |
| 2 | Receive a forwarded task and approve it (division-level step) | ✅ Done through the reviewer action |
| 3 | Review division PAP implementation | 🟡 Division Head dashboard shows PAP progress (unscoped, N+1) |
| 4 | Review staff workload | ✅ Division Head dashboard workload panel |
| 5 | Route a document to another division | ⬜ No document routing |
| 6 | Generate a division report | ⬜ Only the PAP accomplishment report, not scoped |

### 5.4 Sector Head: approvals and performance

| # | Step | Current support |
|---|---|---|
| 1 | Approve a PAP | ⬜ No PAP status or approval |
| 2 | Give final approval on a task (last workflow group) | 🟡 Possible as an ordinary reviewer. No distinct final-approval step |
| 3 | Approve an external routing to another office | ⬜ Routings dispatch without approval |
| 4 | View division performance across the sector | 🟡 Sector Head dashboard exists but is not scoped to the sector. No analytics screen |

### 5.5 System Administrator: configuration

| # | Step | Current support |
|---|---|---|
| 1 | Create a user and assign role and section | 🟡 Works. `phone`/`is_active` dropped. Route has no authorization |
| 2 | Create a workflow template | ✅ |
| 3 | Add groups (stages) and assignees, set completion rule all/any | 🟡 Works. "any" breaks at runtime. Assignee validation is weak |
| 4 | Activate the template (requires an assignee per stage) | 🟡 Works. Error message uses the wrong column |
| 5 | Review the audit log | ⬜ No audit log |

---

## 6. Data Model and Migration Coverage

### 6.1 Tables with a CREATE migration

| Table | Migration |
|---|---|
| `users` (Laravel default columns only) | `0001_01_01_000000_create_users_table.php` |
| `password_reset_tokens`, `sessions` | `0001_01_01_000000_create_users_table.php` |
| `cache`, `cache_locks` | `0001_01_01_000001_create_cache_table.php` |
| `jobs`, `job_batches`, `failed_jobs` | `0001_01_01_000002_create_jobs_table.php` |
| `sessions` (second time) | `2026_11_03_012632_create_sessions_table.php` |
| `workflow_templates` | `2026_11_03_070029_...` |
| `workflow_template_steps` | `2026_11_03_070030_...` |
| `workflow_template_assignees` | `2026_11_03_070031_...` |
| `google_drive_connections` (legacy) | `2026_11_04_030039_...` |
| `google_drive_settings` | `2026_11_04_054539_...` |
| `task_routings` | `2026_11_04_095735_...` |
| `task_routing_logs` | `2026_11_04_095736_...` |
| `task_types` | `2026_11_10_023725_...` |

### 6.2 Tables used by the code with NO CREATE migration

| Domain | Tables |
|---|---|
| Organization | `offices`, `divisions`, `organizational_units`, `positions` |
| Access control | `roles`, `permissions`, `role_user`, `permission_role` |
| Planning and budget | `fiscal_years`, `fund_sources`, `programs`, `output_categories`, `pap_statuses`, `paps`, `pap_activities`, `pap_activity_tasks`, `pap_assignments`, `budget_allocations` |
| Tasks | `tasks`, `task_statuses`, `task_assignments`, `task_reviews`, `task_comments`, `task_attachments`, `task_activity_logs`, `task_documents`, `task_document_versions` |
| Documents | `documents`, `document_categories`, `document_versions`, `document_links`, `document_access_logs` |
| Platform | `notifications` |
| Workflow (code reference) | `workflow_steps` (code uses `step_name`; the migration renames this table to `workflow_template_steps` with `name`) |
| `users` extra columns | `employee_no`, `office_id`, `division_id`, `organizational_unit_id`, `position_id`, `phone`, `is_active` |

That is 34 tables plus 7 user columns. Several later "alter" migrations (`add_*_to_fiscal_years_and_paps`, `add_*_to_pap_activities`, `add_*_to_task_attachments`, `add_document_registry_fields_to_documents`, `add_task_type_id_to_tasks`) alter tables that are never created, so `php artisan migrate` on an empty database fails.

### 6.3 Migration conflicts

| # | Conflict | Effect |
|---|---|---|
| 1 | `sessions` is created in `0001_01_01_000000` and again in `2026_11_03_012632` | Migrate fails with "table already exists" |
| 2 | `pap_activities.google_drive_folder_id` is added twice (`2026_11_04_062304` and `2026_11_05_085321`) | Duplicate-column failure |
| 3 | `2026_11_03_070618` renames `workflow_steps` to `workflow_template_steps`, but `workflow_template_steps` is created in `070030`. Column is `name` in the migration and `step_name` in code | Rename fails. Column mismatch at runtime |
| 4 | `2026_11_04_085543` drops a `task_reviews` unique index that only existed in the hand-made schema | Fails on a clean database |
| 5 | No seeders for task statuses, roles, document categories or PAP statuses | Status lookups return null, and the app cannot assign statuses |
| 6 | `DatabaseSeeder` does not call the 8 permission seeders | Permissions are never created |

---

## 7. Security Findings and Bugs

### 7.1 Security findings

| Severity | Finding | Location | Fix |
|---|---|---|---|
| **Critical** | User management routes have no authorization. Any logged-in user can create users, edit users and change roles | `routes/web.php:59-69` | Add `can:user-management.*` middleware plus policies |
| **Critical** | Role management routes have no authorization. Any user can create a role with every permission and assign it to themselves (privilege escalation) | `routes/web.php:71-81` | Add `can:role-management.*` |
| **Critical** | Any user can re-point the central Google Drive account or create root folders, which redirects every upload | `routes/web.php:268-290` | Restrict to System Administrator |
| **High** | Any assignee can mark any reviewer's review Completed, which bypasses the workflow | `TaskController@updateReviewerStatus` (`:1128`) | Only the reviewer (or admin) may change a review |
| **High** | Task detail, attachments, QR code and liaison pages have no access check (IDOR) | `TaskController@show` (`:523`), `@qrCode` (`:1829`), `@downloadAttachment` (`:1044`) | Task policy (assignee, reviewers, scope heads) |
| **High** | Deactivated users can still log in (password and Google) | `AuthenticatedSessionController.php:23`, `GoogleAuthController.php:24` | Check `is_active` in both paths |
| **High** | Liaison update accepts any status, including Completed/Cancelled, with no transition rules | `TaskController.php:1686-1689` | State machine for routing status |
| **Medium** | No login throttling | `web.php:37-44` | `throttle:login` |
| **Medium** | Google login always sets "remember me" and has no domain restriction | `GoogleAuthController.php` | Configurable remember. Restrict to the office domain (`hd`) |
| **Medium** | `APP_DEBUG=true` in `.env` | `.env` | `false` outside local |
| **Medium** | `Content-Disposition` built with `addslashes` (header injection / broken filenames) | `TaskController.php:1071`, `:1121`, `DocumentController.php:294` | Use `response()->streamDownload`, or `HeaderUtils::makeDisposition` |
| **Medium** | PAPs, activities, documents and calendar are not authorized or scoped | `PapController`, `ActivityController`, `CalendarController` | Policies plus scope queries |
| **Medium** | Sidebar shows every module to every user | `components/sidebar.blade.php` | `@can` gating |

Positive findings: no raw SQL injection was found, there is no unescaped `{!! !!}` output, Drive search queries are escaped, and OAuth tokens are encrypted.

### 7.2 Bugs

| # | Bug | Location |
|---|---|---|
| 1 | `tasks.edit` view does not exist, so Edit Task returns 500 | `TaskController.php:1990` |
| 2 | `documents.create` view does not exist | `DocumentController.php:87` |
| 3 | Outputs writes redirect to the nonexistent `outputs.index` route (real name `programs.outputs.index`), which returns 500 | `OutputManagementController.php:62`, `:84`, `:97` |
| 4 | `task_type_id` is not in `Task` fillable, so the task-to-type link is lost | `Models/Task.php:17` |
| 5 | `phone` and `is_active` are not in `User` fillable | `Models/User.php:16` |
| 6 | Completion rule "any" groups never auto-complete | `TaskController.php:592`, `:745`, `:1334` |
| 7 | Liaison routing check uses strict `===` on `task_id` and may 404 | `TaskController.php:1682` |
| 8 | `markAsRead` strict comparison without an int cast may 403 | `NotificationController.php:31` |
| 9 | Task progress ignores external routings | Task/PAP progress accessors |
| 10 | No route to add task comments | `routes/web.php` |
| 11 | Task routes registered twice | `routes/web.php:292-314` |
| 12 | `task-types.show` is registered but has no method | `routes/web.php:112-113` |
| 13 | Workflow `toggleStatus` message uses `$step->name` instead of `step_name` | `WorkflowTemplateController.php:211` |
| 14 | Workflow `destroy` checks the nonexistent `workflow_instances` table, so templates in use can be deleted | `WorkflowTemplateController.php:242` |
| 15 | `storeAssignee` does not check whether the template is active or validate `assignment_id` | `WorkflowTemplateController.php:442` |
| 16 | `WorkflowTemplateAssignee` relations filter on the wrong table | `Models/WorkflowTemplateAssignee.php` |
| 17 | Document code generation can race and produce duplicate codes | `DocumentController@store` |
| 18 | Drive upload happens before the DB transaction, leaving orphan files on failure | `DocumentController@store` |
| 19 | Document visibility is hard-coded to `'System'` | `DocumentController@store` |
| 20 | Gates `fund-sources.*`, `programs.*`, `outputs.*` are used but undefined | `AppServiceProvider.php`, `routes/web.php:248-263` |
| 21 | Sector Head dashboard is not scoped to the sector | `DashboardController` |
| 22 | Dashboard task categories are matched by title substring | `DashboardController` |
| 23 | Sidebar logo uses a backslash path | `components/sidebar.blade.php:6` |
| 24 | Topbar role label is hard-coded "BROMS User" | `layouts/app.blade.php:153` |
| 25 | Google redirect URI port (8003) does not match `APP_URL` (8000) | `.env`, `config/services.php` |
| 26 | Reports link is commented out in the sidebar | `components/sidebar.blade.php` |

---

## 8. Tech Debt

| Item | Detail |
|---|---|
| God controller | `TaskController.php` is 2,200 lines. Split it into Task, TaskReview, TaskRouting, TaskAttachment and Liaison controllers plus a `TaskWorkflowService` |
| Duplicated workflow logic | Active-group and completion-rule logic is copied in about 6 places (TaskController and DashboardController). Centralize it in one service |
| Dashboard controller | `DashboardController.php` is 1,190 lines with hard-coded role names. Use one service per role dashboard with scoped queries |
| N+1 queries | Dashboards load every PAP and compute progress per row |
| Oversized view | `tasks/show.blade.php` is 1,440 lines with about 10 sections and two history blocks. Use components and one timeline |
| Unused models | `TaskDocument`, `TaskDocumentVersion`, `DocumentLink`, `DocumentAccessLog`, `GoogleDriveConnection`. Stubs: `PapStatus`, `PapAssignment`, `PapActivityTask`, `BudgetAllocation` |
| Orphaned/empty views | `task-types/create.blade.php`, `dashboards/management.blade.php`, `components/dashboard.blade.php` |
| CSS | One hand-written `public/css/app.css` (~287 KB) plus inline styles, while Tailwind/Vite sit unused. Pick one pipeline |
| CDN runtime dependencies | Font Awesome and FullCalendar load from CDN. Bundle them for offline/intranet use |
| Authorization model | Custom RBAC with gates for only 5 modules and no policies. Add policies plus scope query builders |
| Hard deletes | Tasks are hard-deleted. Use soft deletes and audit |
| Tests | Only example tests. There is no coverage of the workflow engine, routing or authorization |
| Synchronous notifications and Drive calls | Fine at current scale. Move them to a queue once reminders and email are added |

---

## 9. Roadmap

### Phase 1: Foundation (make it run)

1. Write CREATE migrations for the 34 missing tables and the 7 `users` columns, in dependency order (organization, then access control, then planning, then tasks, then documents, then notifications).
2. Fix the migration conflicts: drop the duplicate `sessions` migration, merge the duplicate `pap_activities.google_drive_folder_id`, settle on `workflow_template_steps.step_name` or `name` and update the code to match, and make `2026_11_04_085543` safe on a clean database.
3. Seeders: the five target roles, all permissions (call the 8 existing seeders from `DatabaseSeeder`), task statuses, PAP statuses, document categories, a sample Sector > Division > Section tree, and one System Administrator account.
4. Docker: an app container (PHP 8.3-FPM + nginx) served on **port 8003**, connecting to the **host MySQL** (`host.docker.internal:3306`, `bro360_db`) through a **dedicated `bro360` DB user** (root is localhost-only).
5. Align `APP_URL`, the Google redirect URIs and the OAuth client on port 8003. Set `APP_DEBUG=false` outside local.
6. Smoke test: `migrate:fresh --seed` on an empty DB, log in, and walk scenario 5.1 end to end.

### Phase 2: Security and fixes

1. Add `can:` middleware to User, Role and Google Drive routes (`web.php:59-81`, `:268-290`). Define the missing `fund-sources.*`, `programs.*` and `outputs.*` gates.
2. Policies for Task, PAP, Activity and Document with scope rules (sector / division / section / own). Cover task show, attachments, QR and the liaison pages.
3. Restrict `updateReviewerStatus` to the reviewer. Add a routing status state machine for `liaisonUpdateRouting` and `updateRoutingStatus`.
4. Check `is_active` at login (both paths). Add login throttling, Google domain restriction and configurable remember-me.
5. Fix fillables (`Task.task_type_id`, `User.phone`, `User.is_active`), the Outputs redirect name, the missing `tasks.edit` view, the `documents.create` route, the `task-types.show` registration, the duplicate task routes and strict-comparison 403/404s.
6. Fix completion rule "any", and move active-group logic into a single `TaskWorkflowService` with tests.
7. Workflow templates: fix the step-name column, the in-use check before delete, assignee validation and the relation filters.
8. Replace `addslashes` Content-Disposition with `HeaderUtils::makeDisposition`. Fix the logo path.
9. Add `@can` gating to the sidebar.

### Phase 3: Role dashboards

1. Replace the hard-coded role chain with role keys, renaming Super Administrator to System Administrator (keep the alias in `Gate::before` during migration). Retire the Reviewer role and introduce Supervisor.
2. Five dashboards per the role matrix: System Administrator (system health, Drive status, config completeness, recent audit events), Sector Head (sector KPIs, approvals pending, division performance), Division Head (division PAPs, staff workload, pending reviews), Supervisor (section tasks, overdue, team workload), Staff (my tasks, returned items, due soon).
3. Clickable stat cards that drill down into filtered lists. Use eager-loaded, aggregated queries (no N+1). Categorize by status ID, not by title.
4. Action Center: one inbox for pending reviews, returned tasks, routing approvals and overdue items, with inline return/forward and remarks.
5. Task Monitoring screen with section/division/status/overdue filters. Unified task timeline on the task page, which also splits `tasks/show.blade.php` into components.
6. Topbar shows the real role and scope. Add a Profile page (view, edit contact, change password, notification preferences).

### Phase 4: Document tracking

1. Document detail, edit and soft-delete. Visibility levels (Private / Section / Division / Sector / System) enforced by policy.
2. Document versions: upload a new version and view version history (`document_versions`).
3. Document routing between sections/divisions/sectors with a received/acted timeline, Sector Head approval for external routing, and a printable QR tracking slip for both documents and tasks.
4. Digital logbook view (daily incoming/outgoing register) and logbook integration settings.
5. Link documents to PAP / activity / task (`document_links`). Record access (`document_access_logs`).
6. Race-free code generation (DB lock or sequence table). Upload to Drive only after the DB record commits, with cleanup on failure.
7. Global search across tasks, documents and PAPs by code, title or QR token.

### Phase 5: Reports and PAP monitoring

1. PAP edit/archive, a status lifecycle with Sector Head approval, PAP assignments to divisions, and budget allocations per fund source.
2. Reports: activity monitoring, task completion, overdue tasks and budget utilization, all role-scoped, with PDF and Excel export. Re-enable the sidebar link.
3. Analytics screen: division performance, completion trends, average review turnaround.
4. Overdue and due-soon reminders through the Laravel scheduler, with a queue worker for notifications and optional email.
5. System-wide audit log (model events on config and operational data, login events) with a filterable viewer for System Administrator.
6. Feature tests for the workflow engine, routing, authorization scopes and report figures.
