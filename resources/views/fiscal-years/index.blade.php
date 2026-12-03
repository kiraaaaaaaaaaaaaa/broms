@extends('layouts.app')

@section('title', 'Fiscal years')
@section('page-title', 'Fiscal years')

{{-- Field errors are shown inside the dialog that was submitted. --}}
@section('flash_summary', 'off')

@push('styles')
<link rel="stylesheet" href="{{ asset('css/admin-ui.css') }}?v={{ @filemtime(public_path('css/admin-ui.css')) }}">
@endpush

@php
$status = is_string(request('status')) ? ucfirst(strtolower(request('status'))) : null;
$status = in_array($status, ['Draft', 'Active', 'Closed'], true) ? $status : null;
$filtered = filled(request('search')) || $status;
$canManage = auth()->user()->can('organization-management.update');
$canPaps = auth()->user()->can('paps.view');
$heading = $status ? $status . ' fiscal years' : 'All fiscal years';
$indexUrl = route('fiscal-years.index');

$editing = old('_dialog') === 'edit-fiscal-year' && old('fiscal_year_id');
$editAction = $editing
? route('fiscal-years.update', old('fiscal_year_id'))
: ($fiscalYears->first() ? route('fiscal-years.update', $fiscalYears->first()) : null);
@endphp

@section('content')
<div class="admin-page">

    <x-page-header :title="$heading">
        <x-slot:meta>
            <ul class="page-meta">
                <li>
                    @if($activeFiscalYear)
                    Active year: <strong>FY {{ $activeFiscalYear->year }}</strong>
                    ({{ $activeFiscalYear->start_date->display() }} – {{ $activeFiscalYear->end_date->display() }})
                    @else
                    <x-icon concept="warning" /> No active fiscal year
                    @endif
                </li>
                <li><a href="{{ $indexUrl }}" @if(!$status) aria-current="true" @endif><strong>{{ number_format($counts['total']) }}</strong> {{ \Illuminate\Support\Str::plural('fiscal year', $counts['total']) }}</a></li>
                <li><a href="{{ $indexUrl }}?status=draft" @if($status==='Draft' ) aria-current="true" @endif><strong>{{ number_format($counts['draft']) }}</strong> draft</a></li>
                <li><a href="{{ $indexUrl }}?status=closed" @if($status==='Closed' ) aria-current="true" @endif><strong>{{ number_format($counts['closed']) }}</strong> closed</a></li>
            </ul>
        </x-slot:meta>
        @if($canManage)
        <x-slot:actions>
            <button type="button" class="btn btn--primary" data-modal-open="add-fiscal-year">
                <x-icon concept="add" /> Add fiscal year
            </button>
        </x-slot:actions>
        @endif
    </x-page-header>

    <x-filter-bar :action="$indexUrl" label="Filter fiscal years" id="fy-filter" search="Year, for example 2026" :filtered="$filtered">
        <div class="field">
            <label for="fy-filter-status">Status</label>
            <select id="fy-filter-status" name="status">
                <option value="">All statuses</option>
                <option value="draft" @selected($status==='Draft' )>Draft</option>
                <option value="active" @selected($status==='Active' )>Active</option>
                <option value="closed" @selected($status==='Closed' )>Closed</option>
            </select>
        </div>
    </x-filter-bar>

    @if($fiscalYears->isEmpty())
    <x-empty icon="fiscal-years" :title="$filtered ? 'No fiscal years match these filters' : 'No fiscal years yet'" :body="$filtered ? 'Change the search or status, or reset the filters.' : ($canManage ? 'Add the current fiscal year, then activate it so PAPs can be filed under it.' : 'An administrator adds fiscal years here.')" :action="$filtered ? ['label' => 'Reset filters', 'href' => route('fiscal-years.index', request()->only('per_page'))] : null" />
    @else
    <div class="table-toolbar">
        <x-column-toggle for="fiscal-years" />
    </div>

    <div class="table-wrap">
        <table class="table" data-table-id="fiscal-years" data-col-toggle>
            <caption class="visually-hidden">Fiscal years</caption>
            <thead>
                <tr>
                    <th scope="col" data-col="year" data-col-required>Fiscal year</th>
                    <th scope="col" data-col="starts">Starts</th>
                    <th scope="col" data-col="ends">Ends</th>
                    <th scope="col" class="num" data-col="paps" data-col-priority="low">PAPs</th>
                    <th scope="col" data-col="status">Status</th>
                    @if($canManage)
                    <th scope="col" data-col="actions" data-col-label="Actions" data-col-required><span class="visually-hidden">Actions</span></th>
                    @endif
                </tr>
            </thead>
            <tbody>
                @foreach($fiscalYears as $fiscalYear)
                <tr>
                    <th scope="row"><span class="cell-title">FY {{ $fiscalYear->year }}</span></th>
                    <td>{{ $fiscalYear->start_date?->display() ?? '—' }}</td>
                    <td>{{ $fiscalYear->end_date?->display() ?? '—' }}</td>
                    <td class="num">
                        @if($canPaps && $fiscalYear->paps_count > 0)
                        <a href="{{ route('paps.index', ['fiscal_year_id' => $fiscalYear->id]) }}" aria-label="{{ $fiscalYear->paps_count }} {{ \Illuminate\Support\Str::plural('PAP', $fiscalYear->paps_count) }} in FY {{ $fiscalYear->year }}">{{ number_format($fiscalYear->paps_count) }}</a>
                        @else
                        {{ number_format($fiscalYear->paps_count) }}
                        @endif
                    </td>
                    <td>
                        <x-status kind="state" :status="$fiscalYear->status" />
                    </td>
                    @if($canManage)
                    <td class="table__actions">
                        <div class="btn-row" role="group" aria-label="Actions for FY {{ $fiscalYear->year }}">
                            <button type="button" class="btn btn--secondary btn--sm" data-modal-open="edit-fiscal-year" data-action="{{ route('fiscal-years.update', $fiscalYear) }}" data-record="{{ json_encode([
                                                    'fiscal_year_id' => $fiscalYear->id,
                                                    'year' => $fiscalYear->year,
                                                    'start_date' => $fiscalYear->start_date?->format('Y-m-d'),
                                                    'end_date' => $fiscalYear->end_date?->format('Y-m-d'),
                                                    '_label' => 'FY ' . $fiscalYear->year,
                                                ]) }}">
                                <x-icon concept="edit" /> Edit<span class="visually-hidden"> FY {{ $fiscalYear->year }}</span>
                            </button>

                            @if($fiscalYear->status === 'Draft')
                            <x-confirm :action="route('fiscal-years.activate', $fiscalYear)" method="PATCH" label="Activate" icon="activate" tone="secondary" :confirm-label="'Confirm: activate FY ' . $fiscalYear->year" :description="$activeFiscalYear
            ? 'FY ' . $activeFiscalYear->year . ' will be moved back to Draft.'
            : 'New PAPs will be filed under FY ' . $fiscalYear->year . '.'" />
                            @elseif($fiscalYear->status === 'Active')
                            <x-confirm :action="route('fiscal-years.deactivate', $fiscalYear)" method="PATCH" label="Deactivate" tone="secondary" :confirm-label="'Confirm: deactivate FY ' . $fiscalYear->year" description="This fiscal year will return to Draft and can be activated again later." />
                            @endif

                            @if($fiscalYear->status !== 'Closed')
                            <x-confirm :action="route('fiscal-years.close', $fiscalYear)" method="PATCH" label="Close" icon="lock" :confirm-label="'Confirm: close FY ' . $fiscalYear->year" description="A closed fiscal year cannot be activated again." />
                            @endif
                        </div>
                    </td>
                    @endif
                </tr>
                @endforeach
            </tbody>
        </table>
    </div>

    <x-pagination :paginator="$fiscalYears" label="fiscal years" />
    @endif
