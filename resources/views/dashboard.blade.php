@extends('layouts.app')

@section('title', 'Office overview')
@section('page-title', 'Office overview')


@pushOnce('styles', 'dashboards-ui-css')
<link rel="stylesheet" href="{{ asset('css/dashboards-ui.css') }}?v={{ @filemtime(public_path('css/dashboards-ui.css')) }}">
@endPushOnce

@section('content')
@use('App\Services\DashboardMetrics')
@php
    $viewer = auth()->user();
    $canUsers = $viewer->can('user-management.view');
    $taskUrl = fn (array $extra = []) => DashboardMetrics::taskListUrl($taskFilters + $extra);
@endphp

<div class="dashboard-page dash-page">

    <x-dashboard.context :context="$context" />

    <x-dashboard.task-summary
        :summary="$summary"
        :filters="$taskFilters"
        heading="Tasks across the office"
        :caption="number_format($summary['total']) . ' tasks · ' . number_format($officePendingReviews) . ' ' . ($officePendingReviews === 1 ? 'review' : 'reviews') . ' with reviewers now'"
        :figures="[
            ['value' => $summary['open'], 'label' => 'open', 'href' => $taskUrl(['open' => 1])],
            ['value' => $summary['in_review'], 'label' => 'in review', 'href' => $taskUrl(['status' => DashboardMetrics::STATUS_IN_REVIEW])],
            ['value' => $summary['returned'], 'label' => 'returned for revision', 'href' => $taskUrl(['status' => DashboardMetrics::STATUS_RETURNED]), 'tone' => 'warn'],
            ['value' => $summary['overdue'], 'label' => 'overdue', 'href' => $taskUrl(['overdue' => 1]), 'tone' => 'danger'],
        ]" />

    {{-- SYSTEM CONSOLE --}}
    @php
        $drive = $console['drive'];
        $users = $console['users'];
        $workflows = $console['workflows'];
    @endphp
    <x-panel :level="2" id="system" title="System console" description="Accounts, workflows, Google Drive and background jobs, as of when this page loaded." class="dash-panel dash-console">
        <dl class="dash-facts">
            <div class="dash-fact">
                <dt>User accounts</dt>
                <dd>
                    @if($canUsers)
                        <ul class="dash-inline-links">
                            <li><a href="{{ route('users.index', ['status' => 'active']) }}"><strong>{{ number_format($users['active']) }}</strong> active</a></li>
                            <li><a href="{{ route('users.index', ['status' => 'inactive']) }}">{{ number_format($users['inactive']) }} inactive</a></li>
                            <li>
                                @if($users['without_role'] > 0)
                                    <a href="{{ route('users.index', ['role_id' => 'none']) }}" class="dash-flag">{{ number_format($users['without_role']) }} without a role</a>
                                @else
                                    <span>0 without a role</span>
                                @endif
                            </li>
                        </ul>
                    @else
                        <span><strong>{{ number_format($users['active']) }}</strong> active · {{ number_format($users['inactive']) }} inactive · <span class="{{ $users['without_role'] > 0 ? 'dash-flag' : '' }}">{{ number_format($users['without_role']) }} without a role</span></span>
                    @endif
                </dd>
            </div>

            <div class="dash-fact">
                <dt>Workflow templates</dt>
                <dd>
                    <span><strong>{{ number_format($workflows['active']) }}</strong> active of {{ number_format($workflows['total']) }} on file</span>
                    @can('workflow-templates.view')
                        <a href="{{ route('workflow-templates.index') }}" class="dash-fact-link">Open workflow templates</a>
                    @endcan
                </dd>
            </div>

            <div class="dash-fact" data-drive="{{ $drive['connected'] ? 'connected' : 'not-connected' }}">
                <dt>Google Drive</dt>
                <dd>
                    @if($drive['connected'])
                        <x-status status="Completed" label="Connected" />
                        <span class="dash-console-email">{{ $drive['email'] ?? 'Account email not recorded' }}</span>
                        <span class="dash-fact-detail">
                            Root folder {{ $drive['root_folder_set'] ? 'set' : 'not set' }} ·
                            last token refresh
                            @if($drive['last_refresh'])
                                <time datetime="{{ $drive['last_refresh']->toIso8601String() }}" title="{{ $drive['last_refresh']->displayTime() }}">{{ $drive['last_refresh']->diffForHumans() }}</time>
                            @else
                                not recorded
                            @endif
                        </span>
                        @if(!$drive['root_folder_set'])
                            @can('google-drive.manage')
                                <a href="{{ route('google.drive.folders.index') }}" class="dash-fact-link">Set the root folder</a>
                            @endcan
                        @endif
                    @else
                        <x-status status="Returned" label="Not connected" />
                        <span class="dash-fact-detail">Uploads to task, activity and document folders fail until the office Drive account is connected.</span>
                        @can('google-drive.manage')
                            <a href="{{ route('google.drive.connect') }}" class="btn btn--primary btn--sm"><x-icon concept="google-drive" /> Connect Google Drive</a>
                        @endcan
                    @endif
                </dd>
            </div>

            <div class="dash-fact">
                <dt>Documents overdue</dt>
                <dd>
                    <span><strong class="{{ $console['documents_overdue'] > 0 ? 'dash-flag' : '' }}">{{ number_format($console['documents_overdue']) }}</strong> routed or received more than {{ \App\Models\Document::OVERDUE_DAYS }} days with no action</span>
                    <x-dashboard.overdue-documents :counts="$overdueDocuments" />
                </dd>
            </div>

            <div class="dash-fact">
                <dt>Failed background jobs</dt>
                <dd>
                    @if($console['failed_jobs'] === null)
                        <span class="dash-fact-detail">This server does not record failed background jobs yet. Ask the system maintainer to finish the installation so reminders and uploads can be tracked.</span>
                    @elseif($console['failed_jobs'] > 0)
                        <span><strong class="dash-flag">{{ number_format($console['failed_jobs']) }}</strong> did not go through</span>
                        <span class="dash-fact-detail">Some overdue reminders or Drive uploads failed. Check that Google Drive is connected, then ask the system maintainer to retry the failed jobs.</span>
                    @else
                        <span><strong>0</strong> · reminders and queued uploads are going through</span>
                    @endif
                </dd>
            </div>
        </dl>

        <div class="dash-console-recent">
            <h3 class="dash-console-subhead" id="office-recent">Recent activity</h3>
            @if($console['recent']->isEmpty())
                <x-empty compact title="No activity yet" body="Task workflow steps and document edits show here as they happen." />
            @else
                <div class="table-wrap">
                    <table class="table table--compact" aria-labelledby="office-recent">
                        <thead>
                            <tr>
                                <th scope="col">When</th>
                                <th scope="col">Who</th>
                                <th scope="col">What</th>
                                <th scope="col">Record</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($console['recent'] as $event)
                                <tr>
                                    <td class="dash-date">
                                        @if($event['at'])
                                            <time datetime="{{ $event['at']->toIso8601String() }}">{{ $event['at']->displayTime() }}</time>
                                        @else
                                            <span class="nil">—</span>
                                        @endif
                                    </td>
                                    <td>{{ $event['user'] ?? 'System' }}</td>
                                    <td>{{ $event['action'] }}</td>
                                    <td>
                                        <span class="dash-console-kind">{{ $event['kind'] }}</span>
                                        <x-control-no :value="$event['label']" :href="$event['href']" :copy="false" :label="strtolower($event['kind']) . ' number'" />
                                        @if($event['title'])<span class="dash-sub">{{ \Illuminate\Support\Str::limit($event['title'], 70) }}</span>@endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </x-panel>

    <div class="dashboard-masonry">

        <div class="dashboard-masonry-left">

            <x-dashboard.document-matrix :rows="$taskOverview" :total="$taskOverviewTotal" />

            <x-dashboard.pap-table
                :paps="$papImplementation"
                :average="$overallImplementation"
                :show-division="true"
                :empty-action="$viewer->can('paps.view') ? ['label' => 'Open PAPs', 'href' => route('paps.index')] : null" />

        </div>

        <div class="dashboard-masonry-right">

            {{-- OVERDUE --}}
            <x-panel :level="2" id="overdue" title="Overdue" class="dash-panel">
                <x-slot:actions>
                    <span class="dash-panel-count">{{ $summary['overdue'] }} {{ $summary['overdue'] === 1 ? 'task' : 'tasks' }}</span>
                </x-slot:actions>

                <x-dashboard.task-queue :tasks="$overdueTasks" :show-assignee="true"
                                        empty-title="Nothing overdue" empty="No active task is past its due date." />
                @if($summary['overdue'] > $overdueTasks->count())
                    <x-slot:footer>
                        <a href="{{ $taskUrl(['overdue' => 1]) }}" class="dash-more-link">{{ $summary['overdue'] - $overdueTasks->count() }} more overdue in the task list</a>
                    </x-slot:footer>
                @endif
            </x-panel>

            <x-dashboard.upcoming-activities :activities="$upcomingActivities" />

            {{-- DUE IN THE NEXT 30 DAYS --}}
            <x-panel :level="2" title="Due in the next 30 days" class="dash-panel">
                <x-slot:actions>
                    <a href="{{ route('calendar.index') }}" class="btn btn--ghost btn--sm"><x-icon concept="calendar" /> Open calendar</a>
                </x-slot:actions>

                <x-dashboard.task-queue :tasks="$upcomingTasks"
                                        empty-title="Nothing due in the next 30 days"
                                        :empty="'No active task has a due date before ' . today()->addDays(30)->display() . '.'" />
            </x-panel>

        </div>

    </div>

</div>

@endsection
