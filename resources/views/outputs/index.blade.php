@extends('layouts.app')

@section('title', 'Outputs: ' . $program->name)
@section('page-title', 'Outputs')
{{-- Field errors are shown inside the dialog that was submitted. --}}
@section('flash_summary', 'off')

@push('styles')
<link rel="stylesheet" href="{{ asset('css/admin-ui.css') }}?v={{ @filemtime(public_path('css/admin-ui.css')) }}">
@endpush

@php
    $status = in_array(request('status'), ['active', 'inactive'], true) ? request('status') : null;
    $filtered = filled(request('search')) || $status;
    $user = auth()->user();
    $canManage = $user->can('organization-management.update');
    // Each write route checks organization-management.update plus its own outputs.* permission.
    $canCreate = $canManage && $user->can('outputs.create');
    $canUpdate = $canManage && $user->can('outputs.update');
    $indexUrl = route('programs.outputs.index', $program);

    $editing = old('_dialog') === 'edit-output' && old('output_id');
    $editAction = $editing
        ? route('programs.outputs.update', [$program, old('output_id')])
        : ($outputs->first() ? route('programs.outputs.update', [$program, $outputs->first()]) : null);
@endphp

@section('content')
<div class="admin-page">

    <x-page-header :title="$program->name"
                   :breadcrumbs="[['Programs', route('programs.index')], [$program->name]]">
        <x-slot:meta>
            <x-status kind="state" :status="(bool) $program->is_active" />
            @if($program->code)
                <span class="code">{{ $program->code }}</span>
            @endif
            @include('organizational-management.partials.status-meta', [
                'url' => $indexUrl,
                'noun' => 'output',
                'counts' => $counts,
            ])
        </x-slot:meta>
        @if($canCreate)
            <x-slot:actions>
                <button type="button" class="btn btn--primary" data-modal-open="add-output">
                    <x-icon concept="add" /> Add output
                </button>
            </x-slot:actions>
        @endif
    </x-page-header>

    <x-filter-bar :action="$indexUrl" label="Filter outputs" id="output-filter"
                  search="Name, code or description" :filtered="$filtered">
        <div class="field">
            <label for="output-filter-status">Status</label>
            <select id="output-filter-status" name="status">
                <option value="">All statuses</option>
                <option value="active" @selected($status === 'active')>Active</option>
                <option value="inactive" @selected($status === 'inactive')>Inactive</option>
            </select>
        </div>
    </x-filter-bar>

    @if($outputs->isEmpty())
        <x-empty icon="outputs"
                 :title="$filtered ? 'No outputs match these filters' : 'No outputs under this program yet'"
                 :body="$filtered ? 'Change the search or status, or reset the filters.' : ($canCreate ? 'Add the outputs this program delivers so PAPs can pick one.' : 'An administrator adds outputs here.')"
                 :action="$filtered ? ['label' => 'Reset filters', 'href' => route('programs.outputs.index', ['program' => $program] + request()->only('per_page'))] : ['label' => 'Back to programs', 'href' => route('programs.index')]" />
    @else
        <div class="table-toolbar">
            <x-column-toggle for="outputs" />
        </div>

        <div class="table-wrap">
            <table class="table" data-table-id="outputs" data-col-toggle>
                <caption class="visually-hidden">Outputs of {{ $program->name }}</caption>
                <thead>
                    <tr>
                        <th scope="col" data-col="name" data-col-required>Output</th>
                        <th scope="col" data-col="code">Code</th>
                        <th scope="col" data-col="status">Status</th>
                        @if($canUpdate)
                            <th scope="col" data-col="actions" data-col-label="Actions" data-col-required><span class="visually-hidden">Actions</span></th>
                        @endif
                    </tr>
                </thead>
                <tbody>
                    @foreach($outputs as $output)
                        <tr>
                            <th scope="row">
                                <span class="cell-title">{{ $output->name }}</span>
                                @if($output->description)
                                    <span class="cell-sub" title="{{ $output->description }}">{{ $output->description }}</span>
                                @endif
                            </th>
                            <td>{!! $output->code ? '<span class="code">' . e($output->code) . '</span>' : '<span class="nil">—</span>' !!}</td>
                            <td><x-status kind="state" :status="(bool) $output->is_active" /></td>
                            @if($canUpdate)
                                <td class="table__actions">
                                    <div class="btn-row" role="group" aria-label="Actions for {{ $output->name }}">
                                        <button type="button" class="btn btn--secondary btn--sm"
                                                data-modal-open="edit-output"
                                                data-action="{{ route('programs.outputs.update', [$program, $output]) }}"
                                                data-record="{{ json_encode([
                                                    'output_id' => $output->id,
                                                    'code' => $output->code,
                                                    'name' => $output->name,
                                                    'description' => $output->description,
                                                    '_label' => $output->name,
                                                ]) }}">
                                            <x-icon concept="edit" /> Edit<span class="visually-hidden"> {{ $output->name }}</span>
                                        </button>
                                        @include('organizational-management.partials.status-toggle', [
                                            'action' => route('programs.outputs.toggle-status', [$program, $output]),
                                            'active' => $output->is_active,
                                            'name' => $output->name,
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

        <x-pagination :paginator="$outputs" label="outputs" />
    @endif
</div>

@if($canCreate)
    <x-modal id="add-output" :title="'Add output to ' . $program->name" :open="old('_dialog') === 'add-output'">
        <form method="POST" action="{{ route('programs.outputs.store', $program) }}" id="add-output-form" class="dialog-form">
            @csrf
            <input type="hidden" name="_dialog" value="add-output">
            @include('organizational-management.partials.field', ['dialog' => 'add-output', 'name' => 'name', 'label' => 'Name', 'required' => true, 'attrs' => ['maxlength' => 180, 'autocomplete' => 'off']])
            @include('organizational-management.partials.field', ['dialog' => 'add-output', 'name' => 'code', 'label' => 'Code', 'help' => 'Optional. Unique across all programs.', 'attrs' => ['maxlength' => 60, 'autocomplete' => 'off']])
            @include('organizational-management.partials.field', ['dialog' => 'add-output', 'name' => 'description', 'label' => 'Description', 'type' => 'textarea'])
        </form>
        <x-slot:footer>
            <button type="button" class="btn btn--secondary" data-modal-close>Cancel</button>
            <button type="submit" class="btn btn--primary" form="add-output-form"><x-icon concept="save" /> Save output</button>
        </x-slot:footer>
    </x-modal>
@endif

@if($canUpdate && $editAction)
    <x-modal id="edit-output" title="Edit output" :open="(bool) $editing">
        <form method="POST" action="{{ $editAction }}" id="edit-output-form" class="dialog-form" data-record-form>
            @csrf
            @method('PUT')
            <input type="hidden" name="_dialog" value="edit-output">
            <input type="hidden" name="output_id" value="{{ old('output_id') }}">
            @include('organizational-management.partials.field', ['dialog' => 'edit-output', 'name' => 'name', 'label' => 'Name', 'required' => true, 'attrs' => ['maxlength' => 180, 'autocomplete' => 'off']])
            @include('organizational-management.partials.field', ['dialog' => 'edit-output', 'name' => 'code', 'label' => 'Code', 'help' => 'Optional. Unique across all programs.', 'attrs' => ['maxlength' => 60, 'autocomplete' => 'off']])
            @include('organizational-management.partials.field', ['dialog' => 'edit-output', 'name' => 'description', 'label' => 'Description', 'type' => 'textarea'])
        </form>
        <x-slot:footer>
            <button type="button" class="btn btn--secondary" data-modal-close>Cancel</button>
            <button type="submit" class="btn btn--primary" form="edit-output-form"><x-icon concept="save" /> Save changes</button>
        </x-slot:footer>
    </x-modal>

    <x-record-dialog-script />
@endif
@endsection
