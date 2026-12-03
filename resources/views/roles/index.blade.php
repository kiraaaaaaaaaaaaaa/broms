@extends('layouts.app')

@section('title', 'Roles')
@section('page-title', 'Roles')
{{-- Field errors are shown inside the dialog that was submitted. --}}
@section('flash_summary', 'off')

@push('styles')
<link rel="stylesheet" href="{{ asset('css/admin-ui.css') }}?v={{ @filemtime(public_path('css/admin-ui.css')) }}">
@endpush

@php
    $me = auth()->user();
    $canCreate = $me->can('role-management.create');
    $canUpdate = $me->can('role-management.update');
    $canDelete = $me->can('role-management.delete');
    $canUsers = $me->can('user-management.view');
    $hasActions = $canUpdate || $canDelete;
    $filtered = filled(request('search'));

    $editing = old('_dialog') === 'edit-role' && old('role_id');
    $editAction = $editing
        ? route('roles.update', old('role_id'))
        : ($roles->first() ? route('roles.update', $roles->first()) : null);

    $dialogs = [];
    if ($canCreate) {
        $dialogs['add-role'] = ['title' => 'Add role', 'action' => route('roles.store'), 'edit' => false, 'open' => old('_dialog') === 'add-role'];
    }
    if ($canUpdate && $editAction) {
        $dialogs['edit-role'] = ['title' => 'Edit role', 'action' => $editAction, 'edit' => true, 'open' => (bool) $editing];
    }
@endphp

@section('content')
<div class="admin-page">

    <x-page-header :title="$filtered ? 'Roles matching “' . request('search') . '”' : 'All roles'">
        <x-slot:meta>
            <ul class="page-meta">
                <li><strong>{{ number_format($counts['total']) }}</strong> {{ \Illuminate\Support\Str::plural('role', $counts['total']) }}</li>
                <li><strong>{{ number_format($counts['system']) }}</strong> system</li>
                <li><strong>{{ number_format($counts['custom']) }}</strong> custom</li>
            </ul>
        </x-slot:meta>
        @if($canCreate)
            <x-slot:actions>
                <button type="button" class="btn btn--primary" data-modal-open="add-role">
                    <x-icon concept="add" /> Add role
                </button>
            </x-slot:actions>
        @endif
    </x-page-header>

    <x-filter-bar :action="route('roles.index')" label="Filter roles" id="role-filter"
                  search="Role name or description" :filtered="$filtered" />

    @if($roles->isEmpty())
        <x-empty icon="roles"
                 :title="$filtered ? 'No roles match this search' : 'No roles yet'"
                 :body="$filtered ? 'Try another word, or reset the search.' : 'Add a role and pick the permissions it grants.'"
                 :action="$filtered ? ['label' => 'Reset search', 'href' => route('roles.index', request()->only('per_page'))] : null" />
    @else
        <div class="table-toolbar">
            <x-column-toggle for="roles" />
        </div>

        <div class="table-wrap">
            <table class="table" data-table-id="roles" data-col-toggle>
                <caption class="visually-hidden">Roles</caption>
                <thead>
                    <tr>
                        <th scope="col" data-col="role" data-col-required>Role</th>
                        <th scope="col" class="num" data-col="users">Users</th>
                        <th scope="col" class="num" data-col="permissions" data-col-priority="low">Permissions</th>
                        <th scope="col" data-col="type">Type</th>
                        @if($hasActions)
                            <th scope="col" data-col="actions" data-col-label="Actions" data-col-required><span class="visually-hidden">Actions</span></th>
                        @endif
                    </tr>
                </thead>
                <tbody>
                    @foreach($roles as $role)
                        <tr>
                            <th scope="row">
                                <span class="cell-title">{{ $role->name }}</span>
                                @if($role->description)
                                    <span class="cell-sub" title="{{ $role->description }}">{{ $role->description }}</span>
                                @endif
                            </th>
                            <td class="num">
                                @if($canUsers && $role->users_count > 0)
                                    <a href="{{ route('users.index', ['role_id' => $role->id]) }}" aria-label="{{ $role->users_count }} {{ \Illuminate\Support\Str::plural('user', $role->users_count) }} with the role {{ $role->name }}">{{ number_format($role->users_count) }}</a>
                                @else
                                    {{ number_format($role->users_count) }}
                                @endif
                            </td>
                            <td class="num">{{ number_format($role->permissions->count()) }}</td>
                            <td><span class="tag">{{ $role->is_system ? 'System' : 'Custom' }}</span></td>
                            @if($hasActions)
                                <td class="table__actions">
                                    <div class="btn-row" role="group" aria-label="Actions for {{ $role->name }}">
                                        @if($canUpdate)
                                            <button type="button" class="btn btn--secondary btn--sm"
                                                    data-modal-open="edit-role"
                                                    data-action="{{ route('roles.update', $role) }}"
                                                    data-record="{{ json_encode([
                                                        'role_id' => $role->id,
                                                        'name' => $role->name,
                                                        'description' => $role->description,
                                                        'permission_ids' => $role->permissions->pluck('id')->values(),
                                                        '_label' => $role->name,
                                                    ]) }}">
                                                <x-icon concept="edit" /> Edit<span class="visually-hidden"> {{ $role->name }}</span>
                                            </button>
                                        @endif
                                        @if($canDelete && !$role->is_system && $role->users_count === 0)
                                            <x-confirm :action="route('roles.destroy', $role)"
                                                       method="DELETE"
                                                       label="Delete"
                                                       icon="delete"
                                                       :confirm-label="'Confirm: delete ' . $role->name"
                                                       description="The role and its permission list are removed. This cannot be undone." />
                                        @endif
                                    </div>
                                </td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        <x-pagination :paginator="$roles" label="roles" />
        <p class="field-help">System roles and roles that still have users cannot be deleted.</p>
    @endif
