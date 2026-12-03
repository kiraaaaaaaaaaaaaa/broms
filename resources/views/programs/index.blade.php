@extends('layouts.app')

@section('title', 'Programs')
@section('page-title', 'Programs')
{{-- Field errors are shown inside the dialog that was submitted. --}}
@section('flash_summary', 'off')

@push('styles')
<link rel="stylesheet" href="{{ asset('css/admin-ui.css') }}?v={{ @filemtime(public_path('css/admin-ui.css')) }}">
@endpush

@php
    $status = in_array(request('status'), ['active', 'inactive'], true) ? request('status') : null;
    $filtered = filled(request('search')) || $status;
    $canManage = auth()->user()->can('organization-management.update');
    $canOutputs = auth()->user()->can('outputs.view');
    $heading = match ($status) {
        'active' => 'Active programs',
        'inactive' => 'Inactive programs',
        default => 'All programs',
    };

    $editing = old('_dialog') === 'edit-program' && old('program_id');
    $editAction = $editing
        ? route('programs.update', old('program_id'))
        : ($programs->first() ? route('programs.update', $programs->first()) : null);
@endphp

@section('content')
<div class="admin-page">

    <x-page-header :title="$heading">
        <x-slot:meta>
            @include('organizational-management.partials.status-meta', [
                'url' => route('programs.index'),
                'noun' => 'program',
                'counts' => $counts,
            ])
        </x-slot:meta>
        @if($canManage)
            <x-slot:actions>
                <button type="button" class="btn btn--primary" data-modal-open="add-program">
                    <x-icon concept="add" /> Add program
                </button>
            </x-slot:actions>
        @endif
    </x-page-header>

    <x-filter-bar :action="route('programs.index')" label="Filter programs" id="program-filter"
                  search="Name, code or description" :filtered="$filtered">
        <div class="field">
            <label for="program-filter-status">Status</label>
            <select id="program-filter-status" name="status">
                <option value="">All statuses</option>
                <option value="active" @selected($status === 'active')>Active</option>
                <option value="inactive" @selected($status === 'inactive')>Inactive</option>
            </select>
        </div>
    </x-filter-bar>

    @if($programs->isEmpty())
        <x-empty icon="programs"
                 :title="$filtered ? 'No programs match these filters' : 'No programs yet'"
                 :body="$filtered ? 'Change the search or status, or reset the filters.' : ($canManage ? 'Add the first program so PAPs can be filed under it.' : 'An administrator adds programs here.')"
                 :action="$filtered ? ['label' => 'Reset filters', 'href' => route('programs.index', request()->only('per_page'))] : null" />
    @else
        <div class="table-toolbar">
            <x-column-toggle for="programs" />
        </div>

        <div class="table-wrap">
            <table class="table" data-table-id="programs" data-col-toggle>
                <caption class="visually-hidden">Programs</caption>
                <thead>
                    <tr>
                        <th scope="col" data-col="name" data-col-required>Program</th>
                        <th scope="col" data-col="code">Code</th>
                        <th scope="col" class="num" data-col="outputs" data-col-priority="low">Outputs</th>
                        <th scope="col" data-col="status">Status</th>
                        @if($canManage)
                            <th scope="col" data-col="actions" data-col-label="Actions" data-col-required><span class="visually-hidden">Actions</span></th>
                        @endif
                    </tr>
                </thead>
                <tbody>
                    @foreach($programs as $program)
                        <tr>
                            <th scope="row">
                                @if($canOutputs)
                                    <a href="{{ route('programs.outputs.index', $program) }}">{{ $program->name }}</a>
                                @else
                                    <span class="cell-title">{{ $program->name }}</span>
                                @endif
                                @if($program->description)
                                    <span class="cell-sub" title="{{ $program->description }}">{{ $program->description }}</span>
                                @endif
                            </th>
                            <td>{!! $program->code ? '<span class="code">' . e($program->code) . '</span>' : '<span class="nil">—</span>' !!}</td>
                            <td class="num">
                                @if($canOutputs)
                                    <a href="{{ route('programs.outputs.index', $program) }}" aria-label="{{ $program->outputs_count }} {{ \Illuminate\Support\Str::plural('output', $program->outputs_count) }} of {{ $program->name }}">{{ number_format($program->outputs_count) }}</a>
                                @else
                                    {{ number_format($program->outputs_count) }}
                                @endif
                            </td>
                            <td><x-status kind="state" :status="(bool) $program->is_active" /></td>
                            @if($canManage)
                                <td class="table__actions">
                                    <div class="btn-row" role="group" aria-label="Actions for {{ $program->name }}">
                                        <button type="button" class="btn btn--secondary btn--sm"
                                                data-modal-open="edit-program"
                                                data-action="{{ route('programs.update', $program) }}"
                                                data-record="{{ json_encode([
                                                    'program_id' => $program->id,
                                                    'code' => $program->code,
                                                    'name' => $program->name,
                                                    'description' => $program->description,
                                                    '_label' => $program->name,
                                                ]) }}">
                                            <x-icon concept="edit" /> Edit<span class="visually-hidden"> {{ $program->name }}</span>
                                        </button>
                                        @include('organizational-management.partials.status-toggle', [
                                            'action' => route('programs.toggle-status', $program),
                                            'active' => $program->is_active,
                                            'name' => $program->name,
                                            'effect' => 'It will no longer be offered for new PAPs. Existing PAPs keep it.',
                                        ])
                                    </div>
                                </td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        <x-pagination :paginator="$programs" label="programs" />
    @endif
