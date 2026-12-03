@extends('layouts.app')

@section('title', 'Add activity')
@section('page-title', 'Add activity')

{{-- Every field shows its own error; the layout keeps session messages only. --}}
@section('flash_summary', 'off')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/activities-ui.css') }}?v={{ @filemtime(public_path('css/activities-ui.css')) }}">
@endpush

@section('content')
@php
    // Coming from a PAP page (?pap_id=): the breadcrumb and Cancel lead back
    // to that PAP, never to url()->previous().
    $cancelUrl = $canViewContextPap
        ? route('paps.show', $contextPap->id)
        : route('activities.index', $contextPap ? ['pap' => $contextPap->id] : []);

    $breadcrumbs = $contextPap
        ? array_values(array_filter([
            \Illuminate\Support\Facades\Gate::allows('paps.view') ? ['PAPs', route('paps.index')] : null,
            [$contextPap->pap_code, $canViewContextPap ? route('paps.show', $contextPap->id) : null],
            ['Add activity'],
        ]))
        : [['Activities', route('activities.index')], ['Add activity']];
@endphp
<div class="act-page">

    <x-page-header title="Add activity"
                   :description="$contextPap ? 'Under ' . $contextPap->pap_code . ': ' . $contextPap->name : 'Register an activity under one of your PAPs.'"
                   :breadcrumbs="$breadcrumbs" />

    <form action="{{ route('activities.store') }}" method="POST" class="act-form">
        @csrf

        @include('activities.partials.form-fields', ['activity' => null, 'selectedPapId' => $contextPap?->id])

        <div class="form-actions">
            <a href="{{ $cancelUrl }}" class="btn btn--secondary">Cancel</a>
            <button type="submit" class="btn btn--primary" @disabled($paps->isEmpty())>
                <x-icon concept="save" /> Save activity
            </button>
        </div>
    </form>
</div>
@endsection

@push('scripts')
<script>
// Land on the first field with an error after a failed save. Runs after the
// searchable dropdowns (select.js, deferred) are built, so an enhanced
// select gets focus on its visible box.
document.addEventListener('DOMContentLoaded', function () {
    var invalid = document.querySelector('.act-form [aria-invalid="true"]');
    if (!invalid) return;
    if (invalid.tomselect) {
        invalid.tomselect.focus();
    } else {
        invalid.focus();
    }
});
</script>
@endpush
