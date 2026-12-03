@extends('layouts.app')

@section('title', 'Users')
@section('page-title', 'Users')
{{-- Field errors are shown inside the dialog that was submitted. --}}
@section('flash_summary', 'off')

@push('styles')
<link rel="stylesheet" href="{{ asset('css/admin-ui.css') }}?v={{ @filemtime(public_path('css/admin-ui.css')) }}">
@endpush

@php
    $status = in_array(request('status'), ['active', 'inactive'], true) ? request('status') : null;
    $roleFilter = request('role_id');
    $roleFilter = $roleFilter === 'none' || is_numeric($roleFilter) ? (string) $roleFilter : null;
    $divisionFilter = is_numeric(request('division_id')) ? (string) request('division_id') : null;
    $filtered = filled(request('search')) || $status || $roleFilter || $divisionFilter;

    $me = auth()->user();
    $canCreate = $me->can('user-management.create');
    $canUpdate = $me->can('user-management.update');
    $canStatus = $me->can('user-management.status');
    // "Act as" button on rows the administrator may act as (partials/act-as-dialog).
    $canActAsRows = \App\Services\Impersonation::canImpersonate($me) && ! \App\Services\Impersonation::isActive();
    $hasActions = $canUpdate || $canStatus || $canActAsRows;

    $heading = match (true) {
        $roleFilter === 'none' => 'Users without a role',
        $status === 'active' => 'Active users',
        $status === 'inactive' => 'Inactive users',
        default => 'All users',
    };
    $indexUrl = route('users.index');

    $officeOptions = $offices->pluck('name', 'id')->all();
    $divisionOptions = $divisions->pluck('name', 'id')->all();
    $sectionOptions = $organizationalUnits->pluck('name', 'id')->all();
    $positionOptions = $positions->pluck('title', 'id')->all();

    $editing = old('_dialog') === 'edit-user' && old('user_id');
    $editAction = $editing
        ? route('users.update', old('user_id'))
        : ($users->first() ? route('users.update', $users->first()) : null);

    $dialogs = [];
    if ($canCreate) {
        $dialogs['add-user'] = ['title' => 'Add user', 'action' => route('users.store'), 'edit' => false, 'open' => old('_dialog') === 'add-user'];
    }
    if ($canUpdate && $editAction) {
        $dialogs['edit-user'] = ['title' => 'Edit user', 'action' => $editAction, 'edit' => true, 'open' => (bool) $editing];
    }
@endphp