</div>

@if($canManage)
    <x-modal id="add-program" title="Add program" description="New programs are active and can be picked for PAPs right away." :open="old('_dialog') === 'add-program'">
        <form method="POST" action="{{ route('programs.store') }}" id="add-program-form" class="dialog-form">
            @csrf
            <input type="hidden" name="_dialog" value="add-program">
            @include('organizational-management.partials.field', ['dialog' => 'add-program', 'name' => 'name', 'label' => 'Name', 'required' => true, 'attrs' => ['maxlength' => 180, 'autocomplete' => 'off']])
            @include('organizational-management.partials.field', ['dialog' => 'add-program', 'name' => 'code', 'label' => 'Code', 'help' => 'Optional. A short unique code.', 'attrs' => ['maxlength' => 60, 'autocomplete' => 'off']])
            @include('organizational-management.partials.field', ['dialog' => 'add-program', 'name' => 'description', 'label' => 'Description', 'type' => 'textarea'])
        </form>
        <x-slot:footer>
            <button type="button" class="btn btn--secondary" data-modal-close>Cancel</button>
            <button type="submit" class="btn btn--primary" form="add-program-form"><x-icon concept="save" /> Save program</button>
        </x-slot:footer>
    </x-modal>

    @if($editAction)
        <x-modal id="edit-program" title="Edit program" :open="(bool) $editing">
            <form method="POST" action="{{ $editAction }}" id="edit-program-form" class="dialog-form" data-record-form>
                @csrf
                @method('PUT')
                <input type="hidden" name="_dialog" value="edit-program">
                <input type="hidden" name="program_id" value="{{ old('program_id') }}">
                @include('organizational-management.partials.field', ['dialog' => 'edit-program', 'name' => 'name', 'label' => 'Name', 'required' => true, 'attrs' => ['maxlength' => 180, 'autocomplete' => 'off']])
                @include('organizational-management.partials.field', ['dialog' => 'edit-program', 'name' => 'code', 'label' => 'Code', 'help' => 'Optional. A short unique code.', 'attrs' => ['maxlength' => 60, 'autocomplete' => 'off']])
                @include('organizational-management.partials.field', ['dialog' => 'edit-program', 'name' => 'description', 'label' => 'Description', 'type' => 'textarea'])
            </form>
            <x-slot:footer>
                <button type="button" class="btn btn--secondary" data-modal-close>Cancel</button>
                <button type="submit" class="btn btn--primary" form="edit-program-form"><x-icon concept="save" /> Save changes</button>
            </x-slot:footer>
        </x-modal>
    @endif

    <x-record-dialog-script />
@endif
@endsection
