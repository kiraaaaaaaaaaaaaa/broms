@extends('layouts.app')

@section('title', 'Section overview')
@section('page-title', 'Section overview')


@pushOnce('styles', 'dashboards-ui-css')
<link rel="stylesheet" href="{{ asset('css/dashboards-ui.css') }}?v={{ @filemtime(public_path('css/dashboards-ui.css')) }}">
@endPushOnce

@section('content')
@use('App\Services\DashboardMetrics')
@php
    $progressService = app(\App\Services\WorkflowProgressService::class);
    // A section task is linked only when canOpenTask() allows it (the
    // Supervisor's section rule, or they created, are assigned to, or
    // review it), so no row leads to a 403.
    $viewer = auth()->user();
    $plural = fn (int $n, string $one, string $many) => $n . ' ' . ($n === 1 ? $one : $many);
    $taskUrl = fn (array $extra = []) => DashboardMetrics::taskListUrl($taskFilters + $extra);
    // Person links: the assignee filter already names one section member,
    // so the section key is left off (link contract: /tasks?assignee={id}).
    $personTaskUrl = fn (int $userId, array $extra = []) => DashboardMetrics::taskListUrl(
        \Illuminate\Support\Arr::except($taskFilters, 'section') + ['assignee' => $userId] + $extra
    );
    $teamDescription = $scopeRule === 'section'
        ? 'Members of ' . $sectionName . '. Counts include tasks they are assigned to as co-assignee. Select a name or count to open those tasks.'
        : 'You have no section on record, so this shows your division. Select a name or count to open those tasks.';
    $strip = [
        ['value' => $summary['open'], 'label' => 'open', 'href' => $taskUrl(['open' => 1]), 'tone' => null],
        ['value' => $summary['in_review'], 'label' => 'in review', 'href' => $taskUrl(['status' => DashboardMetrics::STATUS_IN_REVIEW]), 'tone' => null],
        ['value' => $summary['returned'], 'label' => 'returned for revision', 'href' => $taskUrl(['status' => DashboardMetrics::STATUS_RETURNED]), 'tone' => 'warn'],
        ['value' => $summary['overdue'], 'label' => 'overdue', 'href' => '#overdue', 'tone' => 'danger'],
    ];
@endphp

