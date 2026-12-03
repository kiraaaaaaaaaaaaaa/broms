@extends('layouts.app')

@section('title', 'Fund sources')
@section('page-title', 'Fund sources')

{{-- Field errors are shown inside the dialog that was submitted. --}}
@section('flash_summary', 'off')

@push('styles')
<link rel="stylesheet" href="{{ asset('css/admin-ui.css') }}?v={{ @filemtime(public_path('css/admin-ui.css')) }}">
@endpush

@php
    $status = in_array(request('status'), ['active', 'inactive'], true) ? request('status') : null;
    $filtered = filled(request('search')) || $status;
    $canManage = auth()->user()->can('organization-management.update');
    $heading = match ($status) {
        'active' => 'Active fund sources',
        'inactive' => 'Inactive fund sources',
        default => 'All fund sources',
    };

    $editing = old('_dialog') === 'edit-fund-source' && old('fund_source_id');
    $editAction = $editing
        ? route('fund-sources.update', old('fund_source_id'))
        : ($fundSources->first() ? route('fund-sources.update', $fundSources->first()) : null);
@endphp

@section('content')
<div class="admin-page">

    <x-page-header :title="$heading">
        <x-slot:meta>
            @include('organizational-management.partials.status-meta', [
                'url' => route('fund-sources.index'),
                'noun' => 'fund source',
                'counts' => $counts,
            ])
        </x-slot:meta>
        @if($canManage)
            <x-slot:actions>
                <button type="button" class="btn btn--primary" data-modal-open="add-fund-source">
                    <x-icon concept="add" /> Add fund source
                </button>
            </x-slot:actions>
        @endif
    </x-page-header>

    <x-filter-bar :action="route('fund-sources.index')" label="Filter fund sources" id="fs-filter"
                  search="Name, code or description" :filtered="$filtered">
        <div class="field">
            <label for="fs-filter-status">Status</label>
            <select id="fs-filter-status" name="status">
                <option value="">All statuses</option>
                <option value="active" @selected($status === 'active')>Active</option>
                <option value="inactive" @selected($status === 'inactive')>Inactive</option>
            </select>
        </div>
    </x-filter-bar>

    @if($fundSources->isEmpty())
        <x-empty icon="fund-sources"
                 :title="$filtered ? 'No fund sources match these filters' : 'No fund sources yet'"
                 :body="$filtered ? 'Change the search or status, or reset the filters.' : ($canManage ? 'Add the first fund source so PAPs and budget lines can use it.' : 'An administrator adds fund sources here.')"
                 :action="$filtered ? ['label' => 'Reset filters', 'href' => route('fund-sources.index', request()->only('per_page'))] : null" />
    @else
        <div class="table-toolbar">
            <x-column-toggle for="fund-sources" />
        </div>

        <div class="table-wrap">
            <table class="table" data-table-id="fund-sources" data-col-toggle>
                <caption class="visually-hidden">Fund sources</caption>
                <thead>
                    <tr>
                        <th scope="col" data-col="name" data-col-required>Fund source</th>
                        <th scope="col" data-col="code">Code</th>
                        <th scope="col" data-col="status">Status</th>
                        @if($canManage)
                            <th scope="col" data-col="actions" data-col-label="Actions" data-col-required><span class="visually-hidden">Actions</span></th>
                        @endif
                    </tr>
                </thead>
                <tbody>
                    @foreach($fundSources as $fundSource)
                        <tr>
                            <th scope="row">
                                <span class="cell-title">{{ $fundSource->name }}</span>
                                @if($fundSource->description)
                                    <span class="cell-sub" title="{{ $fundSource->description }}">{{ $fundSource->description }}</span>
                                @endif
                            </th>
                            <td>{!! $fundSource->code ? '<span class="code">' . e($fundSource->code) . '</span>' : '<span class="nil">—</span>' !!}</td>
                            <td><x-status kind="state" :status="(bool) $fundSource->is_active" /></td>
                            @if($canManage)
                                <td class="table__actions">
                                    <div class="btn-row" role="group" aria-label="Actions for {{ $fundSource->name }}">
                                        <button type="button" class="btn btn--secondary btn--sm"
                                                data-modal-open="edit-fund-source"
                                                data-action="{{ route('fund-sources.update', $fundSource) }}"
                                                data-record="{{ json_encode([
                                                    'fund_source_id' => $fundSource->id,
                                                    'code' => $fundSource->code,
                                                    'name' => $fundSource->name,
                                                    'description' => $fundSource->description,
                                                    '_label' => $fundSource->name,
                                                ]) }}">
                                            <x-icon concept="edit" /> Edit<span class="visually-hidden"> {{ $fundSource->name }}</span>
                                        </button>
                                        @include('organizational-management.partials.status-toggle', [
                                            'action' => route('fund-sources.toggle-status', $fundSource),
                                            'active' => $fundSource->is_active,
                                            'name' => $fundSource->name,
                                            'effect' => 'It will no longer be offered when PAPs and budget lines are set up. Existing records keep it.',
                                        ])
                                    </div>
                                </td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        <x-pagination :paginator="$fundSources" label="fund sources" />
    @endif
