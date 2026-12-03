@use('App\Services\ReportService', 'R')
@php
    $t = $report['totals'];
    $print = $print ?? false;

    // Drill-down to the task list (link contract: /tasks?assignee= or
    // ?division=, plus open=1 / overdue=1). Sections have no task-list
    // filter, and "Unassigned" / "No division" rows have no id.
    $taskListParams = function (array $row): ?array {
        return match (true) {
            $row['group_id'] === null => null,
            $row['group_type'] === 'person' => ['assignee' => $row['group_id']],
            $row['group_type'] === 'division' => ['division' => $row['group_id']],
            default => null,
        };
    };
@endphp

<dl class="rpt-facts">
    <div><dt>Tasks assigned</dt><dd>{{ $t['assigned'] }}</dd></div>
    <div><dt>Completed</dt><dd>{{ $t['completed'] }} ({{ R::pct($t['completion_pct']) }})</dd></div>
    <div><dt>Completed on time</dt><dd>{{ R::pct($t['on_time_pct']) }}</dd></div>
    <div><dt>Overdue now</dt><dd>{{ $t['overdue'] }}</dd></div>
    <div><dt>Returned for revision</dt><dd>{{ $t['returns'] }} {{ \Illuminate\Support\Str::plural('time', $t['returns']) }}</dd></div>
</dl>

<p class="rpt-formula">
    @if(($report['group_by'] ?? null) === 'division')
        Grouped by the division that owns the task's PAP.
    @else
        Grouped by the task's primary assignee.
    @endif
    Cancelled tasks are left out unless you filter for them.
    <strong>On-time %</strong> = tasks completed on or before the due date ÷ completed tasks that had a due date.
    <strong>Days to complete</strong> = completion date minus start date (date created when there is no start date).
    <strong>Returns</strong> = times a reviewer sent a task back for revision.
</p>

{{-- No rows: nothing to choose columns for. --}}
@if(! $print && count($report['rows']) > 0)
    <div class="table-toolbar rpt-table-toolbar">
        <x-column-toggle for="report-task-completion" />
    </div>
@endif
<div class="rpt-table-wrap" tabindex="0" role="region" aria-label="Task completion table">
    <table class="rpt-table" @unless($print) data-table-id="report-task-completion" data-col-toggle data-client-page="10" data-client-page-label="rows" @endunless>
        <caption class="visually-hidden">Task completion by {{ strtolower($report['group_label']) }}</caption>
        <thead>
            <tr>
                <th scope="col" data-col="group" data-col-required>{{ $report['group_label'] }}</th>
                <th scope="col" class="num" data-col="assigned">Assigned</th>
                <th scope="col" class="num" data-col="completed">Completed</th>
                <th scope="col" class="num" data-col="open">Open</th>
                <th scope="col" class="num" data-col="overdue">Overdue</th>
                <th scope="col" class="rpt-col-progress" data-col="completion">Completion</th>
                <th scope="col" class="num" data-col="on_time">On-time %</th>
                <th scope="col" class="num" data-col="avg_days" data-col-label="Average days to complete" data-col-priority="low">Avg days</th>
                <th scope="col" class="num" data-col="returns" data-col-priority="low">Returns</th>
            </tr>
        </thead>
        <tbody>
            @forelse($report['rows'] as $row)
                @php $params = $print ? null : $taskListParams($row); @endphp
                <tr>
                    <th scope="row" class="rpt-rowhead">
                        @if($params)
                            <a href="{{ route('tasks.index', $params) }}">{{ $row['name'] }}</a>
                        @else
                            {{ $row['name'] }}
                        @endif
                        @if($row['parent'])<span class="rpt-sub">{{ $row['parent'] }}</span>@endif
                    </th>
                    <td class="num">{{ $row['assigned'] }}</td>
                    <td class="num">{{ $row['completed'] }}</td>
                    <td class="num">
                        @if($params && $row['open'] > 0)
                            <a href="{{ route('tasks.index', $params + ['open' => 1]) }}" aria-label="{{ $row['open'] }} open {{ \Illuminate\Support\Str::plural('task', $row['open']) }} of {{ $row['name'] }}">{{ $row['open'] }}</a>
                        @else
                            {{ $row['open'] }}
                        @endif
                    </td>
                    <td class="num {{ $row['overdue'] > 0 ? 'rpt-late' : '' }}">
                        @if($params && $row['overdue'] > 0)
                            <a href="{{ route('tasks.index', $params + ['overdue' => 1]) }}" aria-label="{{ $row['overdue'] }} overdue {{ \Illuminate\Support\Str::plural('task', $row['overdue']) }} of {{ $row['name'] }}">{{ $row['overdue'] }}</a>
                        @else
                            {{ $row['overdue'] }}
                        @endif
                    </td>
                    <td class="rpt-col-progress">
                        @include('reports.partials.bar', ['value' => $row['completion_pct'], 'label' => 'Completion rate of ' . $row['name']])
                    </td>
                    <td class="num">{{ R::pct($row['on_time_pct']) }}</td>
                    <td class="num">{{ $row['avg_days'] === null ? '—' : number_format($row['avg_days'], 1) }}</td>
                    <td class="num">{{ $row['returns'] }}</td>
                </tr>
            @empty
                <tr>
                    <td colspan="9" class="rpt-empty">No tasks match these filters.</td>
                </tr>
            @endforelse
        </tbody>
        @if($report['rows']->isNotEmpty())
            <tfoot>
                <tr>
                    <th scope="row">Total</th>
                    <td class="num">{{ $t['assigned'] }}</td>
                    <td class="num">{{ $t['completed'] }}</td>
                    <td class="num">{{ $t['open'] }}</td>
                    <td class="num">{{ $t['overdue'] }}</td>
                    <td class="num">{{ R::pct($t['completion_pct']) }}</td>
                    <td class="num">{{ R::pct($t['on_time_pct']) }}</td>
                    <td class="num"></td>
                    <td class="num">{{ $t['returns'] }}</td>
                </tr>
            </tfoot>
        @endif
    </table>
</div>
