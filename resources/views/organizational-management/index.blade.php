@extends('layouts.app')

@section('title', 'Organization')
@section('page-title', 'Organization')
{{-- Field errors are shown inside the dialog that was submitted. --}}
@section('flash_summary', 'off')

@push('styles')
<link rel="stylesheet" href="{{ asset('css/admin-ui.css') }}?v={{ @filemtime(public_path('css/admin-ui.css')) }}">
@endpush

@php
    $me = auth()->user();
    $canCreate = $me->can('organization-management.create');
    $canUpdate = $me->can('organization-management.update');
    $canUsers = $me->can('user-management.view');
    $filtered = $search !== '' || $status !== 'all';

    // Each table has its own rows-per-page key; the choices stay when
    // filters change, filters are reset or tabs are switched.
    $perPageKeys = ['offices_per_page', 'divisions_per_page', 'units_per_page', 'positions_per_page'];
    $keptPerPage = collect($perPageKeys)
        ->mapWithKeys(fn ($key) => [$key => request()->query($key)])
        ->filter(fn ($value) => is_string($value) && ctype_digit($value))
        ->all();

    // Query kept when switching tabs (no page numbers).
    $keep = array_merge(
        array_filter(['search' => $search !== '' ? $search : null, 'status' => $status !== 'all' ? $status : null]),
        $keptPerPage,
    );
    $tabUrl = fn (string $t) => route('organization.index', array_merge($keep, ['tab' => $t]));

    $tabs = [
        'sectors' => ['label' => 'Sectors', 'icon' => 'sector', 'count' => $counts['offices'], 'active' => $activeCounts['offices'], 'noun' => 'sector'],
        'divisions' => ['label' => 'Divisions', 'icon' => 'division', 'count' => $counts['divisions'], 'active' => $activeCounts['divisions'], 'noun' => 'division'],
        'sections' => ['label' => 'Sections', 'icon' => 'section', 'count' => $counts['units'], 'active' => $activeCounts['units'], 'noun' => 'section'],
        'positions' => ['label' => 'Positions', 'icon' => 'position', 'count' => $counts['positions'], 'active' => $activeCounts['positions'], 'noun' => 'position'],
    ];

    $sectorOptions = $officeOptions->pluck('name', 'id')->all();
    $divisionSelect = $divisionOptions->pluck('name', 'id')->all();
    $sectionSelect = $unitOptions->pluck('name', 'id')->all();

    // Add / edit dialogs: [dialog id => [title, store route, update route name, fields]]
    $kinds = [
        'sector' => [
            'title' => 'sector', 'store' => 'organization.offices.store', 'update' => 'organization.offices.update',
            'fields' => [
                ['name' => 'name', 'label' => 'Name', 'required' => true, 'attrs' => ['maxlength' => 180, 'autocomplete' => 'off']],
                ['name' => 'code', 'label' => 'Code', 'help' => 'Optional. A short unique code, for example ROS.', 'attrs' => ['maxlength' => 50, 'autocomplete' => 'off']],
                ['name' => 'description', 'label' => 'Description', 'type' => 'textarea'],
            ],
        ],
        'division' => [
            'title' => 'division', 'store' => 'organization.divisions.store', 'update' => 'organization.divisions.update',
            'fields' => [
                ['name' => 'office_id', 'label' => 'Sector', 'type' => 'select', 'options' => $sectorOptions, 'empty' => 'No sector', 'attrs' => ['data-searchable' => true]],
                ['name' => 'name', 'label' => 'Name', 'required' => true, 'attrs' => ['maxlength' => 180, 'autocomplete' => 'off']],
                ['name' => 'code', 'label' => 'Code', 'help' => 'Optional. A short unique code, for example ROD.', 'attrs' => ['maxlength' => 50, 'autocomplete' => 'off']],
                ['name' => 'description', 'label' => 'Description', 'type' => 'textarea'],
            ],
        ],
        'section' => [
            'title' => 'section', 'store' => 'organization.units.store', 'update' => 'organization.units.update',
            'fields' => [
                ['name' => 'division_id', 'label' => 'Division', 'type' => 'select', 'options' => $divisionSelect, 'empty' => 'No division', 'attrs' => ['data-searchable' => true]],
                ['name' => 'parent_id', 'label' => 'Parent section', 'type' => 'select', 'options' => $sectionSelect, 'empty' => 'None (top level)', 'help' => 'Only for a section inside another section. It must be in the same division.', 'attrs' => ['data-searchable' => true]],
                ['name' => 'name', 'label' => 'Name', 'required' => true, 'attrs' => ['maxlength' => 180, 'autocomplete' => 'off']],
                ['name' => 'unit_type', 'label' => 'Type', 'help' => 'Optional, for example Section or Unit.', 'attrs' => ['maxlength' => 80, 'autocomplete' => 'off']],
                ['name' => 'description', 'label' => 'Description', 'type' => 'textarea'],
            ],
        ],
        'position' => [
            'title' => 'position', 'store' => 'organization.positions.store', 'update' => 'organization.positions.update',
            'fields' => [
                ['name' => 'title', 'label' => 'Title', 'required' => true, 'attrs' => ['maxlength' => 180, 'autocomplete' => 'off']],
                ['name' => 'salary_grade', 'label' => 'Salary grade', 'help' => 'Optional, for example SG 18.', 'attrs' => ['maxlength' => 30, 'autocomplete' => 'off']],
            ],
        ],
    ];

    $firstRecord = [
        'sector' => $offices->first(),
        'division' => $divisions->first(),
        'section' => $units->first(),
        'position' => $positions->first(),
    ];