</div>

@if($canManage)
<x-modal id="add-fiscal-year" title="Add fiscal year" description="New fiscal years start as drafts. Activate one when its year begins." :open="old('_dialog') === 'add-fiscal-year'">
    <form method="POST" action="{{ route('fiscal-years.store') }}" id="add-fiscal-year-form" class="dialog-form">
        @csrf
        <input type="hidden" name="_dialog" value="add-fiscal-year">
        @include('organizational-management.partials.field', ['dialog' => 'add-fiscal-year', 'name' => 'year', 'label' => 'Year', 'type' => 'number', 'required' => true, 'value' => now()->year + 1, 'attrs' => ['min' => 2000, 'max' => 2100]])
        <div class="field-grid">
            @include('organizational-management.partials.field', ['dialog' => 'add-fiscal-year', 'name' => 'start_date', 'label' => 'Start date', 'type' => 'date', 'required' => true])
            @include('organizational-management.partials.field', ['dialog' => 'add-fiscal-year', 'name' => 'end_date', 'label' => 'End date', 'type' => 'date', 'required' => true, 'help' => 'Must be after the start date.'])
        </div>
    </form>
    <x-slot:footer>
        <button type="button" class="btn btn--secondary" data-modal-close>Cancel</button>
        <button type="submit" class="btn btn--primary" form="add-fiscal-year-form">
            <x-icon concept="save" /> Save fiscal year</button>
    </x-slot:footer>
</x-modal>

@if($editAction)
<x-modal id="edit-fiscal-year" title="Edit fiscal year" :open="(bool) $editing">
    <form method="POST" action="{{ $editAction }}" id="edit-fiscal-year-form" class="dialog-form" data-record-form>
        @csrf
        @method('PUT')
        <input type="hidden" name="_dialog" value="edit-fiscal-year">
        <input type="hidden" name="fiscal_year_id" value="{{ old('fiscal_year_id') }}">
        @include('organizational-management.partials.field', ['dialog' => 'edit-fiscal-year', 'name' => 'year', 'label' => 'Year', 'type' => 'number', 'required' => true, 'attrs' => ['min' => 2000, 'max' => 2100]])
        <div class="field-grid">
            @include('organizational-management.partials.field', ['dialog' => 'edit-fiscal-year', 'name' => 'start_date', 'label' => 'Start date', 'type' => 'date', 'required' => true])
            @include('organizational-management.partials.field', ['dialog' => 'edit-fiscal-year', 'name' => 'end_date', 'label' => 'End date', 'type' => 'date', 'required' => true, 'help' => 'Must be after the start date.'])
        </div>
    </form>
    <x-slot:footer>
        <button type="button" class="btn btn--secondary" data-modal-close>Cancel</button>
        <button type="submit" class="btn btn--primary" form="edit-fiscal-year-form">
            <x-icon concept="save" /> Save changes</button>
    </x-slot:footer>
</x-modal>
@endif

<x-record-dialog-script />
@endif
@endsection
