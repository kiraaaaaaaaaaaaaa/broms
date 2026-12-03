@extends('layouts.app')

@section('title', 'Edit ' . $activity->title)
@section('page-title', 'Edit activity')

{{-- Every field shows its own error; the layout keeps session messages only. --}}
@section('flash_summary', 'off')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/activities-ui.css') }}?v={{ @filemtime(public_path('css/activities-ui.css')) }}">
@endpush

@section('content')
@php
    // Hierarchy, not history: PAPs > PAP > Activity > Edit.
    $breadcrumbs = array_values(array_filter([
        $canViewPap ? ['PAPs', route('paps.index')] : ['Activities', route('activities.index')],
        $activity->pap ? [$activity->pap->pap_code, $canViewPap ? route('paps.show', $activity->pap) : null] : null,
        [$activity->title, route('activities.show', $activity)],
        ['Edit'],
    ]));
@endphp
<div class="act-page">

    <x-page-header :title="'Edit ' . $activity->title"
                   description="Changes show on the activity page, the calendar and the Activity Monitoring report right away."
                   :breadcrumbs="$breadcrumbs" />

    <form action="{{ route('activities.update', $activity) }}" method="POST" class="act-form">
        @csrf
        @method('PUT')

        @include('activities.partials.form-fields', ['activity' => $activity, 'selectedPapId' => $activity->pap_id])

        <div class="form-actions">
            <a href="{{ route('activities.show', $activity) }}" class="btn btn--secondary">Cancel</a>
            <button type="submit" class="btn btn--primary"><x-icon concept="save" /> Save changes</button>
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