@endphp

@section('content')
<div class="admin-page">

    <x-page-header title="Organization structure"/>

    <x-filter-bar :action="route('organization.index')" label="Filter organization records" id="org-filter"
                  search="Name, code or title" :filtered="$filtered"
                  :keep="$perPageKeys" :reset-url="route('organization.index', array_merge($keptPerPage, ['tab' => $tab]))"
                  data-org-filter>
        <input type="hidden" name="tab" value="{{ $tab }}" data-tab-input>
        <div class="field">
            <label for="org-filter-status">Status</label>
            <select id="org-filter-status" name="status">
                <option value="">All statuses</option>
                <option value="active" @selected($status === 'active')>Active</option>
                <option value="inactive" @selected($status === 'inactive')>Inactive</option>
            </select>
        </div>
    </x-filter-bar>

    <div class="tabs" role="tablist" aria-label="Organization records" data-tabs>
        @foreach($tabs as $key => $meta)
            <a href="{{ $tabUrl($key) }}"
               class="tabs__tab"
               role="tab"
               id="org-tab-{{ $key }}"
               aria-controls="org-panel-{{ $key }}"
               aria-selected="{{ $tab === $key ? 'true' : 'false' }}"
               tabindex="{{ $tab === $key ? '0' : '-1' }}"
               data-tab="{{ $key }}">
                <x-icon :concept="$meta['icon']" /> {{ $meta['label'] }}
                <span class="count-badge">{{ number_format($meta['count']) }}</span>
            </a>
        @endforeach
    </div>

    {{-- SECTORS --}}
    <section class="tab-panel" role="tabpanel" id="org-panel-sectors" aria-labelledby="org-tab-sectors" tabindex="0" @if($tab !== 'sectors') hidden @endif>
        <x-panel title="Sectors" :description="number_format($counts['offices']) . ' ' . \Illuminate\Support\Str::plural('sector', $counts['offices']) . ', ' . number_format($activeCounts['offices']) . ' active.'">
            @if($canCreate)
                <x-slot:actions>
                    <button type="button" class="btn btn--primary btn--sm" data-modal-open="add-sector"><x-icon concept="add" /> Add sector</button>
                </x-slot:actions>
            @endif
            @if($offices->isEmpty())
                <x-empty compact icon="sector" :title="$filtered ? 'No sectors match these filters' : 'No sectors yet'" :body="$filtered ? 'Change the search or status, or reset the filters.' : 'Add the sectors of BRO first; divisions belong to a sector.'" />
            @else
                <div class="table-toolbar">
                    <x-column-toggle for="org-sectors" />
                </div>
                <div class="table-wrap">
                    <table class="table" data-table-id="org-sectors" data-col-toggle>
                        <thead>
                            <tr>
                                <th scope="col" data-col="name" data-col-required>Sector</th>
                                <th scope="col" data-col="code">Code</th>
                                <th scope="col" class="num" data-col="divisions" data-col-priority="low">Divisions</th>
                                <th scope="col" class="num" data-col="people">People</th>
                                <th scope="col" data-col="status">Status</th>
                                @if($canUpdate)<th scope="col" data-col="actions" data-col-label="Actions" data-col-required><span class="visually-hidden">Actions</span></th>@endif
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($offices as $office)
                                <tr>
                                    <th scope="row">
                                        <span class="cell-title">{{ $office->name }}</span>
                                        @if($office->description)<span class="cell-sub" title="{{ $office->description }}">{{ $office->description }}</span>@endif
                                    </th>
                                    <td>{!! $office->code ? '<span class="code">' . e($office->code) . '</span>' : '<span class="nil">—</span>' !!}</td>
                                    <td class="num">{{ number_format($office->divisions_count) }}</td>
                                    <td class="num">{{ number_format($office->users_count) }}</td>
                                    <td><x-status kind="state" :status="(bool) $office->is_active" /></td>
                                    @if($canUpdate)
                                        <td class="table__actions">
                                            <div class="btn-row" role="group" aria-label="Actions for {{ $office->name }}">
                                                <button type="button" class="btn btn--secondary btn--sm" data-modal-open="edit-sector"
                                                        data-action="{{ route('organization.offices.update', $office) }}"
                                                        data-record="{{ json_encode(['record_id' => $office->id, 'name' => $office->name, 'code' => $office->code, 'description' => $office->description, '_label' => $office->name]) }}">
                                                    <x-icon concept="edit" /> Edit<span class="visually-hidden"> {{ $office->name }}</span>
                                                </button>
                                                @include('organizational-management.partials.status-toggle', [
                                                    'action' => route('organization.status', ['type' => 'office', 'id' => $office->id]),
                                                    'method' => 'PATCH',
                                                    'active' => $office->is_active,
                                                    'name' => $office->name,
                                                    'effect' => 'It will no longer be offered when people and divisions are assigned.',
                                                ])
                                            </div>
                                        </td>
                                    @endif
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <x-pagination :paginator="$offices" per-page-key="offices_per_page" label="sectors" :extra="['tab' => 'sectors']" />
            @endif
        </x-panel>
    </section>

    {{-- DIVISIONS --}}
    <section class="tab-panel" role="tabpanel" id="org-panel-divisions" aria-labelledby="org-tab-divisions" tabindex="0" @if($tab !== 'divisions') hidden @endif>
        <x-panel title="Divisions" :description="number_format($counts['divisions']) . ' ' . \Illuminate\Support\Str::plural('division', $counts['divisions']) . ', ' . number_format($activeCounts['divisions']) . ' active.'">
            @if($canCreate)
                <x-slot:actions>
                    <button type="button" class="btn btn--primary btn--sm" data-modal-open="add-division"><x-icon concept="add" /> Add division</button>
                </x-slot:actions>
            @endif
            @if($divisions->isEmpty())
                <x-empty compact icon="division" :title="$filtered ? 'No divisions match these filters' : 'No divisions yet'" :body="$filtered ? 'Change the search or status, or reset the filters.' : 'Add a division under its sector.'" />
            @else
                <div class="table-toolbar">
                    <x-column-toggle for="org-divisions" />
                </div>
                <div class="table-wrap">
                    <table class="table" data-table-id="org-divisions" data-col-toggle>
                        <thead>
                            <tr>
                                <th scope="col" data-col="name" data-col-required>Division</th>
                                <th scope="col" data-col="code" data-col-priority="low">Code</th>
                                <th scope="col" data-col="sector">Sector</th>
                                <th scope="col" class="num" data-col="sections" data-col-priority="low">Sections</th>
                                <th scope="col" class="num" data-col="people">People</th>
                                <th scope="col" data-col="status">Status</th>
                                @if($canUpdate)<th scope="col" data-col="actions" data-col-label="Actions" data-col-required><span class="visually-hidden">Actions</span></th>@endif
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($divisions as $division)
                                <tr>
                                    <th scope="row">
                                        <span class="cell-title">{{ $division->name }}</span>
                                        @if($division->description)<span class="cell-sub" title="{{ $division->description }}">{{ $division->description }}</span>@endif
                                    </th>
                                    <td>{!! $division->code ? '<span class="code">' . e($division->code) . '</span>' : '<span class="nil">—</span>' !!}</td>
                                    <td>{!! $division->office ? e($division->office->name) : '<span class="nil">—</span>' !!}</td>
                                    <td class="num">{{ number_format($division->organizational_units_count) }}</td>
                                    <td class="num">
                                        @if($canUsers && $division->users_count > 0)
                                            <a href="{{ route('users.index', ['division_id' => $division->id]) }}" aria-label="{{ $division->users_count }} {{ \Illuminate\Support\Str::plural('person', $division->users_count) }} in {{ $division->name }}">{{ number_format($division->users_count) }}</a>
                                        @else
                                            {{ number_format($division->users_count) }}
                                        @endif
                                    </td>
                                    <td><x-status kind="state" :status="(bool) $division->is_active" /></td>
                                    @if($canUpdate)
                                        <td class="table__actions">
                                            <div class="btn-row" role="group" aria-label="Actions for {{ $division->name }}">
                                                <button type="button" class="btn btn--secondary btn--sm" data-modal-open="edit-division"
                                                        data-action="{{ route('organization.divisions.update', $division) }}"
                                                        data-record="{{ json_encode(['record_id' => $division->id, 'office_id' => $division->office_id, 'name' => $division->name, 'code' => $division->code, 'description' => $division->description, '_label' => $division->name]) }}">
                                                    <x-icon concept="edit" /> Edit<span class="visually-hidden"> {{ $division->name }}</span>
                                                </button>
                                                @include('organizational-management.partials.status-toggle', [
                                                    'action' => route('organization.status', ['type' => 'division', 'id' => $division->id]),
                                                    'method' => 'PATCH',
                                                    'active' => $division->is_active,
                                                    'name' => $division->name,
                                                    'effect' => 'It will no longer be offered for PAPs, routing or new assignments.',
                                                ])
                                            </div>
                                        </td>
                                    @endif
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <x-pagination :paginator="$divisions" per-page-key="divisions_per_page" label="divisions" :extra="['tab' => 'divisions']" />
            @endif
        </x-panel>
    </section>

    {{-- SECTIONS --}}
    <section class="tab-panel" role="tabpanel" id="org-panel-sections" aria-labelledby="org-tab-sections" tabindex="0" @if($tab !== 'sections') hidden @endif>
        <x-panel title="Sections" :description="number_format($counts['units']) . ' ' . \Illuminate\Support\Str::plural('section', $counts['units']) . ', ' . number_format($activeCounts['units']) . ' active.'">
            @if($canCreate)
                <x-slot:actions>
                    <button type="button" class="btn btn--primary btn--sm" data-modal-open="add-section"><x-icon concept="add" /> Add section</button>
                </x-slot:actions>
            @endif
            @if($units->isEmpty())
                <x-empty compact icon="section" :title="$filtered ? 'No sections match these filters' : 'No sections yet'" :body="$filtered ? 'Change the search or status, or reset the filters.' : 'Add a section under its division.'" />
            @else
                <div class="table-toolbar">
                    <x-column-toggle for="org-sections" />
                </div>
                <div class="table-wrap">
                    <table class="table" data-table-id="org-sections" data-col-toggle>
                        <thead>
                            <tr>
                                <th scope="col" data-col="name" data-col-required>Section</th>
                                <th scope="col" data-col="type" data-col-priority="low">Type</th>
                                <th scope="col" data-col="division">Division</th>
                                <th scope="col" data-col="parent" data-col-priority="low">Parent section</th>
                                <th scope="col" class="num" data-col="people">People</th>
                                <th scope="col" data-col="status">Status</th>
                                @if($canUpdate)<th scope="col" data-col="actions" data-col-label="Actions" data-col-required><span class="visually-hidden">Actions</span></th>@endif
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($units as $unit)
                                <tr>
                                    <th scope="row">
                                        <span class="cell-title">{{ $unit->name }}</span>
                                        @if($unit->description)<span class="cell-sub" title="{{ $unit->description }}">{{ $unit->description }}</span>@endif
                                    </th>
                                    <td>{!! $unit->unit_type ? e($unit->unit_type) : '<span class="nil">—</span>' !!}</td>
                                    <td>
                                        @if($unit->division)
                                            {{ $unit->division->name }}
                                            @if($unit->division->office)<span class="cell-sub">{{ $unit->division->office->name }}</span>@endif
                                        @else
                                            <span class="nil">—</span>
                                        @endif
                                    </td>
                                    <td>{!! $unit->parent ? e($unit->parent->name) : '<span class="nil">—</span>' !!}</td>
                                    <td class="num">{{ number_format($unit->users_count) }}</td>
                                    <td><x-status kind="state" :status="(bool) $unit->is_active" /></td>
                                    @if($canUpdate)
                                        <td class="table__actions">
                                            <div class="btn-row" role="group" aria-label="Actions for {{ $unit->name }}">
                                                <button type="button" class="btn btn--secondary btn--sm" data-modal-open="edit-section"
                                                        data-action="{{ route('organization.units.update', $unit) }}"
                                                        data-record="{{ json_encode(['record_id' => $unit->id, 'division_id' => $unit->division_id, 'parent_id' => $unit->parent_id, 'name' => $unit->name, 'unit_type' => $unit->unit_type, 'description' => $unit->description, '_label' => $unit->name]) }}">
                                                    <x-icon concept="edit" /> Edit<span class="visually-hidden"> {{ $unit->name }}</span>
                                                </button>
                                                @include('organizational-management.partials.status-toggle', [
                                                    'action' => route('organization.status', ['type' => 'unit', 'id' => $unit->id]),
                                                    'method' => 'PATCH',
                                                    'active' => $unit->is_active,
                                                    'name' => $unit->name,
                                                    'effect' => 'It will no longer be offered when people are assigned.',
                                                ])
                                            </div>
                                        </td>
                                    @endif
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <x-pagination :paginator="$units" per-page-key="units_per_page" label="sections" :extra="['tab' => 'sections']" />
            @endif
        </x-panel>
    </section>

    {{-- POSITIONS --}}
    <section class="tab-panel" role="tabpanel" id="org-panel-positions" aria-labelledby="org-tab-positions" tabindex="0" @if($tab !== 'positions') hidden @endif>
        <x-panel title="Positions" :description="number_format($counts['positions']) . ' ' . \Illuminate\Support\Str::plural('position', $counts['positions']) . ', ' . number_format($activeCounts['positions']) . ' active.'">
            @if($canCreate)
                <x-slot:actions>
                    <button type="button" class="btn btn--primary btn--sm" data-modal-open="add-position"><x-icon concept="add" /> Add position</button>
                </x-slot:actions>
            @endif
            @if($positions->isEmpty())
                <x-empty compact icon="position" :title="$filtered ? 'No positions match these filters' : 'No positions yet'" :body="$filtered ? 'Change the search or status, or reset the filters.' : 'Add the position titles people hold.'" />
            @else
                <div class="table-toolbar">
                    <x-column-toggle for="org-positions" />
                </div>
                <div class="table-wrap">
                    <table class="table" data-table-id="org-positions" data-col-toggle>
                        <thead>
                            <tr>
                                <th scope="col" data-col="name" data-col-required>Position</th>
                                <th scope="col" data-col="salary_grade">Salary grade</th>
                                <th scope="col" class="num" data-col="people">People</th>
                                <th scope="col" data-col="status">Status</th>
                                @if($canUpdate)<th scope="col" data-col="actions" data-col-label="Actions" data-col-required><span class="visually-hidden">Actions</span></th>@endif
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($positions as $position)
                                <tr>
                                    <th scope="row"><span class="cell-title">{{ $position->title }}</span></th>
                                    <td>{!! $position->salary_grade ? e($position->salary_grade) : '<span class="nil">—</span>' !!}</td>
                                    <td class="num">{{ number_format($position->users_count) }}</td>
                                    <td><x-status kind="state" :status="(bool) $position->is_active" /></td>
                                    @if($canUpdate)
                                        <td class="table__actions">
                                            <div class="btn-row" role="group" aria-label="Actions for {{ $position->title }}">
                                                <button type="button" class="btn btn--secondary btn--sm" data-modal-open="edit-position"
                                                        data-action="{{ route('organization.positions.update', $position) }}"
                                                        data-record="{{ json_encode(['record_id' => $position->id, 'title' => $position->title, 'salary_grade' => $position->salary_grade, '_label' => $position->title]) }}">
                                                    <x-icon concept="edit" /> Edit<span class="visually-hidden"> {{ $position->title }}</span>
                                                </button>
                                                @include('organizational-management.partials.status-toggle', [
                                                    'action' => route('organization.status', ['type' => 'position', 'id' => $position->id]),
                                                    'method' => 'PATCH',
                                                    'active' => $position->is_active,
                                                    'name' => $position->title,
                                                    'effect' => 'It will no longer be offered when people are assigned.',
                                                ])
                                            </div>
                                        </td>
                                    @endif
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <x-pagination :paginator="$positions" per-page-key="positions_per_page" label="positions" :extra="['tab' => 'positions']" />
            @endif
        </x-panel>
    </section>
