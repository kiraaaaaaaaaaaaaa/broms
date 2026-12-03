@use('App\Services\ReportService', 'R')
@use('App\Models\PapActivity')
@php
    $t = $report['totals'];
    $print = $print ?? false;
    // Rows come from PAPs in the viewer's PapScope, so the PAP and its
    // activities are in scope; the permission is what still has to be checked.
    $linkActivities = ! $print && \Illuminate\Support\Facades\Gate::allows('activities.view');
    $linkPaps = ! $print && \Illuminate\Support\Facades\Gate::allows('paps.view');
@endphp

<dl class="rpt-facts">
    <div><dt>Activities</dt><dd>{{ $t['activities'] }}</dd></div>
    @foreach($t['by_status'] as $statusName => $count)
        <div><dt>{{ $statusName }}</dt><dd>{{ $count }}</dd></div>
    @endforeach
</dl>

<p class="rpt-formula">
    <strong>Status</strong> is worked out from the dates and tasks: <em>Upcoming</em> before the start date;
    <em>Delayed</em> when the end date has passed or a task is past due; <em>Completed</em> when recorded as completed,
    or when all tasks are done and the end date has passed; otherwise <em>Ongoing</em>. Deferred and Cancelled are as recorded.
</p>

{{-- No rows: nothing to choose columns for. --}}
@if(! $print && count($report['rows']) > 0)
    <div class="table-toolbar rpt-table-toolbar">
        <x-column-toggle for="report-activity-monitoring" />
    </div>
@endif
<div class="rpt-table-wrap" tabindex="0" role="region" aria-label="Activity monitoring table">
    <table class="rpt-table" @unless($print) data-table-id="report-activity-monitoring" data-col-toggle data-client-page="10" data-client-page-label="activities" @endunless>
        <caption class="visually-hidden">Activities with schedule, status and next deadline</caption>
        <thead>
            <tr>
                <th scope="col" data-col="activity" data-col-required>Activity</th>
                <th scope="col" data-col="schedule">Schedule</th>
                <th scope="col" data-col="location" data-col-priority="low">Location</th>
                <th scope="col" data-col="status">Status</th>
                <th scope="col" class="rpt-col-progress" data-col="progress">Task progress</th>
                <th scope="col" data-col="next_task">Next due task</th>
            </tr>
        </thead>
        <tbody>
            @forelse($report['rows'] as $row)
                @php [$pill, $pillLabel] = PapActivity::monitoringPill($row['status']); @endphp
                <tr>
                    <td>
                        @if($linkActivities)
                            <a href="{{ route('activities.show', $row['activity_id']) }}">{{ $row['title'] }}</a>
                        @else
                            {{ $row['title'] }}
                        @endif
                        <span class="rpt-sub">
                            @if($linkPaps && $row['pap_id'])
                                <a href="{{ route('paps.show', $row['pap_id']) }}" class="mono">{{ $row['pap_code'] }}</a>
                            @else
                                <span class="mono">{{ $row['pap_code'] ?? '—' }}</span>
                            @endif
                            @if($row['focal_person']) · {{ $row['focal_person'] }}@endif
                        </span>
                    </td>
                    <td class="nowrap tnum">
                        {{ $row['start_date']?->display() ?? '—' }}
                        @if($row['end_date'] && (!$row['start_date'] || !$row['end_date']->isSameDay($row['start_date'])))
                            <span class="rpt-sub">to {{ $row['end_date']->display() }}</span>
                        @endif
                        @if($row['quarter'])<span class="rpt-sub">Q{{ $row['quarter'] }}</span>@endif
                    </td>
                    <td>{{ $row['location'] ?: '—' }}</td>
                    <td><x-status :status="$pill" :label="$pillLabel" /></td>
                    <td class="rpt-col-progress">
                        @include('reports.partials.bar', ['value' => $row['task_pct'], 'label' => 'Task progress of ' . $row['title']])
                        <span class="rpt-sub tnum">{{ $row['tasks_completed'] }} of {{ $row['tasks_total'] }} tasks</span>
                    </td>
                    <td>
                        @if($row['next_task'])
                            @if(! $print && $row['next_task_can_open'])
                                <a href="{{ route('tasks.show', ['task' => $row['next_task_id'], 'from' => 'report:activity-monitoring']) }}">{{ $row['next_task'] }}</a>
                            @else
                                {{ $row['next_task'] }}
                            @endif
                            <span class="rpt-sub tnum {{ $row['next_task_overdue'] ? 'rpt-late' : '' }}">
                                Due {{ $row['next_task_due']->display() }}{{ $row['next_task_overdue'] ? ' (past due)' : '' }}
                                @if($row['next_task_assignee']) · {{ $row['next_task_assignee'] }}@endif
                            </span>
                        @else
                            <span class="rpt-muted">No open task with a due date</span>
                        @endif
                    </td>
                </tr>
            @empty
                <tr>
                    <td colspan="6" class="rpt-empty">
                        No activities match these filters. Activities are added from a PAP's page.
                    </td>
                </tr>
            @endforelse
        </tbody>
    </table>
</div>
