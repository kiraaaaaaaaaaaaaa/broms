# Permissions map

Who can do what in BROMS, and where each permission is checked. Roles are
edited in **Settings › Access › Roles & permissions**; this page is the
reference for IT and developers.

## Ground rules

- **Administrators pass every check.** `Super Administrator` and
  `System Administrator` (`App\Support\Roles::ADMIN`) are allowed everything
  through `Gate::before` in `AppServiceProvider`. The seeders also give them
  every permission so the Roles screen shows it.
- **Never rename a permission.** Grants are stored by permission id in
  `permission_role`; a renamed or removed name silently takes access away.
  Add a new permission instead (see *Adding a permission* below).
- **Every permission is a gate.** Each name is listed in
  `AppServiceProvider::PERMISSION_GATES` and resolves to
  `$user->hasPermissionTo($name)`. Routes use `->middleware('can:name')`,
  views use `@can` / `$user->can()`, the sidebar (`App\Support\Navigation`)
  hides an entry when its permission is missing. A **Settings** entry also
  needs at least one add/edit permission for that page: someone with only
  the `.view` permission can still open the page by its address, but it is
  not in their sidebar (so heads are not shown read-only reference pages).
- **Permissions are the first gate, not the only one.** PAPs, activities,
  tasks and documents are also limited by *scope* (sector / division /
  section, assignment, reviewer) in `App\Services\PapScope`, the policies
  under `app/Policies` and the controllers. Holding `paps.view` lets a person
  open the PAP list; it does not show PAPs outside their office.

## Default roles

From `database/seeders/RoleSeeder.php` (fresh installs; existing databases
keep whatever was changed in the Roles screen).

| Role | Gets |
| --- | --- |
| Super Administrator, System Administrator | Everything (`*`), plus the `Gate::before` bypass |
| Sector Head | Reference view set¹, `user-management.view`, all `paps.*`, all `activities.*`, all `tasks.*`, all `documents.*`, `reports.view`, `audit.view` |
| Division Head | Same as Sector Head except `paps.delete` |
| Supervisor | Reference view set¹, `paps.view`, `activities.view/create/update`, `tasks.view/create/update/review`, all `documents.*`, `reports.view` |
| Staff | `paps.view`, `activities.view`, `tasks.view/create`, `documents.view/create` |
| Reviewer | `paps.view`, `activities.view`, `tasks.view/review`, `documents.view` |

¹ Reference view set: `organization-management.view`,
`fiscal-year-management.view`, `fund-sources.view`, `programs.view`,
`outputs.view`, `workflow-templates.view`.

## Permission by permission

### Settings › Access

| Permission | Allows | Checked at |
| --- | --- | --- |
| `user-management.view` | Open the Users list | `users.index` |
| `user-management.create` | Add user accounts | `users.store` |
| `user-management.update` | Edit user accounts | `users.update` |
| `user-management.status` | Activate / deactivate accounts | `users.toggle-status` |
| `role-management.view` | Open Roles & permissions | `roles.index` |
| `role-management.create` | Add roles | `roles.store` |
| `role-management.update` | Edit roles and tick permissions | `roles.update` |
| `role-management.delete` | Delete custom roles | `roles.destroy` |
| `google-drive.manage` | Connect Google Drive, manage folders | `google.drive.*` |

### Settings › Setup

