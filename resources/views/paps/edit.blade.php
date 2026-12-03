@extends('layouts.app')

@section('title', 'Edit ' . $pap->pap_code)
@section('page-title', 'Edit PAP')
@section('page-description', $pap->pap_code . ' · ' . $pap->name)
{{-- Every field shows its own error; the layout keeps session messages only. --}}
@section('flash_summary', 'off')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/pap-monitoring.css') }}?v={{ @filemtime(public_path('css/pap-monitoring.css')) }}">
@endpush

@section('content')
<div class="pm-page">

    <x-page-header :title="'Edit ' . $pap->pap_code"
                   description="Changes apply to every report right away. Google Drive folder names are not renamed."
                   :breadcrumbs="[['PAPs', route('paps.index')], [$pap->pap_code, route('paps.show', $pap)], ['Edit']]" />

    <form method="POST" action="{{ route('paps.update', $pap) }}" class="pm-edit-form">
        @csrf
        @method('PUT')

        <x-panel title="PAP details" :level="2">
            @include('paps.partials.form-fields', ['pap' => $pap])
        </x-panel>

        <div class="form-actions">
            <a href="{{ route('paps.show', $pap) }}" class="btn btn--secondary">Cancel</a>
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
    var invalid = document.querySelector('.pm-edit-form [aria-invalid="true"]');
    if (!invalid) return;
    if (invalid.tomselect) {
        invalid.tomselect.focus();
    } else {
        invalid.focus();
    }
});
</script>
@endpush
