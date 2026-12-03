@extends('layouts.app')

@section('title', 'Act-as history')
@section('page-title', 'Act-as history')

@push('styles')
<link rel="stylesheet" href="{{ asset('css/admin-ui.css') }}?v={{ @filemtime(public_path('css/admin-ui.css')) }}">
@endpush

@php
    $filtered = collect($filters)->filter()->isNotEmpty();
    $indexUrl = route('impersonate.index');
@endphp

@section('content')
<div class="admin-page">

    <x-page-header title="Act-as history"
                   description="Every time an administrator acted as another user: who, as whom, when, for how long and why. Things done while acting also show in each record's history as “Admin (acting as person)”." />

    <x-filter-bar :action="$indexUrl" label="Filter the act-as history" id="act-as-filter" :filtered="$filtered">
        <div class="field">
            <label for="act-as-filter-who">Administrator</label>
            <select id="act-as-filter-who" name="who" data-searchable>
                <option value="">Everyone</option>
                @foreach($admins as $admin)
                    <option value="{{ $admin->id }}" @selected($filters['who'] === (string) $admin->id)>{{ $admin->name }}</option>
                @endforeach
            </select>
        </div>
        <div class="field">
            <label for="act-as-filter-target">Acted as</label>
            <select id="act-as-filter-target" name="target" data-searchable>
                <option value="">Anyone</option>
                @foreach($targets as $person)
                    <option value="{{ $person->id }}" @selected($filters['target'] === (string) $person->id)>{{ $person->name }}</option>
                @endforeach
            </select>
        </div>
        <div class="field">
            <label for="act-as-filter-from">Started from</label>
            <input type="date" id="act-as-filter-from" name="from" value="{{ $filters['from'] }}">
        </div>
        <div class="field">
            <label for="act-as-filter-to">Started until</label>
            <input type="date" id="act-as-filter-to" name="to" value="{{ $filters['to'] }}">
        </div>
    </x-filter-bar>

    @if($logs->isEmpty())
        <x-empty icon="history"
                 :title="$filtered ? 'No visits match these filters' : 'Nobody has acted as another user yet'"
                 :body="$filtered ? 'Change the filters, or reset them.' : 'Administrators can use “Act as…” in the account menu or on the Users page.'"
                 :action="$filtered ? ['label' => 'Reset filters', 'href' => route('impersonate.index', request()->only('per_page'))] : null" />
    @else
        <div class="table-toolbar">
            <x-column-toggle for="act-as-history" />
        </div>

        <div class="table-wrap">
            <table class="table" data-table-id="act-as-history" data-col-toggle>
                <caption class="visually-hidden">Act-as history</caption>
                <thead>
                    <tr>
                        <th scope="col" data-col="started" data-col-required>Started</th>
                        <th scope="col" data-col="who" data-col-required>Administrator</th>
                        <th scope="col" data-col="target" data-col-required>Acted as</th>
                        <th scope="col" data-col="ended">Ended</th>
                        <th scope="col" data-col="duration">Duration</th>
                        <th scope="col" data-col="reason">Reason</th>
                        <th scope="col" data-col="end_reason">How it ended</th>
                        <th scope="col" data-col="ip" data-col-priority="low">IP address</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($logs as $log)
                        <tr>
                            <td class="nowrap">
                                <time datetime="{{ $log->started_at->toIso8601String() }}">{{ $log->started_at->displayTime() }}</time>
                            </td>
                            <th scope="row">
                                <span class="cell-title">{{ $log->impersonator?->name ?? 'Deleted user' }}</span>
                            </th>
                            <td>{{ $log->target?->name ?? 'Deleted user' }}</td>
                            <td class="nowrap">
                                @if($log->ended_at)
                                    <time datetime="{{ $log->ended_at->toIso8601String() }}">{{ $log->ended_at->displayTime() }}</time>
                                @else
                                    <x-status status="In Progress" label="Still acting" />
                                @endif
                            </td>
                            <td class="nowrap">{!! $log->durationLabel() ? e($log->durationLabel()) : '<span class="nil">—</span>' !!}</td>
                            <td>{!! filled($log->reason) ? e($log->reason) : '<span class="nil">—</span>' !!}</td>
                            <td>{!! $log->endLabel() ? e($log->endLabel()) : '<span class="nil">—</span>' !!}</td>
                            <td>{!! filled($log->ip) ? '<span class="code">' . e($log->ip) . '</span>' : '<span class="nil">—</span>' !!}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        <x-pagination :paginator="$logs" label="visits" />
    @endif
</div>
@endsection
