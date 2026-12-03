@extends('layouts.app')

@section('title', 'Division overview')
@section('page-title', 'Division overview')


@pushOnce('styles', 'dashboards-ui-css')
<link rel="stylesheet" href="{{ asset('css/dashboards-ui.css') }}?v={{ @filemtime(public_path('css/dashboards-ui.css')) }}">
@endPushOnce

@section('content')
@use('App\Services\DashboardMetrics')
@php
    $viewer = auth()->user();
    $metrics = app(DashboardMetrics::class);
    $taskUrl = fn (array $extra = []) => DashboardMetrics::taskListUrl($taskFilters + $extra);
@endphp

<div class="dashboard-page dash-page">

    <x-dashboard.context :context="$context" />

    {{-- The figures below and the In review, Returned and Overdue panel
         counts all come from $summary; each panel lists the first few. --}}
    <x-dashboard.task-summary
        :summary="$summary"
        :filters="$taskFilters"
        heading="Tasks in the division"
        :caption="number_format($summary['total']) . ' tasks'"
        :figures="[
            ['value' => $summary['open'], 'label' => 'open', 'href' => $taskUrl(['open' => 1])],
            ['value' => $summary['in_review'], 'label' => 'in review', 'href' => $taskUrl(['status' => DashboardMetrics::STATUS_IN_REVIEW])],
            ['value' => $summary['returned'], 'label' => 'returned for revision', 'href' => $taskUrl(['status' => DashboardMetrics::STATUS_RETURNED]), 'tone' => 'warn'],
            ['value' => $summary['overdue'], 'label' => 'overdue', 'href' => $taskUrl(['overdue' => 1]), 'tone' => 'danger'],
        ]" />

    <div class="dashboard-masonry">

        <div class="dashboard-masonry-left">

            {{-- IN REVIEW --}}
            <x-panel id="in-review" :level="2" title="In review" description="Tasks with status For Review, and the step each one is at." class="dash-panel">
                <x-slot:actions>
                    <span class="dash-panel-count">{{ $summary['in_review'] }} {{ $summary['in_review'] === 1 ? 'task' : 'tasks' }}</span>
                </x-slot:actions>

                @if($summary['in_review'] > $inReviewTasks->count())
                    <x-slot:footer>
                        <a href="{{ $taskUrl(['status' => DashboardMetrics::STATUS_IN_REVIEW]) }}" class="dash-more-link">{{ $summary['in_review'] - $inReviewTasks->count() }} more in review in the task list</a>
                    </x-slot:footer>
                @endif

                <x-dashboard.task-queue
                    :tasks="$inReviewTasks"
                    empty-title="Nothing in review"
                    empty="Tasks show here when their assignee submits them for review."
                    :meta="fn ($row) => [
                        $row['stage']['label'],
                        $row['stage']['order'] !== null && !$row['stage']['forwarded'] ? 'Waiting for ' . $row['stage']['waiting_on'] . ' to forward it' : null,
                    ]" />
            </x-panel>

            <x-dashboard.document-matrix :rows="$taskOverview" />

            {{-- DIVISION TASK MONITORING --}}
            <x-panel :level="2" id="division-tasks" title="Division tasks" description="The 15 most recently created tasks under the division's PAPs." class="dash-panel">
                <x-slot:actions>
                    <a href="{{ $taskUrl() }}" class="btn btn--ghost btn--sm"><x-icon concept="tasks" /> Open task list</a>
                </x-slot:actions>

                <div class="table-wrap">
                    <table class="table">
                        <thead>
                            <tr>
                                <th scope="col">Task</th>
                                <th scope="col">PAP</th>
                                <th scope="col">Assignee</th>
                                <th scope="col">Status</th>
                                <th scope="col">Review progress</th>
                                <th scope="col">Due</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($divisionTaskList as $task)
                                <tr>
                                    <th scope="row">
                                        <a href="{{ route('tasks.show', $task->id) }}">{{ $task->title }}</a>
                                        @if($task->activity)
                                            <span class="dash-sub">
                                                @if($metrics->canViewActivity($viewer, $task->activity->id))
                                                    <a href="{{ route('activities.show', $task->activity->id) }}" class="dash-sub-link">{{ $task->activity->title }}</a>
                                                @else
                                                    {{ $task->activity->title }}
                                                @endif
                                            </span>
                                        @endif
                                    </th>
                                    <td><x-dashboard.pap-code :id="$task->pap_id" :code="$task->pap?->pap_code" :general="$task->isGeneral()" /></td>
                                    <td>
                                        @if($task->assignee)
                                            <a href="{{ $taskUrl(['assignee' => $task->assignee->id]) }}">{{ $task->assignee->name }}</a>
                                        @else
                                            <span class="nil">Unassigned</span>
                                        @endif
                                    </td>
                                    <td><x-status :status="$task->status?->name" /></td>
                                    <td>
                                        <span class="dash-meter">
                                            <span class="dash-meter-track"><span class="dash-meter-fill" style="width: {{ max(0, min(100, $task->progress)) }}%"></span></span>
                                            <span class="dash-meter-value">{{ number_format($task->progress, 0) }}%</span>
                                        </span>
                                    </td>
                                    <td><x-dashboard.due :date="$task->due_date" :status="$task->status?->name" /></td>
                                </tr>
                            @empty
                                <tr><td colspan="6"><x-empty compact title="No tasks yet" body="No tasks under this division's PAPs for this fiscal year." /></td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </x-panel>

            <x-dashboard.pap-table
                :paps="$papImplementation"
                :average="$overallImplementation"
                empty-title="No PAPs for this division yet"
                empty="PAPs show here once they are encoded for the active fiscal year." />

        </div>

        <div class="dashboard-masonry-right">

            {{-- MY REVIEWS --}}
            <x-panel :level="2" id="review-queue" title="Waiting for your review" variant="action" class="dash-panel">
                <x-slot:actions>
                    <a href="{{ route('my-work.reviews') }}" class="btn btn--ghost btn--sm" title="Formerly the Action Center"><x-icon concept="my-reviews" /> Open my review list</a>
                </x-slot:actions>
                <x-dashboard.review-list :reviews="$myPendingReviews" empty="No task is waiting for your review." />
            </x-panel>

            {{-- RETURNED --}}
            <x-panel id="returned" :level="2" title="Returned for revision" class="dash-panel">
                <x-slot:actions>
                    <span class="dash-panel-count">{{ $summary['returned'] }} {{ $summary['returned'] === 1 ? 'task' : 'tasks' }}</span>
                </x-slot:actions>

                @if($summary['returned'] > $returnedTasks->count())
                    <x-slot:footer>
                        <a href="{{ $taskUrl(['status' => DashboardMetrics::STATUS_RETURNED]) }}" class="dash-more-link">{{ $summary['returned'] - $returnedTasks->count() }} more returned in the task list</a>
                    </x-slot:footer>
                @endif

                <x-dashboard.task-queue
                    :tasks="$returnedTasks"
                    empty-title="Nothing returned"
                    empty="No division task has been sent back for revision."
                    :meta="fn ($row, $task) => [
                        'With ' . ($task->assignee?->name ?? 'the assignee'),
                        $row['returned_by'] ? 'Returned by ' . ($row['returned_by']->reviewer?->name ?? 'a reviewer') . ($row['returned_by']->returned_at ? ' on ' . $row['returned_by']->returned_at->display() : '') : null,
                    ]" />
            </x-panel>

            {{-- OVERDUE --}}
            <x-panel id="overdue" :level="2" title="Overdue" class="dash-panel">
                <x-slot:actions>
                    <span class="dash-panel-count">{{ $summary['overdue'] }} {{ $summary['overdue'] === 1 ? 'task' : 'tasks' }}</span>
                </x-slot:actions>

                @if($summary['overdue'] > $overdueTasks->count())
                    <x-slot:footer>
                        <a href="{{ $taskUrl(['overdue' => 1]) }}" class="dash-more-link">{{ $summary['overdue'] - $overdueTasks->count() }} more overdue in the task list</a>
                    </x-slot:footer>
                @endif

                <x-dashboard.task-queue :tasks="$overdueTasks" :show-assignee="true"
                                        empty-title="Nothing overdue" empty="No active division task is past its due date." />
            </x-panel>

            {{-- STAFF WORKLOAD BY SECTION --}}
            <x-panel :level="2" id="workload" title="Staff workload by section" description="Division tasks per person, most overdue first. Division and sector heads are left out. Select a name or count to open those tasks." class="dash-panel">
                <x-slot:actions>
                    <span class="dash-panel-count">{{ $divisionStaff->count() }} {{ $divisionStaff->count() === 1 ? 'person' : 'people' }}</span>
                </x-slot:actions>

                <div class="table-wrap">
                    <table class="table table--compact dash-grouped">
                        <thead>
                            <tr>
                                <th scope="col">Name</th>
                                <th scope="col" class="num">Open</th>
                                <th scope="col" class="num">In review</th>
                                <th scope="col" class="num">Returned</th>
                                <th scope="col" class="num">Overdue</th>
                            </tr>
                        </thead>
                        @forelse($staffBySection as $group)
                            <tbody>
                                <tr class="dash-group-row">
                                    <th scope="rowgroup">{{ $group['section'] }} <span class="dash-sub">{{ $group['rows']->count() }} {{ $group['rows']->count() === 1 ? 'person' : 'people' }} · section total</span></th>
                                    <td class="num">{{ $group['totals']['open'] }}</td>
                                    <td class="num">{{ $group['totals']['in_review'] }}</td>
                                    <td class="num">{{ $group['totals']['returned'] }}</td>
                                    <td class="num {{ $group['totals']['overdue'] > 0 ? 'dash-num--danger' : '' }}">{{ $group['totals']['overdue'] }}</td>
                                </tr>
                                @foreach($group['rows'] as $row)
                                    @php
                                        $person = $row['user'];
                                        $personUrl = fn (array $extra = []) => $taskUrl(['assignee' => $person->id] + $extra);
                                    @endphp
                                    <tr>
                                        <th scope="row"><a href="{{ $personUrl() }}">{{ $person->name }}</a></th>
                                        <td class="num"><x-dashboard.count :value="$row['open']" :href="$personUrl(['open' => 1])" :label="'open tasks for ' . $person->name" /></td>
                                        <td class="num"><x-dashboard.count :value="$row['in_review']" :href="$personUrl(['status' => DashboardMetrics::STATUS_IN_REVIEW])" :label="'tasks in review for ' . $person->name" /></td>
                                        <td class="num {{ $row['returned'] > 0 ? 'dash-num--warn' : '' }}"><x-dashboard.count :value="$row['returned']" :href="$personUrl(['status' => DashboardMetrics::STATUS_RETURNED])" :label="'returned tasks for ' . $person->name" /></td>
                                        <td class="num {{ $row['overdue'] > 0 ? 'dash-num--danger' : '' }}"><x-dashboard.count :value="$row['overdue']" :href="$personUrl(['overdue' => 1])" :label="'overdue tasks for ' . $person->name" /></td>
                                    </tr>
                                @endforeach
                            </tbody>
                        @empty
                            <tbody>
                                <tr><td colspan="5"><x-empty compact title="No staff assigned to this division" body="Staff show here once their user record names this division." /></td></tr>
                            </tbody>
                        @endforelse
                    </table>
                </div>
            </x-panel>

            <x-dashboard.upcoming-activities :activities="$upcomingActivities" empty="No division activities scheduled from today onward." />

        </div>

    </div>

</div>

@endsection