@section('content')
<div class="admin-page">

    <x-page-header :title="$heading">
        <x-slot:meta>
            @include('organizational-management.partials.status-meta', [
                'url' => $indexUrl,
                'noun' => 'user',
                'counts' => ['total' => $totalUsers, 'active' => $activeUsers, 'inactive' => $inactiveUsers],
                'extra' => [[
                    'label' => 'without a role',
                    'count' => $usersWithoutRole,
                    'href' => route('users.index', ['role_id' => 'none']),
                    'current' => $roleFilter === 'none',
                ]],
            ])
        </x-slot:meta>
        @if($canCreate)
            <x-slot:actions>
                <button type="button" class="btn btn--primary" data-modal-open="add-user">
                    <x-icon concept="add" /> Add user
                </button>
            </x-slot:actions>
        @endif
    </x-page-header>

    <x-filter-bar :action="$indexUrl" label="Filter users" id="user-filter"
                  search="Name, email or employee no." :filtered="$filtered">
        <div class="field">
            <label for="user-filter-division">Division</label>
            <select id="user-filter-division" name="division_id" data-searchable>
                <option value="">All divisions</option>
                @foreach($divisions as $division)
                    <option value="{{ $division->id }}" @selected($divisionFilter === (string) $division->id)>{{ $division->name }}</option>
                @endforeach
            </select>
        </div>
        <div class="field">
            <label for="user-filter-role">Role</label>
            <select id="user-filter-role" name="role_id" data-searchable>
                <option value="">All roles</option>
                <option value="none" @selected($roleFilter === 'none')>No role</option>
                @foreach($roles as $role)
                    <option value="{{ $role->id }}" @selected($roleFilter === (string) $role->id)>{{ $role->name }}</option>
                @endforeach
            </select>
        </div>
        <div class="field">
            <label for="user-filter-status">Status</label>
            <select id="user-filter-status" name="status">
                <option value="">All statuses</option>
                <option value="active" @selected($status === 'active')>Active</option>
                <option value="inactive" @selected($status === 'inactive')>Inactive</option>
            </select>
        </div>
    </x-filter-bar>

    @if($users->isEmpty())
        <x-empty icon="users"
                 :title="$filtered ? 'No users match these filters' : 'No user accounts yet'"
                 :body="$filtered ? 'Change the search or filters, or reset them.' : 'Add an account for each BRO staff member who needs to sign in.'"
                 :action="$filtered ? ['label' => 'Reset filters', 'href' => route('users.index', request()->only('per_page'))] : null" />
    @else
        <div class="table-toolbar">
            <x-column-toggle for="users" />
        </div>

        <div class="table-wrap">
            <table class="table" data-table-id="users" data-col-toggle>
                <caption class="visually-hidden">Users</caption>
                <thead>
                    <tr>
                        <th scope="col" data-col="name" data-col-required>Name</th>
                        <th scope="col" data-col="employee_no" data-col-priority="low">Employee no.</th>
                        <th scope="col" data-col="division">Division</th>
                        <th scope="col" data-col="position" data-col-priority="low">Position</th>
                        <th scope="col" data-col="roles">Roles</th>
                        <th scope="col" data-col="status">Status</th>
                        @if($hasActions)
                            <th scope="col" data-col="actions" data-col-label="Actions" data-col-required><span class="visually-hidden">Actions</span></th>
                        @endif
                    </tr>
                </thead>
                <tbody>
                    @foreach($users as $user)
                        <tr>
                            <th scope="row">
                                <span class="cell-title">{{ $user->name }}</span>
                                <span class="cell-sub">{{ $user->email }}</span>
                            </th>
                            <td>{!! $user->employee_no ? '<span class="code">' . e($user->employee_no) . '</span>' : '<span class="nil">—</span>' !!}</td>
                            <td>
                                @if($user->division)
                                    {{ $user->division->name }}
                                    @if($user->organizationalUnit)
                                        <span class="cell-sub">{{ $user->organizationalUnit->name }}</span>
                                    @endif
                                @else
                                    <span class="nil">—</span>
                                @endif
                            </td>
                            <td>{!! $user->position ? e($user->position->title) : '<span class="nil">—</span>' !!}</td>
                            <td>
                                @if($user->roles->isNotEmpty())
                                    <span class="tag-list">
                                        @foreach($user->roles as $role)
                                            <span class="tag">{{ $role->name }}</span>
                                        @endforeach
                                    </span>
                                @else
                                    <span class="nil">No role</span>
                                @endif
                            </td>
                            <td><x-status kind="state" :status="$user->is_active !== false" /></td>
                            @if($hasActions)
                                <td class="table__actions">
                                    <div class="btn-row" role="group" aria-label="Actions for {{ $user->name }}">
                                        @if($canUpdate)
                                            <button type="button" class="btn btn--secondary btn--sm"
                                                    data-modal-open="edit-user"
                                                    data-action="{{ route('users.update', $user) }}"
                                                    data-record="{{ json_encode([
                                                        'user_id' => $user->id,
                                                        'name' => $user->name,
                                                        'email' => $user->email,
                                                        'employee_no' => $user->employee_no,
                                                        'phone' => $user->phone,
                                                        'office_id' => $user->office_id,
                                                        'division_id' => $user->division_id,
                                                        'organizational_unit_id' => $user->organizational_unit_id,
                                                        'position_id' => $user->position_id,
                                                        'role_ids' => $user->roles->pluck('id')->values(),
                                                        '_label' => $user->name,
                                                    ]) }}">
                                                <x-icon concept="edit" /> Edit<span class="visually-hidden"> {{ $user->name }}</span>
                                            </button>
                                        @endif
                                        @if($canActAsRows && \App\Services\Impersonation::canTarget($me, $user))
                                            <button type="button" class="btn btn--secondary btn--sm"
                                                    data-modal-open="act-as-dialog"
                                                    data-act-as-user="{{ $user->id }}"
                                                    data-act-as-name="{{ $user->name }}"
                                                    data-act-as-role="{{ \App\Services\Impersonation::roleLabel($user) }}">
                                                <x-icon name="people-arrows" /> Act as<span class="visually-hidden"> {{ $user->name }}</span>
                                            </button>
                                        @endif
                                        @if($canStatus && $me->id !== $user->id)
                                            @include('organizational-management.partials.status-toggle', [
                                                'action' => route('users.toggle-status', $user),
                                                'method' => 'PATCH',
                                                'active' => $user->is_active !== false,
                                                'name' => $user->name,
                                                'effect' => $user->name . ' will not be able to sign in. Their tasks and records stay.',
                                            ])
                                        @endif
                                    </div>
                                </td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        <x-pagination :paginator="$users" label="users" />
    @endif
</div>

