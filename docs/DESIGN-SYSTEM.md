# BROMS design system

One set of tokens, classes and Blade components for every page. If a page needs
something that is not here, add it here (and to `public/css/components.css`) instead of
inventing a module-specific variant.

- Stylesheets, in cascade order (`resources/views/partials/core-styles.blade.php`):
  - `public/css/base.css`: tokens (the single `:root` block), reset, global element styles.
  - `public/css/legacy.css`: older page and module rules, kept only while a view, script or
    app class still uses their classes. Do not add to it.
  - `public/css/components.css`: the **DESIGN SYSTEM** classes and components, plus pieces
    several modules share (progress bar `.rpt-bar`, skip link, calendar frame, notification
    list). Loads last of the three, so it wins over legacy rules.
  - `public/css/shell.css` (app layout only): frame, sidebar, topbar, notification dropdown,
    user menu, global search and profile pages.
  - A page links only its own module file (e.g. `activities-ui.css`), never another module's.
- Components: `resources/views/components/*.blade.php`.
- Icon map: `config/icons.php`.
- Tests: `tests/Feature/DesignComponentsTest.php`, `tests/Feature/DashboardComponentsTest.php`.

## Assets (self-hosted, work offline on the office LAN)

| What | Where | Version |
|---|---|---|
| Public Sans 400 / 600 / 700 (latin, woff2) | `public/vendor/public-sans/` | `@fontsource/public-sans` 5.2.7 |
| Font Awesome Free (css + woff2) | `public/vendor/fontawesome/` | `@fortawesome/fontawesome-free` 6.7.2 |

Both packages are exact-version `devDependencies` in `package.json`; the files in
`public/vendor` are copies and are committed. To update: bump the version, `npm install`,
copy the same files again, and run the tests (they check that every icon in the map exists).

Layout `<head>` (no CDN):

```blade
<link rel="stylesheet" href="{{ asset('vendor/public-sans/public-sans.css') }}?v={{ @filemtime(public_path('vendor/public-sans/public-sans.css')) }}">
<link rel="stylesheet" href="{{ asset('vendor/fontawesome/css/fontawesome.min.css') }}?v={{ @filemtime(public_path('vendor/fontawesome/css/fontawesome.min.css')) }}">
<link rel="stylesheet" href="{{ asset('vendor/fontawesome/css/solid.min.css') }}?v={{ @filemtime(public_path('vendor/fontawesome/css/solid.min.css')) }}">
@include('partials.core-styles') {{-- base.css, legacy.css, components.css --}}
```

Only the **solid** set is vendored (`fontawesome.min.css`, `solid.min.css`,
`webfonts/fa-solid-900.woff2`). The `regular` and `brands` sets were removed once no view
used them (`SelfHostedAssetsTest` keeps it that way); if a brand mark is ever needed, copy
`brands.min.css` + `fa-brands-400.woff2` from `node_modules/@fortawesome/fontawesome-free`
and load it only on that page.

Third-party scripts are self-hosted the same way, never from a CDN: FullCalendar
(`vendor/fullcalendar/index.global.min.js`, loaded only by the Calendar page) and
Tom Select (`vendor/tom-select/`).

## Tokens

All in the one `:root` block in `base.css`. Use the token, never a literal.