<div class="dashboard-page dash-page dash-page--supervisor">

    <x-dashboard.context :context="$context" />

    {{-- One sentence of linked counts. Each opens the matching task list
         (the overdue count jumps to the panel below, which lists them all). --}}
    <nav class="dash-attention" aria-label="Section task counts">
        <span class="dash-attention-lead">{{ $scopeRule === 'section' ? 'Section tasks' : 'Division tasks' }}:</span>
        @foreach($strip as $item)
            @if(!$loop->first)<span aria-hidden="true">·</span>@endif
            @if($item['value'] > 0)
                <a href="{{ $item['href'] }}" @class(['dash-attention-warn' => $item['tone'] === 'warn', 'dash-attention-danger' => $item['tone'] === 'danger'])>{{ $item['value'] }} {{ $item['label'] }}</a>
            @else
                <span>0 {{ $item['label'] }}</span>
            @endif
        @endforeach
    </nav>

    {{-- REVIEW QUEUE (first) --}}
    <x-panel :level="2" id="review-queue" title="Review queue" description="Reviews already forwarded and waiting on a reviewer, yours first." variant="action" class="dash-panel">
        <x-slot:actions>
            <a href="{{ route('my-work.reviews') }}" class="btn btn--ghost btn--sm" title="Formerly the Action Center"><x-icon concept="my-reviews" /> Open my review list</a>
        </x-slot:actions>

        <div class="dash-queue-groups">
            <div class="dash-queue-group">
                <h3 class="dash-queue-heading">Waiting for you <span class="dash-queue-heading-count">{{ $myPendingReviews->count() }}</span></h3>
                <x-dashboard.review-list :reviews="$myPendingReviews" empty="Nothing is waiting for your review." />
            </div>

            <div class="dash-queue-group">
                <h3 class="dash-queue-heading">Waiting for other reviewers in the section <span class="dash-queue-heading-count">{{ $sectionPendingReviews->count() }}</span></h3>
                <x-dashboard.review-list :reviews="$sectionPendingReviews" :show-reviewer="true" empty="No other section member has a review waiting." />
            </div>

            @if($upNextReviews->isNotEmpty())
                <div class="dash-queue-group">
                    <h3 class="dash-queue-heading">Coming to you next <span class="dash-queue-heading-count">{{ $upNextReviews->count() }}</span></h3>
                    <p class="dash-queue-note">You are a reviewer on the current step, but the assignee has not forwarded it yet.</p>
                    <x-dashboard.review-list :reviews="$upNextReviews" :up-next="true" />
                </div>
            @endif
        </div>
    </x-panel>

    <div class="dash-split">

        {{-- TEAM WORKLOAD --}}
        <x-panel :level="2" id="team" title="Team workload" class="dash-panel" :description="$teamDescription">
            <x-slot:actions>
                <span class="dash-panel-count">{{ $plural($teamWorkload->count(), 'person', 'people') }}</span>
            </x-slot:actions>

            <div class="table-wrap">
                <table class="table table--compact">
                    <thead>
                        <tr>
                            <th scope="col">Name</th>
                            <th scope="col" class="num">Open</th>
                            <th scope="col" class="num">In review</th>
                            <th scope="col" class="num">Returned</th>
                            <th scope="col" class="num">Overdue</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($teamWorkload as $row)
                            @php
                                $person = $row['user'];
                                $personUrl = fn (array $extra = []) => $personTaskUrl($person->id, $extra);
                            @endphp
                            <tr>
                                <th scope="row">
                                    <a href="{{ $personUrl() }}">{{ $person->name }}</a>
                                    @if((int) $person->id === (int) $viewer->id)
                                        <span class="dash-sub">You</span>
                                    @elseif($person->position?->title)
                                        <span class="dash-sub">{{ $person->position->title }}</span>
                                    @endif
                                </th>
                                <td class="num"><x-dashboard.count :value="$row['open']" :href="$personUrl(['open' => 1])" :label="'open tasks for ' . $person->name" /></td>
                                <td class="num"><x-dashboard.count :value="$row['in_review']" :href="$personUrl(['status' => DashboardMetrics::STATUS_IN_REVIEW])" :label="'tasks in review for ' . $person->name" /></td>
                                <td class="num {{ $row['returned'] > 0 ? 'dash-num--warn' : '' }}"><x-dashboard.count :value="$row['returned']" :href="$personUrl(['status' => DashboardMetrics::STATUS_RETURNED])" :label="'returned tasks for ' . $person->name" /></td>
                                <td class="num {{ $row['overdue'] > 0 ? 'dash-num--danger' : '' }}"><x-dashboard.count :value="$row['overdue']" :href="$personUrl(['overdue' => 1])" :label="'overdue tasks for ' . $person->name" /></td>
                            </tr>
                        @empty
                            <tr><td colspan="5"><x-empty compact title="No one else is assigned to this section" /></td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </x-panel>

        {{-- OVERDUE --}}
        <x-panel :level="2" id="overdue" title="Overdue" class="dash-panel">
            <x-slot:actions>
                <span class="dash-panel-count">{{ $plural($overdueTasks->count(), 'task', 'tasks') }}</span>
            </x-slot:actions>

            <x-dashboard.task-queue :tasks="$overdueTasks" :show-assignee="true" linkable="permitted"
                                    empty-title="Nothing overdue" empty="No active section task is past its due date." />
        </x-panel>

    </div>

    {{-- SECTION TASKS --}}
    <x-panel :level="2" id="section-tasks" title="Open section tasks" description="Not completed or cancelled, earliest due date first." class="dash-panel">
        <x-slot:actions>
            <a href="{{ $taskUrl(['open' => 1]) }}" class="btn btn--ghost btn--sm"><x-icon concept="tasks" /> Open task list</a>
        </x-slot:actions>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th scope="col">Task</th>
                        <th scope="col">PAP</th>
                        <th scope="col">Assignee</th>
                        <th scope="col">Status</th>
                        <th scope="col">Where it is</th>
                        <th scope="col">Due</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($sectionTasks as $row)
                        @php $task = $row['task']; @endphp
                        <tr>
                            <th scope="row">
                                @if($progressService->canOpenTask($viewer, $task))
                                    <a href="{{ route('tasks.show', $task->id) }}">{{ $task->title }}</a>
                                @else
                                    {{ $task->title }}
                                @endif
                            </th>
                            <td><x-dashboard.pap-code :id="$task->pap_id" :code="$task->pap?->pap_code" :general="$task->isGeneral()" /></td>
                            <td>
                                @if($task->assignee)
                                    <a href="{{ $personTaskUrl($task->assignee->id) }}">{{ $task->assignee->name }}</a>
                                @else
                                    <span class="nil">Unassigned</span>
                                @endif
                            </td>
                            <td><x-status :status="$task->status?->name" /></td>
                            <td class="dash-stage">{{ $row['stage']['label'] }}</td>
                            <td><x-dashboard.due :date="$task->due_date" :status="$task->status?->name" /></td>
                        </tr>
                    @empty
                        <tr><td colspan="6"><x-empty compact title="No open tasks in the section" /></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </x-panel>

</div>

@endsection
