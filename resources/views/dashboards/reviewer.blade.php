@extends('layouts.app')

@section('title', 'Review overview')
@section('page-title', 'Review overview')


@pushOnce('styles', 'dashboards-ui-css')
<link rel="stylesheet" href="{{ asset('css/dashboards-ui.css') }}?v={{ @filemtime(public_path('css/dashboards-ui.css')) }}">
@endPushOnce

@section('content')

<div class="dashboard-page dash-page">

    <x-dashboard.context :context="$context" />

    <div class="dashboard-masonry">

        <div class="dashboard-masonry-left">

            {{-- WAITING FOR YOU --}}
            <x-panel :level="2" id="review-queue" title="Waiting for your review" description="Forwarded to your step and not yet completed or returned. Same list as My Work, Waiting for my review." variant="action" class="dash-panel">
                <x-slot:actions>
                    <a href="{{ route('my-work.reviews') }}" class="btn btn--ghost btn--sm" title="Formerly the Action Center"><x-icon concept="my-reviews" /> Open my review list</a>
                </x-slot:actions>
                <x-dashboard.review-list :reviews="$myPendingReviews" empty="Nothing is waiting for your review." />
            </x-panel>

            @if($upNextReviews->isNotEmpty())
                <x-panel :level="2" title="Coming to you next" description="You are a reviewer on the current step, but the assignee has not forwarded it yet." class="dash-panel">
                    <x-slot:actions>
                        <span class="dash-panel-count">{{ $upNextReviews->count() }}</span>
                    </x-slot:actions>
                    <x-dashboard.review-list :reviews="$upNextReviews" :up-next="true" />
                </x-panel>
            @endif

            {{-- HISTORY --}}
            <x-panel :level="2" title="Recently finished" description="Your last 10 completed or returned reviews." class="dash-panel">
                <x-slot:actions>
                    <span class="dash-panel-count">{{ $finishedThisYear }} this year</span>
                </x-slot:actions>

                <div class="table-wrap">
                    <table class="table">
                        <thead>
                            <tr>
                                <th scope="col">Task</th>
                                <th scope="col">PAP</th>
                                <th scope="col">Your decision</th>
                                <th scope="col">Task status now</th>
                                <th scope="col">Decided</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($reviewHistory as $review)
                                <tr>
                                    <th scope="row">
                                        @if($review->task)
                                            <a href="{{ route('tasks.show', $review->task->id) }}">{{ $review->task->title }}</a>
                                        @else
                                            Task removed
                                        @endif
                                    </th>
                                    <td><x-dashboard.pap-code :id="$review->task?->pap_id" :code="$review->task?->pap?->pap_code" :general="(bool) $review->task?->isGeneral()" /></td>
                                    <td><x-status :status="$review->status" /></td>
                                    <td><x-status :status="$review->task?->status?->name" /></td>
                                    <td class="dash-date">
                                        @php $decided = $review->reviewed_at ?? $review->returned_at ?? $review->updated_at; @endphp
                                        @if($decided)<time datetime="{{ $decided->toDateString() }}">{{ $decided->display() }}</time>@else<span class="nil">—</span>@endif
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="5"><x-empty compact title="No finished reviews yet" body="Reviews you complete or return are listed here." /></td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </x-panel>

        </div>

        <div class="dashboard-masonry-right">

            @if($myTaskList->isNotEmpty())
                <x-panel :level="2" title="Tasks assigned to you" class="dash-panel">
                    <x-slot:actions>
                        <a href="{{ route('my-work.tasks') }}" class="btn btn--ghost btn--sm" title="Formerly My Tasks"><x-icon concept="my-tasks" /> Open tasks assigned to me</a>
                    </x-slot:actions>
                    <x-dashboard.task-queue :tasks="$myTaskList" />
                </x-panel>
            @endif

            <x-dashboard.upcoming-activities :activities="$upcomingActivities" empty="No activity you review or lead is scheduled from today onward." />

        </div>

    </div>

</div>

@endsection
