@extends('layouts.app')

@section('title', $reportTitle)
@section('page-title', $reportTitle)
@section('page-description', $meta['description'])

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/reports.css') }}?v={{ @filemtime(public_path('css/reports.css')) }}">
@endpush

@section('content')
@php
    $query = array_filter(request()->except(['print', 'export', 'page']), fn ($v) => is_scalar($v) && $v !== '');
    $csvUrl = route('reports.generate', ['type' => $type, 'export' => 'csv'] + $query);
    $printUrl = route('reports.generate', ['type' => $type, 'print' => 1] + $query);
    $hubQuery = array_intersect_key($query, array_flip(['fiscal_year_id', 'office_id', 'division_id', 'organizational_unit_id', 'date_from', 'date_to']));
@endphp
<div class="rpt-page">

    <x-page-header :title="$reportTitle"
                   :description="$filterSummary"
                   :breadcrumbs="[['Reports', route('reports.index', $hubQuery)], [$meta['short']]]">
        <x-slot:meta>
            <ul class="page-meta">
                <li>Generated {{ $generatedAt->displayTime() }} PHT</li>
                <li>Your access covers <strong>{{ $scopeLabel }}</strong></li>
            </ul>
        </x-slot:meta>
        <x-slot:actions>
            <a class="btn btn--secondary" href="{{ $csvUrl }}">
                <x-icon concept="csv" /> Download CSV
            </a>
            <a class="btn btn--secondary" href="{{ $printUrl }}" target="_blank" rel="noopener">
                <x-icon concept="print" /> Print view<span class="visually-hidden"> (opens in a new tab)</span>
            </a>
        </x-slot:actions>
    </x-page-header>

    <x-panel id="report-filters" title="Coverage">
        @include('reports.partials.filters', ['action' => route('reports.generate', $type)])
    </x-panel>

    <x-panel id="report-result" title="Results" :description="'For ' . $meta['audience']">
        @include('reports.partials.' . $type, ['print' => false])
    </x-panel>
</div>
@endsection