</div>

{{-- ADD / EDIT DIALOGS --}}
@foreach($kinds as $kind => $config)
    @foreach(['add', 'edit'] as $mode)
        @php
            $dialogId = $mode . '-' . $kind;
            $allowed = $mode === 'add' ? $canCreate : $canUpdate;
            $isSubmitted = old('_dialog') === $dialogId;
            $action = $mode === 'add'
                ? route($config['store'])
                : (($isSubmitted && old('record_id'))
                    ? route($config['update'], old('record_id'))
                    : ($firstRecord[$kind] ? route($config['update'], $firstRecord[$kind]) : null));
        @endphp
        @continue(!$allowed || !$action)
        <x-modal :id="$dialogId" :title="ucfirst($mode) . ' ' . $config['title']" :open="$isSubmitted">
            <form method="POST" action="{{ $action }}" id="{{ $dialogId }}-form" class="dialog-form" @if($mode === 'edit') data-record-form @endif>
                @csrf
                @if($mode === 'edit')
                    @method('PUT')
                    <input type="hidden" name="record_id" value="{{ old('record_id') }}">
                @endif
                <input type="hidden" name="_dialog" value="{{ $dialogId }}">
                @foreach($config['fields'] as $field)
                    @include('organizational-management.partials.field', array_merge(['dialog' => $dialogId], $field))
                @endforeach
            </form>
            <x-slot:footer>
                <button type="button" class="btn btn--secondary" data-modal-close>Cancel</button>
                <button type="submit" class="btn btn--primary" form="{{ $dialogId }}-form"><x-icon concept="save" /> {{ $mode === 'add' ? 'Save ' . $config['title'] : 'Save changes' }}</button>
            </x-slot:footer>
        </x-modal>
    @endforeach