</div>

@if($canManage)
    <x-modal id="add-fund-source" title="Add fund source" description="New fund sources are active and can be picked right away." :open="old('_dialog') === 'add-fund-source'">
        <form method="POST" action="{{ route('fund-sources.store') }}" id="add-fund-source-form" class="dialog-form">
            @csrf
            <input type="hidden" name="_dialog" value="add-fund-source">
            @include('organizational-management.partials.field', ['dialog' => 'add-fund-source', 'name' => 'name', 'label' => 'Name', 'required' => true, 'attrs' => ['maxlength' => 180, 'autocomplete' => 'off']])
            @include('organizational-management.partials.field', ['dialog' => 'add-fund-source', 'name' => 'code', 'label' => 'Code', 'help' => 'Optional. A short unique code, for example GAAB.', 'attrs' => ['maxlength' => 60, 'autocomplete' => 'off']])
            @include('organizational-management.partials.field', ['dialog' => 'add-fund-source', 'name' => 'description', 'label' => 'Description', 'type' => 'textarea'])
        </form>
        <x-slot:footer>
            <button type="button" class="btn btn--secondary" data-modal-close>Cancel</button>
            <button type="submit" class="btn btn--primary" form="add-fund-source-form"><x-icon concept="save" /> Save fund source</button>
        </x-slot:footer>
    </x-modal>

    @if($editAction)
        <x-modal id="edit-fund-source" title="Edit fund source" :open="(bool) $editing">
            <form method="POST" action="{{ $editAction }}" id="edit-fund-source-form" class="dialog-form" data-record-form>
                @csrf
                @method('PUT')
                <input type="hidden" name="_dialog" value="edit-fund-source">
                <input type="hidden" name="fund_source_id" value="{{ old('fund_source_id') }}">
                @include('organizational-management.partials.field', ['dialog' => 'edit-fund-source', 'name' => 'name', 'label' => 'Name', 'required' => true, 'attrs' => ['maxlength' => 180, 'autocomplete' => 'off']])
                @include('organizational-management.partials.field', ['dialog' => 'edit-fund-source', 'name' => 'code', 'label' => 'Code', 'help' => 'Optional. A short unique code, for example GAAB.', 'attrs' => ['maxlength' => 60, 'autocomplete' => 'off']])
                @include('organizational-management.partials.field', ['dialog' => 'edit-fund-source', 'name' => 'description', 'label' => 'Description', 'type' => 'textarea'])
            </form>
            <x-slot:footer>
                <button type="button" class="btn btn--secondary" data-modal-close>Cancel</button>
                <button type="submit" class="btn btn--primary" form="edit-fund-source-form"><x-icon concept="save" /> Save changes</button>
            </x-slot:footer>
        </x-modal>
    @endif

    <x-record-dialog-script />
@endif
@endsection