</div>

@foreach($dialogs as $dialogId => $dialog)
    @php
        $isSubmitted = old('_dialog') === $dialogId;
        $checked = $isSubmitted ? collect(old('permission_ids', []))->map(fn ($id) => (string) $id)->all() : [];
        $permError = $isSubmitted ? ($errors->first('permission_ids') ?: $errors->first('permission_ids.*')) : null;
    @endphp
    <x-modal :id="$dialogId" :title="$dialog['title']" size="lg" :open="$dialog['open']">
        <form method="POST" action="{{ $dialog['action'] }}" id="{{ $dialogId }}-form" class="dialog-form" @if($dialog['edit']) data-record-form @endif>
            @csrf
            @if($dialog['edit'])
                @method('PUT')
                <input type="hidden" name="role_id" value="{{ old('role_id') }}">
            @endif
            <input type="hidden" name="_dialog" value="{{ $dialogId }}">

            <div class="field-grid">
                @include('organizational-management.partials.field', ['dialog' => $dialogId, 'name' => 'name', 'label' => 'Name', 'required' => true, 'help' => 'For example Division encoder.', 'attrs' => ['maxlength' => 100, 'autocomplete' => 'off']])
                @include('organizational-management.partials.field', ['dialog' => $dialogId, 'name' => 'description', 'label' => 'Description', 'help' => 'What people with this role do.'])
            </div>

            <fieldset class="dialog-section" data-permission-set @if($permError) aria-describedby="{{ $dialogId }}-permissions-error" @endif>
                <legend>Permissions</legend>
                <div class="btn-row">
                    <button type="button" class="btn btn--ghost btn--sm" data-permissions-all="1"><x-icon concept="check" /> Select all</button>
                    <button type="button" class="btn btn--ghost btn--sm" data-permissions-all="0"><x-icon concept="reset" /> Clear all</button>
                </div>
                @forelse($permissions as $module => $modulePermissions)
                    <div class="permission-group">
                        <h3>{{ \Illuminate\Support\Str::ucfirst(\Illuminate\Support\Str::lower($module ?: 'Other')) }}</h3>
                        <div class="check-list">
                            @foreach($modulePermissions as $permission)
                                <label class="check-option">
                                    <input type="checkbox" name="permission_ids[]" value="{{ $permission->id }}" @checked(in_array((string) $permission->id, $checked, true))>
                                    <span>
                                        <strong>{{ $permission->description ?: \Illuminate\Support\Str::headline($permission->name) }}</strong>
                                        <small class="code">{{ $permission->name }}</small>
                                    </span>
                                </label>
                            @endforeach
                        </div>
                    </div>
                @empty
                    <p class="field-help">No permissions are registered yet.</p>
                @endforelse
                @if($permError)
                    <p class="field-error" id="{{ $dialogId }}-permissions-error"><x-icon concept="error" /> {{ $permError }}</p>
                @endif
            </fieldset>
        </form>
        <x-slot:footer>
            <button type="button" class="btn btn--secondary" data-modal-close>Cancel</button>
            <button type="submit" class="btn btn--primary" form="{{ $dialogId }}-form"><x-icon concept="save" /> {{ $dialog['edit'] ? 'Save changes' : 'Save role' }}</button>
        </x-slot:footer>
    </x-modal>
@endforeach

@if($canUpdate)
    <x-record-dialog-script />
@endif
@endsection

@if($dialogs)
@push('scripts')
<script>
// Select all / Clear all inside a role dialog's permission list.
document.addEventListener('click', function (event) {
    var button = event.target.closest('[data-permissions-all]');
    if (!button) return;
    var set = button.closest('[data-permission-set]');
    if (!set) return;
    var checked = button.getAttribute('data-permissions-all') === '1';
    set.querySelectorAll('input[type="checkbox"][name="permission_ids[]"]').forEach(function (box) {
        box.checked = checked;
    });
});
</script>
@endpush
@endif