@foreach($dialogs as $dialogId => $dialog)
    @php
        $isSubmitted = old('_dialog') === $dialogId;
        $checkedRoles = $isSubmitted ? collect(old('role_ids', []))->map(fn ($id) => (string) $id)->all() : [];
        $rolesError = $isSubmitted ? ($errors->first('role_ids') ?: $errors->first('role_ids.*')) : null;
    @endphp
    <x-modal :id="$dialogId" :title="$dialog['title']" size="lg" :open="$dialog['open']">
        <form method="POST" action="{{ $dialog['action'] }}" id="{{ $dialogId }}-form" class="dialog-form" @if($dialog['edit']) data-record-form @endif autocomplete="off">
            @csrf
            @if($dialog['edit'])
                @method('PUT')
                <input type="hidden" name="user_id" value="{{ old('user_id') }}">
            @endif
            <input type="hidden" name="_dialog" value="{{ $dialogId }}">

            <fieldset class="dialog-section">
                <legend>Account</legend>
                <div class="field-grid">
                    @include('organizational-management.partials.field', ['dialog' => $dialogId, 'name' => 'name', 'label' => 'Full name', 'required' => true, 'attrs' => ['maxlength' => 180]])
                    @include('organizational-management.partials.field', ['dialog' => $dialogId, 'name' => 'email', 'label' => 'Email', 'type' => 'email', 'required' => true, 'attrs' => ['maxlength' => 190]])
                    @include('organizational-management.partials.field', ['dialog' => $dialogId, 'name' => 'employee_no', 'label' => 'Employee no.', 'attrs' => ['maxlength' => 80]])
                    @include('organizational-management.partials.field', ['dialog' => $dialogId, 'name' => 'phone', 'label' => 'Phone', 'type' => 'tel', 'attrs' => ['maxlength' => 40]])
                    @include('organizational-management.partials.field', [
                        'dialog' => $dialogId, 'name' => 'password', 'label' => $dialog['edit'] ? 'New password' : 'Password', 'type' => 'password',
                        'required' => !$dialog['edit'],
                        'help' => $dialog['edit'] ? 'Leave blank to keep the current password.' : 'At least 8 characters.',
                        'attrs' => ['minlength' => 8, 'autocomplete' => 'new-password'],
                    ])
                    @include('organizational-management.partials.field', [
                        'dialog' => $dialogId, 'name' => 'password_confirmation', 'label' => 'Confirm password', 'type' => 'password',
                        'required' => !$dialog['edit'],
                        'attrs' => ['minlength' => 8, 'autocomplete' => 'new-password'],
                    ])
                </div>
            </fieldset>

            <fieldset class="dialog-section">
                <legend>Assignment</legend>
                <div class="field-grid">
                    @include('organizational-management.partials.field', ['dialog' => $dialogId, 'name' => 'office_id', 'label' => 'Sector', 'type' => 'select', 'options' => $officeOptions, 'empty' => 'No sector', 'attrs' => ['data-searchable' => true]])
                    @include('organizational-management.partials.field', ['dialog' => $dialogId, 'name' => 'division_id', 'label' => 'Division', 'type' => 'select', 'options' => $divisionOptions, 'empty' => 'No division', 'attrs' => ['data-searchable' => true]])
                    @include('organizational-management.partials.field', ['dialog' => $dialogId, 'name' => 'organizational_unit_id', 'label' => 'Section', 'type' => 'select', 'options' => $sectionOptions, 'empty' => 'No section', 'attrs' => ['data-searchable' => true]])
                    @include('organizational-management.partials.field', ['dialog' => $dialogId, 'name' => 'position_id', 'label' => 'Position', 'type' => 'select', 'options' => $positionOptions, 'empty' => 'No position', 'attrs' => ['data-searchable' => true]])
                </div>
            </fieldset>

            <fieldset class="dialog-section" @if($rolesError) aria-describedby="{{ $dialogId }}-roles-error" @endif>
                <legend>Roles<span class="req" aria-hidden="true">*</span></legend>
                <p class="field-help">Pick at least one. Permissions come from the roles.</p>
                <div class="check-list">
                    @foreach($roles as $role)
                        <label class="check-option">
                            <input type="checkbox" name="role_ids[]" value="{{ $role->id }}" @checked(in_array((string) $role->id, $checkedRoles, true))>
                            <span>
                                <strong>{{ $role->name }}</strong>
                                @if($role->description)
                                    <small>{{ $role->description }}</small>
                                @endif
                            </span>
                        </label>
                    @endforeach
                </div>
                @if($rolesError)
                    <p class="field-error" id="{{ $dialogId }}-roles-error"><x-icon concept="error" /> {{ $rolesError }}</p>
                @endif
            </fieldset>
        </form>
        <x-slot:footer>
            <button type="button" class="btn btn--secondary" data-modal-close>Cancel</button>
            <button type="submit" class="btn btn--primary" form="{{ $dialogId }}-form"><x-icon concept="save" /> {{ $dialog['edit'] ? 'Save changes' : 'Create account' }}</button>
        </x-slot:footer>
    </x-modal>
@endforeach

@if($canUpdate)
    <x-record-dialog-script />
@endif
@endsection