@endforeach

@if($canUpdate)
    <x-record-dialog-script />
@endif
@endsection

@push('scripts')
<script>
// Tabs: links that work without JavaScript (?tab=); with it, switch in
// place, keep ?tab= in the address bar, and support arrow keys.
(function () {
    var list = document.querySelector('[data-tabs]');
    if (!list) return;
    var tabs = Array.prototype.slice.call(list.querySelectorAll('[role="tab"]'));
    var tabInput = document.querySelector('[data-tab-input]');
    var reset = document.querySelector('[data-org-filter] .filter-bar__actions a[href]');

    function select(tab, focus) {
        tabs.forEach(function (t) {
            var on = t === tab;
            t.setAttribute('aria-selected', on ? 'true' : 'false');
            t.setAttribute('tabindex', on ? '0' : '-1');
            var panel = document.getElementById(t.getAttribute('aria-controls'));
            if (panel) panel.hidden = !on;
        });
        var key = tab.getAttribute('data-tab');
        if (tabInput) tabInput.value = key;
        if (reset) {
            var resetUrl = new URL(reset.href, window.location.href);
            resetUrl.searchParams.set('tab', key);
            reset.href = resetUrl.toString();
        }
        try {
            var url = new URL(window.location.href);
            url.searchParams.set('tab', key);
            ['offices_page', 'divisions_page', 'units_page', 'positions_page'].forEach(function (p) {
                url.searchParams.delete(p);
            });
            window.history.replaceState(null, '', url.toString());
        } catch (error) { /* address bar stays as it was */ }
        if (focus) tab.focus();
    }

    list.addEventListener('click', function (event) {
        var tab = event.target.closest('[role="tab"]');
        if (!tab || event.ctrlKey || event.metaKey || event.shiftKey || event.button !== 0) return;
        event.preventDefault();
        select(tab, false);
    });

    list.addEventListener('keydown', function (event) {
        var index = tabs.indexOf(document.activeElement);
        if (index === -1) return;
        var next = null;
        if (event.key === 'ArrowRight') next = tabs[(index + 1) % tabs.length];
        if (event.key === 'ArrowLeft') next = tabs[(index - 1 + tabs.length) % tabs.length];
        if (event.key === 'Home') next = tabs[0];
        if (event.key === 'End') next = tabs[tabs.length - 1];
        if (event.key === ' ') next = tabs[index];
        if (!next) return;
        event.preventDefault();
        select(next, true);
    });
})();
</script>
@endpush
