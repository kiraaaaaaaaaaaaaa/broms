@extends('layouts.app')

@use('App\Models\PapActivity')

@section('title', 'Activities')
@section('page-title', 'Activities')


@push('styles')
    <link rel="stylesheet" href="{{ asset('css/activities-ui.css') }}?v={{ @filemtime(public_path('css/activities-ui.css')) }}">
@endpush

@section('content')
@php
    $quarters = [1 => 'Q1', 2 => 'Q2', 3 => 'Q3', 4 => 'Q4'];
    $total = $activities->total();
    // "Add activity" keeps the PAP the list is narrowed to (create ignores a
    // PAP the user does not manage).
    $createUrl = route('activities.create', $filters['pap'] ? ['pap_id' => $filters['pap']] : []);
    // Reset keeps the rows-per-page choice, like the filter bar.
    $perPageQuery = in_array((int) request('per_page'), \App\Http\Controllers\Controller::PER_PAGE_OPTIONS, true) ? ['per_page' => (int) request('per_page')] : [];
    $resetUrl = route('activities.index', $perPageQuery);
@endphp
<div class="act-page">

    <x-page-header title="">
        <x-slot:meta>
            <ul class="page-meta">
                <li><strong>{{ number_format($total) }}</strong> {{ \Illuminate\Support\Str::plural('activity', $total) }}{{ $hasFilters ? ' match' : '' }}</li>
                <li>Showing <strong>{{ $scopeLabel }}</strong></li>
                @if($selectedPap)
                    <li>
                        Under
                        @if(\Illuminate\Support\Facades\Gate::allows('paps.view') && $papOptions->contains('id', $selectedPap->id))
                            <a href="{{ route('paps.show', $selectedPap->id) }}" class="mono">{{ $selectedPap->pap_code }}</a>
                        @else
                            <span class="mono">{{ $selectedPap->pap_code }}</span>
                        @endif
                    </li>
                @endif
            </ul>
        </x-slot:meta>
        @if($canCreate)
            <x-slot:actions>
                <a href="{{ $createUrl }}" class="btn btn--primary"><x-icon concept="add" /> Add activity</a>
            </x-slot:actions>
        @endif
    </x-page-header>

    <x-filter-bar :action="route('activities.index')" label="Filter activities" id="activity"
                  search="Title, location or PAP code" :filtered="$hasFilters">
        <div class="field">
            <label for="activity-pap">PAP</label>
            <select id="activity-pap" name="pap" data-searchable>
                <option value="">All PAPs</option>
                @foreach($papOptions as $pap)
                    <option value="{{ $pap->id }}" @selected($filters['pap'] === (int) $pap->id)>{{ $pap->pap_code }}: {{ \Illuminate\Support\Str::limit($pap->name, 48) }}</option>
                @endforeach
                @if($selectedPap && ! $papOptions->contains('id', $selectedPap->id))
                    <option value="{{ $selectedPap->id }}" selected>{{ $selectedPap->pap_code }}</option>
                @endif
            </select>
        </div>

        <div class="field">
            <label for="activity-status">Status</label>
            <select id="activity-status" name="status" aria-describedby="activity-status-help">
                <option value="">Any status</option>
                @foreach($statusOptions as $option)
                    <option value="{{ $option }}" @selected($filters['status'] === $option)>{{ $option }}</option>
                @endforeach
            </select>
        </div>

        <div class="field">
            <label for="activity-quarter">Quarter</label>
            <select id="activity-quarter" name="quarter">
                <option value="">Any quarter</option>
                @foreach($quarters as $q => $label)
                    <option value="{{ $q }}" @selected($filters['quarter'] === $q)>{{ $label }}</option>
                @endforeach
            </select>
        </div>

        <p class="field-help act-filters__note" id="activity-status-help">
            Status is worked out from the dates and tasks, as in the Activity Monitoring report: Delayed once the end date passes or a task is past due.
        </p>
    </x-filter-bar>

    @if($activities->isEmpty())
        <div class="panel">
            @if($hasFilters)
                <x-empty icon="activities"
                         title="No activities match these filters"
                         body="Try another status or quarter, or clear the search."
                         :action="['label' => 'Reset filters', 'href' => $resetUrl]" />
            @else
                <x-empty icon="activities"
                         title="No activities yet"
                         :body="'No activities are recorded under the PAPs of ' . $scopeLabel . '.'"
                         :action="$canCreate ? ['label' => 'Add activity', 'href' => $createUrl] : null" />
            @endif
        </div>
    @else
        <div class="table-toolbar">
            <x-column-toggle for="activities" />
        </div>

        <div class="table-wrap">
            <table class="table act-table" data-table-id="activities" data-col-toggle>
                <caption class="visually-hidden">Activities, {{ $activities->firstItem() }} to {{ $activities->lastItem() }} of {{ number_format($total) }}</caption>
                <thead>
                    <tr>
                        <th scope="col" data-col="activity" data-col-required>Activity</th>
                        <th scope="col" data-col="pap">PAP</th>
                        <th scope="col" data-col="schedule">Schedule</th>
                        <th scope="col" data-col="focal" data-col-priority="low">Focal person</th>
                        <th scope="col" data-col="tasks" data-col-priority="low" class="num">Tasks</th>
                        <th scope="col" data-col="progress" class="act-col-progress">Progress</th>
                        <th scope="col" data-col="status">Status</th>
                        <th scope="col" data-col="actions" data-col-label="Actions" data-col-required><span class="visually-hidden">Actions</span></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($activities as $activity)
                        @php
                            [$pill, $pillLabel] = PapActivity::monitoringPill($activity->monitoringStatus());
                            $progress = min(100, max(0, $activity->progress));
                        @endphp
                        <tr>
                            <td>
                                <a href="{{ route('activities.show', $activity) }}">{{ $activity->title }}</a>
                                <span class="act-sub">{{ $activity->location ?: 'No location set' }}</span>
                            </td>
                            <td>
                                @if($activity->pap)
                                    @if(in_array((int) $activity->pap_id, $linkablePapIds, true))
                                        <a href="{{ route('paps.show', $activity->pap) }}" class="mono">{{ $activity->pap->pap_code }}</a>
                                    @else
                                        <span class="mono">{{ $activity->pap->pap_code }}</span>
                                    @endif
                                    <span class="act-sub">{{ \Illuminate\Support\Str::limit($activity->pap->name, 60) }}</span>
                                @else
                                    <span class="nil">—</span>
                                @endif
                            </td>
                            <td class="nowrap tnum">
                                @if($activity->start_date || $activity->end_date)
                                    {{ $activity->start_date?->display() ?? '—' }}
                                    @if($activity->end_date && (! $activity->start_date || ! $activity->end_date->isSameDay($activity->start_date)))
                                        <span class="act-sub">to {{ $activity->end_date->display() }}</span>
                                    @endif
                                @else
                                    <span class="nil">—</span>
                                @endif
                                @if($activity->quarter)
                                    <span class="act-sub">Q{{ ltrim((string) $activity->quarter, 'Qq') }}</span>
                                @endif
                            </td>
                            <td>
                                @if($activity->focalPerson)
                                    {{ $activity->focalPerson->name }}
                                @else
                                    <span class="nil">Unassigned</span>
                                @endif
                            </td>
                            <td class="num">{{ $activity->tasks_count }}</td>
                            <td class="act-col-progress">
                                @include('reports.partials.bar', ['value' => $activity->tasks_count ? $progress : null, 'label' => 'Progress of ' . $activity->title])
                            </td>
                            <td><x-status :status="$pill" :label="$pillLabel" /></td>
                            <td class="table__actions">
                                @if(in_array((int) $activity->pap_id, $editablePapIds, true))
                                    <a href="{{ route('activities.edit', $activity) }}" class="btn btn--ghost btn--sm btn--icon"
                                       aria-label="Edit {{ $activity->title }}" title="Edit activity">
                                        <x-icon concept="edit" />
                                    </a>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        <x-pagination :paginator="$activities" label="activities" />
    @endif
</div>
@endsection
