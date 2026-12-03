@extends('layouts.app')

@section('title', 'Reports')
@section('page-title', 'Reports')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/reports.css') }}?v={{ @filemtime(public_path('css/reports.css')) }}">
@endpush

@section('content')
@php
    // Carry the hub's filters (including ?division_id= from the dashboards)
    // into every report link. Only values ReportService::filters() accepted
    // for this user are carried, so an out-of-scope id never travels on.
    $query = array_filter([
        'fiscal_year_id' => $filters['fiscal_year_id'] ?? null,
        'office_id' => $filters['office_id'] ?? null,
        'division_id' => $filters['division_id'] ?? null,
        'organizational_unit_id' => $filters['organizational_unit_id'] ?? null,
        'date_from' => $filters['date_from']?->format('Y-m-d'),
        'date_to' => $filters['date_to']?->format('Y-m-d'),
    ], fn ($v) => $v !== null && $v !== '');
@endphp
<div class="rpt-page">

    <x-page-header title="Choose a report">
        <x-slot:meta>
            <ul class="page-meta">
                <li>Your access covers <strong>{{ $scopeLabel }}</strong></li>
            </ul>
        </x-slot:meta>
    </x-page-header>

    <x-panel id="report-coverage" title="Coverage" description="Set the fiscal year, unit and dates once. Every report below opens with them.">
        @include('reports.partials.filters', [
            'action' => route('reports.index'),
            'statusOptions' => [],
            'dateRangeNote' => 'each report states how it applies the range.',
        ])
    </x-panel>

    <x-panel id="report-list" title="Available reports">
        <ol class="rpt-catalog">
            @foreach($types as $key => $item)
                @php
                    $openUrl = route('reports.generate', ['type' => $key] + $query);
                    $csvUrl = route('reports.generate', ['type' => $key, 'export' => 'csv'] + $query);
                    $printUrl = route('reports.generate', ['type' => $key, 'print' => 1] + $query);
                @endphp
                <li class="rpt-catalog__item">
                    <div class="rpt-catalog__body">
                        <h3>
                            <a href="{{ $openUrl }}">{{ $item['title'] }}</a>
                            <span class="tag">{{ $item['kind'] }}</span>
                        </h3>
                        <p>{{ $item['description'] }}</p>
                        <p class="rpt-catalog__audience"><span>For</span> {{ $item['audience'] }}</p>
                    </div>
                    <div class="rpt-catalog__actions btn-row">
                        <a class="btn btn--secondary btn--sm" href="{{ $csvUrl }}">
                            <x-icon concept="csv" />
                            Download CSV<span class="visually-hidden"> of {{ $item['short'] }}</span>
                        </a>
                        <a class="btn btn--secondary btn--sm" href="{{ $printUrl }}" target="_blank" rel="noopener">
                            <x-icon concept="print" />
                            Print<span class="visually-hidden"> {{ $item['short'] }} (opens in a new tab)</span>
                        </a>
                    </div>
                </li>
            @endforeach
        </ol>
    </x-panel>
</div>
@endsection