| Permission | Allows | Checked at |
| --- | --- | --- |
| `organization-management.view` | Open Offices & divisions | `organization.index` |
| `organization-management.create` | Add sectors, divisions, sections, positions | `organization.*.store` |
| `organization-management.update` | Edit / (de)activate organisation records, **and** today also every change on Fiscal years, Fund sources, Programs, Outputs and Review workflows² | `organization.*.update`, `organization.status`, `fiscal-years.store/update/activate/close`, `fund-sources.store/update/toggle-status`, `programs.store/update/toggle-status`, `programs.outputs.store/update/toggle-status`, `workflow-templates.*` (all writes) |
| `fiscal-year-management.view` | Open Fiscal years | `fiscal-years.index` |
| `fund-sources.view` | Open Fund sources | `fund-sources.index` |
| `programs.view` | Open Programs (and a program's outputs) | `programs.index`, `programs.outputs.index` |
| `outputs.view` | Open a program's outputs | `programs.outputs.index` |
| `outputs.create` | Add outputs (also needs `organization-management.update`) | `programs.outputs.store` |
| `outputs.update` | Edit / (de)activate outputs (also needs `organization-management.update`) | `programs.outputs.update`, `programs.outputs.toggle-status` |
| `workflow-templates.view` | Open Review workflows | `workflow-templates.index` |
| **`task-types.view`** | Open Task types (in the sidebar only together with create or update) | `task-types.index` |
| **`task-types.create`** | Add task types ("Add task type" button) | `task-types.store` |
| **`task-types.update`** | Edit and deactivate task types (row buttons); "Create workflow for this type"; "Use this workflow for all future … tasks" on the task form | `task-types.update`, `task-types.destroy`, `TaskWorkflowCatalog::canEditTaskTypes` |

² `fiscal-year-management.create/update`, `fund-sources.create/update`,
`programs.create/update` and `workflow-templates.create/update/delete/activate`
exist and can be ticked, but the write routes still check
`organization-management.update`. They are kept (not renamed) so stored grants
stay valid; moving each screen to its own permission is a separate change.

**Task types** (added in Step 13, migration
`2026_11_19_000310_add_task_type_permissions`, seeder
`TaskTypePermissionSeeder`): before this change every Task types action
checked `organization-management.create`. The migration gives all three new
permissions to every role that held `organization-management.create`, so no
one lost access; after that they can be granted separately (for example
`task-types.view` alone for someone who should only read the list).

### Settings › System

| Permission | Allows | Checked at |
| --- | --- | --- |
| `system.manage` | System mode (Demo / Production), Numbering (control number formats), the first-time setup wizard, and typing or changing a PAP code by hand | `system.*` (incl. `system.numbering.update`), `setup.*`, `EnsureSystemReady` middleware, `PapController` |

### Settings › Access › Act as another user

| Permission | Allows | Checked at |
| --- | --- | --- |
| `users.impersonate` | "Act as…" another user (user menu, Users list) and Settings › Access › Act-as history. Works only for Super / System Administrators who hold it; nobody can act as an administrator, an inactive account or themselves | gates `users.impersonate` and `impersonate(User $target)` (not bypassed by `Gate::before`), `impersonate.*`, `lookup.users?impersonatable=1`, `HandleImpersonation` middleware |

Migration `2026_11_21_000410_add_users_impersonate_permission` grants it to
both administrator roles; `PermissionSeeder` + `RoleSeeder` do the same on a
fresh database. While acting, the route middleware `not-impersonating`
blocks the profile and password, the tour reset, notifications' read state,
device (push) notifications, System settings and the setup wizard, users
and roles, Google sign-in / Drive connection and starting another act-as.
Every audit row written while acting (`task_activity_logs`,
`task_routing_logs`, `document_access_logs`, `budget_audit_logs`,
`task_comments`) stores the administrator in `acting_by`; document routing
stamps store it per stamp (`routed_acting_by`, `received_acting_by`,
`acted_acting_by`, `released_acting_by` on `document_routings`); task and
document notifications sent while acting carry `acting_by` /
`acting_by_name` in their data and say "Done by … while acting as this
person." Visits are listed in `impersonation_logs`; a visit nobody stopped
(browser closed) is ended as "Stopped after no activity" by the scheduled
`bro360:close-stale-impersonations` command (every 15 minutes), when acting
starts, and when Act-as history is opened.

### Plans & work

| Permission | Allows | Checked at |
| --- | --- | --- |
| `paps.view` | Open PAPs (within scope) | `paps.index`, `paps.show`, search, lookups, reports |
| `paps.create` | Add PAPs | `paps.store` |
| `paps.update` | Edit PAPs, budget allocations and transactions | `paps.edit/update`, `paps.budget-*` |
| `paps.delete` | Delete PAPs | `paps.destroy` |
| `activities.view` | Open activities | `activities.index`, `activities.show` |
| `activities.create` | Add activities | `activities.create/store` |
| `activities.update` | Edit activities | `activities.edit/update` |
| `activities.delete` | Delete activities | `activities.destroy` |
| `tasks.view` | See task lists (All tasks) | `Navigation`, `LookupController` |
| `tasks.create` | Create tasks, submit outputs | `TaskController::create/store` |
| `tasks.update` | Edit and reassign tasks | `TaskController`, assignee lookup |
| `tasks.delete` | Delete tasks | `TaskController::destroy` |
| `tasks.review` | Review, return and complete routed tasks ("Waiting for my review") | `my-work.reviews`, review actions |
| **`calendar.manage`** | Add, edit, move (drag / resize) and delete office calendar entries (holidays, meetings, deadlines…) on the Calendar page; Settings › Setup › Office calendar; sees every entry whatever its audience | `calendar-entries.*` (`can:calendar.manage`), `CalendarEventPolicy`, `CalendarController` (Add button, date click, drag), `Navigation` |

**Office calendar entries** (migration
`2026_11_21_000210_add_calendar_manage_permission`, seeder
`CalendarPermissionSeeder`): granted to Super Administrator and System
Administrator; tick it in Roles & permissions to give it to another role.
Seeing entries needs no permission: everyone who can open the Calendar sees
the entries for Everyone, their own sector and their own division
(`CalendarEvent::visibleTo`). The Calendar menu entry also shows for someone
whose only calendar permission is `calendar.manage`.

**Dark mode** needs no permission: every signed-in user can choose it, and
it only changes their own account (`users.theme`, `profile.theme`). While an
administrator acts as someone, it changes only the administrator's screen.

### Records and reports

| Permission | Allows | Checked at |
| --- | --- | --- |
| `documents.view` | Open Documents (within scope) | every `documents.*` route, `DocumentPolicy` |
| `documents.create` | Register / upload documents | `documents.store`, `DocumentPolicy` |
| `documents.update` | Edit details, new versions, closed documents | `DocumentPolicy` |
| `documents.delete` | Delete documents not yet routed | `DocumentPolicy` |
| `reports.view` | Open and export reports | `reports.index`, `reports.generate` |
| `audit.view` | View audit and activity logs | gate only (granted to heads) |

## Adding a permission

1. Add it to a `*PermissionSeeder` (or a new one called from
   `DatabaseSeeder` before `RoleSeeder`) with a plain-language description;
   the description is what admins read on the Roles screen.
2. Add an **additive** migration that inserts it with `updateOrInsert` and
   grants it with `insertOrIgnore` to the roles that should keep today's
   access (see `2026_11_19_000310_add_task_type_permissions.php`). Never
   delete or rename existing rows.
3. List it in `AppServiceProvider::PERMISSION_GATES`.
4. Check it on the route (`can:`), in the view (`@can`) and, for a sidebar
   entry, in `App\Support\Navigation`.
5. Add it to this page and cover it with a feature test.
