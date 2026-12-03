@extends('layouts.app')

@section('title', 'PAPs')
@section('page-title', 'PAPs')
{{-- The Add PAP dialog shows every error next to its field. --}}
@section('flash_summary', 'off')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/pap-monitoring.css') }}?v={{ @filemtime(public_path('css/pap-monitoring.css')) }}">
@endpush

@section('content')
@php
    $canAdd = $canCreate && $formDivisions->isNotEmpty();
    $total = $paps->total();
    // Reset keeps the rows-per-page choice, like the filter bar.
    $perPageQuery = in_array((int) request('per_page'), \App\Http\Controllers\Controller::PER_PAGE_OPTIONS, true) ? ['per_page' => (int) request('per_page')] : [];
    $resetUrl = route('paps.index', $perPageQuery);
@endphp
<div class="pm-page">

    <x-page-header title="">
        <x-slot:meta>
            <ul class="page-meta">
                <li><strong>{{ number_format($total) }}</strong> {{ $total === 1 ? 'PAP' : 'PAPs' }}{{ $hasFilters ? ' match' : '' }}</li>
            </ul>
        </x-slot:meta>
        @if($canAdd)
            <x-slot:actions>
                <button type="button" class="btn btn--primary" data-modal-open="add-pap">
                    <x-icon concept="add" /> Add PAP
                </button>
            </x-slot:actions>
        @endif
    </x-page-header>

    <x-filter-bar :action="route('paps.index')" label="Filter PAPs" id="pap"
                  search="Name, PAP code or description" :filtered="$hasFilters">
        <div class="field">
            <label for="pap-fiscal_year_id">Fiscal year</label>
            <select name="fiscal_year_id" id="pap-fiscal_year_id">
                <option value="">All fiscal years</option>
                @foreach($fiscalYears as $year)
                    <option value="{{ $year->id }}" @selected((string) request('fiscal_year_id') === (string) $year->id)>FY {{ $year->year }}</option>
                @endforeach
            </select>
        </div>

        @if($divisions->count() > 1)
            <div class="field">
                <label for="pap-division_id">Division</label>
                <select name="division_id" id="pap-division_id" data-searchable>
                    <option value="">All divisions</option>
                    @foreach($divisions as $division)
                        <option value="{{ $division->id }}" @selected((string) request('division_id') === (string) $division->id)>{{ $division->name }}</option>
                    @endforeach
                </select>
            </div>
        @endif

        <div class="field">
            <label for="pap-status_id">Status</label>
            <select name="status_id" id="pap-status_id">
                <option value="">Any status</option>
                @foreach($statuses as $status)
                    <option value="{{ $status->id }}" @selected((string) request('status_id') === (string) $status->id)>{{ $status->name }}</option>
                @endforeach
            </select>
        </div>
    </x-filter-bar>

    @if($paps->isEmpty())
        <div class="panel">
            @if($hasFilters)
                <x-empty icon="paps"
                         title="No PAPs match these filters"
                         body="Try another fiscal year or status, or clear the search."
                         :action="['label' => 'Reset filters', 'href' => $resetUrl]" />
            @else
                <x-empty icon="paps"
                         title="No PAPs yet"
                         :body="$canAdd ? 'Add the first PAP for this fiscal year, then its activities and budget lines.' : 'No PAP is registered for your sector, division or section yet.'">
                    @if($canAdd)
                        <x-slot:action>
                            <button type="button" class="btn btn--primary" data-modal-open="add-pap"><x-icon concept="add" /> Add PAP</button>
                        </x-slot:action>
                    @endif
                </x-empty>
            @endif
        </div>
    @else
        <div class="table-toolbar">
            <x-column-toggle for="paps" />
        </div>

        <div class="table-wrap">
            <table class="table" data-table-id="paps" data-col-toggle>
                <caption class="visually-hidden">PAPs, {{ $paps->firstItem() }} to {{ $paps->lastItem() }} of {{ number_format($total) }}</caption>
                <thead>
                    <tr>
                        <th scope="col" data-col="pap" data-col-required>PAP</th>
                        <th scope="col" data-col="fiscal_year">Fiscal year</th>
                        <th scope="col" data-col="division" data-col-priority="low">Division</th>
                        <th scope="col" data-col="focal" data-col-priority="low">Focal person</th>
                        <th scope="col" data-col="activities" class="num">Activities</th>
                        <th scope="col" data-col="tasks" class="num">Tasks</th>
                        <th scope="col" data-col="status">Status</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($paps as $pap)
                        @php [$pill, $pillLabel] = \App\Models\PapStatus::pill($pap->status?->name); @endphp
                        <tr>
                            <td>
                                <a href="{{ route('paps.show', $pap) }}">{{ $pap->name }}</a>
                                <span class="pm-sub pm-mono">{{ $pap->pap_code ?: 'No PAP code' }}</span>
                            </td>
                            <td class="tnum">{!! $pap->fiscalYear?->year ? 'FY ' . e($pap->fiscalYear->year) : '<span class="nil">—</span>' !!}</td>
                            <td>{!! $pap->division ? e($pap->division->name) : '<span class="nil">—</span>' !!}</td>
                            <td>{!! $pap->focalUser ? e($pap->focalUser->name) : '<span class="nil">Unassigned</span>' !!}</td>
                            <td class="num">
                                @if($canViewActivities && $pap->activities_count > 0)
                                    <a href="{{ route('activities.index', ['pap' => $pap->id]) }}" aria-label="{{ $pap->activities_count }} {{ \Illuminate\Support\Str::plural('activity', $pap->activities_count) }} under {{ $pap->pap_code }}">{{ $pap->activities_count }}</a>
                                @else
                                    {{ $pap->activities_count }}
                                @endif
                            </td>
                            <td class="num">
                                @if($pap->tasks_count > 0)
                                    <a href="{{ route('tasks.index', ['pap' => $pap->id]) }}" aria-label="{{ $pap->tasks_count }} {{ \Illuminate\Support\Str::plural('task', $pap->tasks_count) }} under {{ $pap->pap_code }}">{{ $pap->tasks_count }}</a>
                                @else
                                    {{ $pap->tasks_count }}
                                @endif
                            </td>
                            <td><x-status :status="$pill" :label="$pillLabel" /></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        <x-pagination :paginator="$paps" label="PAPs" />
    @endif
</div>

@if($canAdd)
    <x-modal id="add-pap" title="Add PAP" description="Register a Program, Activity or Project for a fiscal year." size="lg" :open="$errors->any()">
        <form action="{{ route('paps.store') }}" method="POST" id="add-pap-form">
            @csrf
            @include('paps.partials.form-fields', ['pap' => null])
        </form>
        <x-slot:footer>
            <button type="button" class="btn btn--secondary" data-modal-close>Cancel</button>
            <button type="submit" class="btn btn--primary" form="add-pap-form"><x-icon concept="save" /> Save PAP</button>
        </x-slot:footer>
    </x-modal>
@endif
@endsection