| Group | Tokens |
|---|---|
| Brand | `--green-950` `--green-900` `--green-800` (primary) `--green-700` (focus, links) `--green-100` `--gold` |
| Surfaces | `--bg` `--surface` `--surface-soft` (table head, hover) `--surface-muted` (tags) |
| Text | `--text` `--text-secondary` `--muted` (#5c6b62, AA for small text) |
| Lines | `--border` `--border-soft` `--border-strong` (#8a978f, form controls, 3:1) |
| Semantic | `--success` `--warning` `--danger` `--info` `--neutral`, each with `-soft`; `--warning-line`, `--danger-strong` |
| Status pills | `--st-{success,progress,review,danger,hold,neutral}-{bg,fg,dot}` |
| Space | `--space-1` 4 · `-2` 8 · `-3` 12 · `-4` 16 · `-5` 20 · `-6` 24 · `-7` 32 · `-8` 40 |
| Radius | `--radius-sm` 7 · `--radius-md` 10 · `--radius-lg` 14 · `--radius-pill` |
| Shadow | `--shadow-sm` (raised) · `--shadow-md` (menus) · `--shadow-lg` (dialogs) |
| Type | `--font-sans` (Public Sans) · `--font-mono` · `--fs-xs` 11.5 … `--fs-3xl` 30 |
| Controls | `--control-h` 36 · `--control-h-sm` 30 · `--focus-ring` |

Font weights: **400** (body), **600** (labels, emphasis), **700** (headings, figures). No
other weights; the font files only exist for these three.

Breakpoints (media queries cannot use custom properties): **1200 / 900 / 600 / 420** px.

Module token sets are aliases of the global tokens: `--dash-*`, `--p1-*` and the older
`--primary`, `--text-primary`, `--text-muted`, `--surface-secondary` live in the `:root`
block of `base.css` (the old `--pap-*` set was removed with the unused PAP detail rules). `--doc-*` (`documents.css`), `--pm-*`
(`pap-monitoring.css`), `--rpt-*` (`reports.css`) and `--mw-*` (`my-work.css`) still have
their own blocks with literal values; their owners should turn them into aliases of the
tokens above (or drop them).

## Icons

**One icon set: Font Awesome 6 Free, solid, through `<x-icon>`.** No Unicode glyphs
(✓ ✕ ▸ …), no emoji, no inline SVG icons, no `fa-regular` in new code.

```blade
<x-icon concept="edit" />                              {{-- pen; decorative, aria-hidden --}}
<x-icon name="anchor" />                               {{-- one-off FA name, no "fa-" --}}
<button type="button" class="btn btn--icon btn--sm" aria-label="Edit PAP-T-001">
    <x-icon concept="edit" />
</button>
<a href="..." class="btn btn--icon"><x-icon concept="print" label="Print routing slip" /></a>
```

- Always renders `<i class="fa-solid fa-{name} fa-fw" aria-hidden="true">`.
- Icon next to text: decorative, nothing else to do.
- Icon-only control: give the control an `aria-label`, or pass `label` (renders a
  `visually-hidden` span). Never ship an icon-only button without one.
- Prefer `concept`: one meaning, one icon. A repeated one-off name becomes a new concept in
  `config/icons.php` (and in the table below).

### Icon map (`config/icons.php`)

#### Modules

| Concept | Icon |
|---|---|
| `dashboard` | `gauge-high` |
| `my-work` | `briefcase` |
| `action-center` | `list-check` |
| `notifications` | `bell` |
| `paps` | `clipboard-list` |
| `activities` | `bars-progress` |
| `tasks` | `square-check` |
| `my-tasks` | `user-check` |
| `my-reviews` | `clipboard-check` |
| `calendar` | `calendar-days` |
| `reports` | `chart-column` |
| `documents` | `folder-open` |
| `incoming` | `file-import` |
| `outgoing` | `file-export` |
| `digital` | `laptop-file` |
| `fiscal-years` | `calendar` |
| `organization` | `sitemap` |
| `sector` | `building` |
| `division` | `building-user` |
| `section` | `people-group` |
| `position` | `id-badge` |
| `users` | `users` |
| `roles` | `user-shield` |
| `workflow-templates` | `diagram-project` |
| `task-types` | `tags` |
| `programs` | `folder-tree` |
| `outputs` | `bullseye` |
| `fund-sources` | `wallet` |
| `budget` | `peso-sign` |
| `google-drive` | `cloud` |
| `audit` | `clock-rotate-left` |
| `search` | `magnifying-glass` |
| `profile` | `circle-user` |
| `settings` | `gear` |

#### Actions

| Concept | Icon |
|---|---|
| `add` | `plus` |
| `create` | `plus` |
| `edit` | `pen` |
| `delete` | `trash-can` |
| `restore` | `trash-arrow-up` |
| `save` | `floppy-disk` |
| `cancel` | `xmark` |
| `close` | `xmark` |
| `dismiss` | `xmark` |
| `view` | `eye` |
| `filter` | `filter` |
| `apply` | `check` |
| `reset` | `rotate-left` |
| `refresh` | `arrows-rotate` |
| `download` | `download` |
| `upload` | `upload` |
| `export` | `file-export` |
| `csv` | `file-csv` |
| `print` | `print` |
| `copy` | `copy` |
| `link` | `link` |
| `external` | `arrow-up-right-from-square` |
| `back` | `arrow-left` |
| `next` | `arrow-right` |
| `previous` | `arrow-left` |
| `expand` | `chevron-down` |
| `collapse` | `chevron-up` |
| `more` | `ellipsis` |
| `menu` | `bars` |
| `sign-out` | `arrow-right-from-bracket` |
| `sign-in` | `arrow-right-to-bracket` |
| `archive` | `box-archive` |
| `activate` | `toggle-on` |
| `deactivate` | `toggle-off` |
| `approve` | `check` |
| `reject` | `xmark` |
| `assign` | `user-plus` |
| `reassign` | `user-pen` |
| `password` | `key` |
| `lock` | `lock` |
| `unlock` | `lock-open` |
| `pin` | `thumbtack` |
| `sort` | `sort` |

#### Records

| Concept | Icon |
|---|---|
| `received` | `inbox` |
| `forward` | `share` |
| `route` | `share` |
| `returned` | `reply` |
| `released` | `paper-plane` |
| `submit` | `paper-plane` |
| `acted` | `stamp` |
| `filed` | `box-archive` |
| `dispatched` | `truck-fast` |
| `review` | `clipboard-check` |
| `document` | `file-lines` |
| `task` | `square-check` |
| `pap` | `clipboard-list` |
| `activity` | `bars-progress` |
| `control-number` | `hashtag` |
| `attachment` | `paperclip` |
| `comment` | `comment` |
| `history` | `clock-rotate-left` |
| `person` | `user` |
| `assignee` | `user` |
| `team` | `users` |
| `due` | `calendar-day` |
| `date` | `calendar` |
| `time` | `clock` |
| `location` | `location-dot` |
| `priority` | `flag` |
| `qr` | `qrcode` |
| `workflow` | `diagram-project` |
| `stage` | `list-ol` |
| `money` | `peso-sign` |

#### Feedback

| Concept | Icon |
|---|---|
| `success` | `circle-check` |
| `completed` | `circle-check` |
| `error` | `circle-exclamation` |
| `warning` | `triangle-exclamation` |
| `overdue` | `triangle-exclamation` |
| `info` | `circle-info` |
| `help` | `circle-question` |
| `pending` | `hourglass-half` |
| `in-progress` | `spinner` |
| `on-hold` | `circle-pause` |
| `cancelled` | `circle-xmark` |
| `empty` | `inbox` |
| `loading` | `spinner` |
| `check` | `check` |
| `up` | `arrow-up` |
| `down` | `arrow-down` |

## Components

### `<x-page-header>`: the only page header

The page header title is the page's only `<h1>` (`level` 1–4, default 1); the topbar shows a small module label. Pages without `<x-page-header>` get a fallback header from the layout (`@section('page-title')`, `@section('page-description')`).

```blade
<x-page-header title="PAP-T-001" description="Tax mapping in Cotabato"
               :breadcrumbs="[['PAPs', route('paps.index')], [$pap->code]]">
    <x-slot:meta>
        <x-status kind="state" :status="$pap->is_active" />
        <ul class="page-meta">
            <li><strong>{{ $openTasks }}</strong> <a href="{{ route('tasks.index', ['pap' => $pap->id, 'open' => 1]) }}">open tasks</a></li>
            <li><strong>{{ $overdue }}</strong> overdue</li>
        </ul>
    </x-slot:meta>
    <x-slot:actions>
        @can('paps.update')
            <a href="{{ route('paps.edit', $pap) }}" class="btn btn--secondary"><x-icon concept="edit" /> Edit PAP</a>
        @endcan
    </x-slot:actions>
</x-page-header>
```

- Breadcrumbs: `[label, href]`, `['label' => .., 'href' => ..]` or `['Label' => href]`; the
  last crumb is the current page (`aria-current="page"`, never a link). Crumbs follow the
  hierarchy (PAPs › PAP › Activity), not browser history.
- `meta` slot (or the default slot): status, dates, `page-meta` counts. Counts replace the
  old rows of summary tiles.

### `<x-panel>`

```blade
<x-panel id="linked-documents" title="Linked documents" description="Documents routed with this task.">
    <x-slot:actions><a href="..." class="btn btn--secondary btn--sm"><x-icon concept="link" /> Link document</a></x-slot:actions>
    ...
    <x-slot:footer><a href="...">View all documents</a></x-slot:footer>
</x-panel>
```

`<section class="panel" aria-labelledby>` with an `<h3>` (`level` 2–4). `variant="action"`
(gold left rule: needs the viewer's action) or `variant="muted"` (secondary info). `id` makes
the panel an anchor target (`#linked-documents`).

### `<x-flash>`

Rendered once by the layout. Reads `success`, `status`, `info`, `warning`, `error` (string or
array) and the validation errors. Success/info use `role="status"`, warning/error/validation
use `role="alert"`; each has a Dismiss button (`aria-label="Dismiss message"`). Pages do not
print `session('success')` themselves. `:summary="false"` hides the validation list on a page
that shows every error next to its field.

The layout renders `<x-flash :summary="..."/>` at the top of `<main id="mainContent">`. A page
controls it with a section (or the `$suppressFlash` view variable):

| In the page view | Effect |
| --- | --- |
| `@section('suppress_flash', true)` | No layout flash at all. Use only while the page still prints its own feedback (remove that markup instead when you can). |
| `@section('flash_summary', 'off')` | Session messages still show; the validation summary is hidden because errors are shown next to their fields or in a dialog. |
| `return view('x', ['suppressFlash' => true])` | Same as `suppress_flash`, from the controller. |

Never print `session('success')`, `session('error')` or a `$errors->all()` list in a page as
well as the layout flash: the message would show twice.

Messages present at page load are re-inserted about 100 ms after load (the `@once` script
empties each `.x-flash__body` and restores it), so screen readers announce the live region.

### `<x-confirm>`: confirmation dialog (replaces `confirm()`)

```blade
<x-confirm :action="route('tasks.destroy', $task)" method="DELETE"
           label="Delete" icon="delete"
           confirm-label="Confirm: delete {{ $task->controlNumber() }}"
           description="The task leaves every list. An administrator can restore it." />
```

Pressing the button opens a centred dialog (`public/js/dialog.js`, `BroDialog`): title
("Delete TSK-2026-0005?", from `confirm-label`), the description, Cancel and a coloured
confirm button (`label`). Danger dialogs start on Cancel; Esc or the backdrop cancels; after
confirming, the button shows a spinner and repeat submits are blocked. `tone="secondary"`
uses the warning tone; `type-to-confirm="RESET"` asks the person to type a word first.
Without JavaScript the button submits directly, so the server action must be
permission-checked and, where possible, reversible.

Any form, submit button, link or button can ask the same way with `data-confirm`
(`data-confirm-title`, `-text`, `-tone`, `-button`, `-type`). Script use:
`BroDialog.confirm({...}) → Promise<boolean>`, `BroDialog.alert({...})`,
`BroDialog.toast(message, tone)`. Flash messages also appear as toasts.

### `<x-modal>`: native `<dialog>`

```blade
<button type="button" class="btn btn--primary" data-modal-open="add-fund-source">
    <x-icon concept="add" /> Add fund source
</button>

<x-modal id="add-fund-source" title="Add fund source" :open="$errors->any()">
    <form method="POST" action="{{ route('fund-sources.store') }}" id="add-fund-source-form">
        @csrf
        <div class="field">
            <label for="fs-name">Name<span class="req" aria-hidden="true">*</span></label>
            <input id="fs-name" name="name" value="{{ old('name') }}" required
                   @error('name') aria-invalid="true" aria-describedby="fs-name-error" @enderror>
            @error('name')<p class="field-error" id="fs-name-error"><x-icon concept="error" /> {{ $message }}</p>@enderror
        </div>
    </form>
    <x-slot:footer>
        <button type="button" class="btn btn--secondary" data-modal-close>Cancel</button>
        <button type="submit" class="btn btn--primary" form="add-fund-source-form">Save fund source</button>
    </x-slot:footer>
</x-modal>
```

`showModal()` traps focus, Escape closes, the close button is labelled "Close {title}", focus
returns to the opener, and the first invalid (else `[autofocus]`, else first) field gets focus.
`:open` reopens it after a validation error. Sizes: `sm`, `md` (default), `lg`.

### `<x-status>`

```blade
<x-status :status="$task->status?->name" />            {{-- workflow statuses --}}
<x-status kind="state" :status="$user->is_active" />   {{-- Active / Inactive --}}
<x-status kind="state" status="Draft" />
```

`kind="state"`: Active (success), Inactive (neutral, hollow dot), Open (progress), Locked
(hold), Draft (review), Closed (neutral), Archived (neutral, hollow dot). A boolean renders
Active/Inactive. Never hand-roll another Active/Inactive pill.

### `<x-priority>`

`<x-priority :value="$task->priority" />`: Low and Normal are muted text, High is warning
text with an up arrow, Urgent is a danger outline chip. Blank is "—".

### Existing components

- `<x-empty title body :action icon compact>`: empty states. Say what is empty and the next
  step (a link the viewer is allowed to follow). `icon` takes a concept.
- `<x-money :amount>`: ₱ amounts, negatives in parentheses, tabular figures. Put it in a
  `.num` cell.
- `<x-control-no :value :href label copy>`: control numbers and codes in mono with a copy
  button.

## Buttons

| Class | Use |
|---|---|
| `.btn .btn--primary` | The one main action of the view ("Add PAP", "Save changes"). |
| `.btn` / `.btn--secondary` | Every other action. |
| `.btn--ghost` | Low-emphasis actions in rows and toolbars. |
| `.btn--danger` | Destructive action, outline. Use through `<x-confirm>`. |
| `.btn--danger-solid` | The confirm step of a destructive dialog. |
| `.btn--sm` | In table rows and dense toolbars (30px; default is 36px). |
| `.btn--icon` | Square icon-only button; needs `aria-label`. |

- A link that looks like a button is still an `<a href>`; an action that changes data is a
  `<button>` in a `<form>`.
- Use the BEM names only. The older `.btn-primary`, `.btn-secondary`, `.btn-danger`, `.btn-sm`
  and `.btn-small` aliases were removed in the CSS clean-up (no markup used them).
- Group buttons in `.btn-row`; form footers in `.form-actions` (Cancel, then the primary).

## Tables

```blade
<div class="table-wrap">
  <table class="table">
    <thead><tr><th scope="col">Task</th><th scope="col">Assignee</th><th scope="col" class="num">Amount</th><th scope="col"><span class="visually-hidden">Actions</span></th></tr></thead>
    <tbody>
      <tr>
        <td><a href="{{ route('tasks.show', $task) }}">{{ $task->title }}</a></td>
        <td>{!! $task->assignee ? e($task->assignee->name) : '<span class="nil">Unassigned</span>' !!}</td>
        <td class="num"><x-money :amount="$task->amount" /></td>
        <td class="table__actions">...</td>
      </tr>
    </tbody>
  </table>
</div>
```

- Row navigation is the linked title in the first column. No lone "View" buttons.
- Numbers and money: `.num` (right-aligned, tabular). Empty value: `<span class="nil">—</span>`.
- `.table--compact` for dense lists; `.table__actions` for the trailing action cell.

## Forms

- `.field` wraps label + control + help/error. `.field-grid` lays fields out responsively.
- Required: `<span class="req" aria-hidden="true">*</span>` after the label text **and** the
  `required` attribute on the control.
- Help: `<p class="field-help" id="…">`, referenced by `aria-describedby`.
- Error: `aria-invalid="true"` on the control and `<p class="field-error" id="…">` referenced
  by `aria-describedby`; repopulate with `old()`.
- Controls (`.field input/select/textarea`, `.input`, `.select`, `.textarea`) are 36px with a
  `--border-strong` border. App-wide, every text input, select and textarea gets that border
  colour and a visible focus outline; do not add `outline: none`. `.input--bare` opts out of
  the forced border colour (e.g. a borderless field inside a styled search box).
- Filters: a GET form whose buttons are **Apply** (submit) and **Reset** (a link to the
  unfiltered URL). Filter state lives in the URL (see the link contract).

## Panels, tags, counts

- `.panel` (via `<x-panel>`), `.panel--action`, `.panel--muted`.
- `.tag`: neutral chip for a category (classification, type).
- `.count-badge` (`--warning`, `--danger`): a number next to a nav item or tab.
- `.page-meta`: inline counts under a page header, items can link to the filtered list.

## Copy rules

- Sentence case everywhere: "Add fund source", not "Add Fund Source".
- Buttons are verb + object: "Add PAP", "Save changes", "Route document", "Delete task".
  Not "Submit", "OK", "Yes".
- Hierarchy words: **Sector › Division › Section** (never Office/Unit in the UI).
- "PAPs" in navigation and headings; spell out "Programs, Activities, and Projects" once
  where it needs explaining.
- No eyebrows, tile rows, gradient banners, marketing copy or emoji.
- Feedback says what happened: "PAP-T-001 saved.", "TSK-2026-0012 returned to Ana Reyes."
- No native `confirm()`, `alert()` or `prompt()`: use `<x-confirm>`, `<x-modal>`, `<x-flash>`.

## Empty values and dates

- Missing value: "—" (`<span class="nil">—</span>`). Missing person: "Unassigned".
- Lists with no rows: `<x-empty>` with what is empty and the next action.
- Dates: `$date->display()` → `3 Nov 2026`; `$date->displayTime()` → `3 Nov 2026, 2:05 PM`.
  Null-safe: `{{ $task->due_date?->display() ?? '—' }}`. Registered in
  `AppServiceProvider` for `Illuminate\Support\Carbon`, `Carbon\Carbon` and
  `Carbon\CarbonImmutable`. No other display formats in views (`<input type="date">` values
  still use `Y-m-d`).

## Links

Every clickable element has a valid, permission-aware `href` (or a real handler on a
`<button>`). No `href="#"`, no `javascript:`, no `onclick` on non-focusable elements. Wrap
links to gated pages in the same `@can` as the route middleware.

### Link contract (query parameters every track uses)

| List | URL |
|---|---|
| Tasks | `/tasks?search=&status=&assignee=&pap=&division=&open=1&overdue=1` |
| Activities | `/activities?search=&pap=&status=&quarter=` |
| Documents | `/documents?classification=&status=overdue\|open\|…&search=` |
| Users | `/users?status=&role_id=none` |
| Reports | `/reports?division_id=` |

Back/breadcrumb origin: `?from=pap:{id}|activity:{id}|my-tasks|action-center|calendar|report:{type}`,
whitelisted and resolved server-side.
