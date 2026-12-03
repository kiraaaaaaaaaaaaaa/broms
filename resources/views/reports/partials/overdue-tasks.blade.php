@php
    $t = $report['totals'];
    $print = $print ?? false;
@endphp

<dl class="rpt-facts">
    <div><dt>Overdue tasks</dt><dd>{{ $t['tasks'] }}</dd></div>
    <div><dt>More than 7 days late</dt><dd>{{ $t['over_7'] }}</dd></div>
    <div><dt>More than 30 days late</dt><dd>{{ $t['over_30'] }}</dd></div>
</dl>

<p class="rpt-formula">
    Tasks that are Pending, In Progress, For Review or For Revision with a due date before today, latest first.
    On Hold tasks are not listed because their clock is paused. <strong>Waiting on</strong> is the person or office holding the task at its current workflow step.
</p>

{{-- No rows: nothing to choose columns for. --}}
@if(! $print && count($report['rows']) > 0)
    <div class="table-toolbar rpt-table-toolbar">
        <x-column-toggle for="report-overdue-tasks" />
    </div>
@endif
<div class="rpt-table-wrap" tabindex="0" role="region" aria-label="Overdue tasks table">
    <table class="rpt-table" @unless($print) data-table-id="report-overdue-tasks" data-col-toggle data-client-page="10" data-client-page-label="overdue tasks" @endunless>
        <caption class="visually-hidden">Overdue tasks and where they are held</caption>
        <thead>
            <tr>
                <th scope="col" data-col="control_no" data-col-required>Control no.</th>
                <th scope="col" data-col="task" data-col-required>Task</th>
                <th scope="col" data-col="assignee">Assignee</th>
                <th scope="col" data-col="due">Due</th>
                <th scope="col" class="num" data-col="days_late">Days late</th>
                <th scope="col" data-col="status" data-col-priority="low">Status</th>
                <th scope="col" data-col="where" data-col-priority="low">Where it is</th>
            </tr>
        </thead>
        <tbody>
            @forelse($report['rows'] as $row)
                <tr>
                    <td class="mono nowrap">
                        @if(!$print && $row['can_open'])
                            <a href="{{ route('tasks.show', ['task' => $row['task_id'], 'from' => 'report:overdue-tasks']) }}">{{ $row['control_no'] }}</a>
                        @else
                            {{ $row['control_no'] }}
                        @endif
                    </td>
                    <td>
                        @if(!$print && $row['can_open'])
                            <a href="{{ route('tasks.show', ['task' => $row['task_id'], 'from' => 'report:overdue-tasks']) }}">{{ $row['title'] }}</a>
                        @else
                            {{ $row['title'] }}
                        @endif
                        <span class="rpt-sub">
                            @if(!$print && $row['pap_can_view'])
                                <a href="{{ route('paps.show', $row['pap_id']) }}" class="mono">{{ $row['pap_code'] }}</a>
                            @else
                                @if($row['pap_id'])<span class="mono">{{ $row['pap_code'] ?? '—' }}</span>@else<x-general-badge />@endif
                            @endif
                            @if($row['activity']) · {{ $row['activity'] }}@endif
                        </span>
                    </td>
                    <td>
                        {{ $row['assignee'] ?? 'Unassigned' }}
                        @if($row['section'])<span class="rpt-sub">{{ $row['section'] }}</span>@endif
                    </td>
                    <td class="nowrap tnum">{{ $row['due_date']->display() }}</td>
                    <td class="num rpt-late">{{ $row['days_overdue'] }}</td>
                    <td><x-status :status="$row['status']" /></td>
                    <td>
                        {{ $row['stage'] }}
                        @if($row['waiting_on'])<span class="rpt-sub">Waiting on {{ $row['waiting_on'] }}</span>@endif
                    </td>
                </tr>
            @empty
                <tr>
                    <td colspan="7" class="rpt-empty">No overdue tasks in this coverage. Nothing to follow up.</td>
                </tr>
            @endforelse
        </tbody>
    </table>
</div>
