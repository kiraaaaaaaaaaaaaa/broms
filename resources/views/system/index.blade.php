@extends('layouts.app')

@section('title', 'System settings')
@section('page-title', 'System settings')
{{-- Field errors are shown next to the fields of the form that was sent. --}}
@section('flash_summary', 'off')

@push('styles')
<link rel="stylesheet" href="{{ asset('css/admin-ui.css') }}?v={{ @filemtime(public_path('css/admin-ui.css')) }}">
@if(($systemMode ?? null) !== 'demo')
<link rel="stylesheet" href="{{ asset('css/system.css') }}?v={{ @filemtime(public_path('css/system.css')) }}">
@endif
@endpush

@section('content')
<div class="admin-page system-page">

    <x-page-header :title="$tabs[$tab]['label']"
                   :description="$tabs[$tab]['description'] ?? null" />

    {{-- One link per section of System settings (SystemSettingsController::TABS).
         The strip appears once a second section (e.g. Numbering) exists. --}}
    @if(count($tabs) > 1)
        <nav class="tabs system-tabs" aria-label="System settings sections">
            @foreach($tabs as $key => $meta)
                <a href="{{ route('system.index', ['tab' => $key]) }}"
                   class="tabs__tab"
                   @if($key === $tab) aria-current="page" @endif>{{ $meta['label'] }}</a>
            @endforeach
        </nav>
    @endif

    @include($tabs[$tab]['view'])

</div>
@endsection
