@extends('layouts.app')

{{--
    Staff dashboard = My Work.
    DashboardController@staffDashboard passes $mw (MyWorkController::workspaceData,
    the same builder /my-work uses), $upcomingActivities and $pendingReviewCount.
--}}
@php
    $mw ??= \App\Http\Controllers\MyWorkController::workspaceData(auth()->user(), request());
@endphp

@section('title', 'My Work')
@section('page-title', 'My Work')

@section('content')
    @include('my-work.partials.header', ['mw' => $mw, 'pendingReviewCount' => $pendingReviewCount ?? 0])
    @include('my-work.partials.tabs', ['current' => 'list'])

    @include('my-work.partials.shell', ['mw' => $mw])

    @isset($upcomingActivities)
        <div class="mw-below">
            <x-dashboard.upcoming-activities :activities="$upcomingActivities" />
        </div>
    @endisset
@endsection
