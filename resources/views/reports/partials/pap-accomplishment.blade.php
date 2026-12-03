@use('App\Services\ReportService', 'R')
@php
    $t = $report['totals'];
    $print = $print ?? false;
@endphp

<dl class="rpt-facts">
    <div><dt>PAPs</dt><dd>{{ $t['paps'] }}</dd></div>
    <div><dt>Activities completed</dt><dd>{{ $t['activities_completed'] }} of {{ $t['activities_total'] }}</dd></div>
    <div><dt>Physical accomplishment</dt><dd>{{ R::pct($t['physical_pct']) }}</dd></div>
    <div><dt>Tasks completed</dt><dd>{{ $t['tasks_completed'] }} of {{ $t['tasks_total'] }} ({{ R::pct($t['task_pct']) }})</dd></div>
</dl>

<p class="rpt-formula">
    <strong>Physical %</strong> = activities completed ÷ activities planned. Cancelled activities are not counted.
    An activity counts as completed when it is recorded as Completed, or when all its tasks are Completed and its end date has passed.
    <strong>Task %</strong> = tasks Completed ÷ tasks (Cancelled excluded).
</p>

{{-- No rows: nothing to choose columns for. --}}
@if(! $print && count($report['rows']) > 0)
    <div class="table-toolbar rpt-table-toolbar">
        <x-column-toggle for="report-pap-accomplishment" />
    </div>
@endif
<div class="rpt-table-wrap" tabindex="0" role="region" aria-label="PAP accomplishment table">
    <table class="rpt-table" @unless($print) data-table-id="report-pap-accomplishment" data-col-toggle data-client-page="10" data-client-page-label="PAPs" @endunless>
        <caption class="visually-hidden">Physical accomplishment per PAP</caption>
        <thead>
            <tr>
                <th scope="col" data-col="pap_code" data-col-required>PAP code</th>
                <th scope="col" data-col="pap" data-col-required>PAP</th>
                <th scope="col" data-col="focal" data-col-priority="low">Focal person</th>
                <th scope="col" data-col="status">Status</th>
                <th scope="col" class="num" data-col="activities">Activities</th>
                <th scope="col" class="num" data-col="completed">Completed</th>
                <th scope="col" class="rpt-col-progress" data-col="physical" data-col-label="Physical accomplishment %">Physical %</th>
                <th scope="col" class="num" data-col="tasks_done" data-col-priority="low">Tasks done</th>
                <th scope="col" class="num" data-col="task_pct" data-col-label="Task completion %" data-col-priority="low">Task %</th>
            </tr>
        </thead>
        <tbody>
            @forelse($report['rows'] as $row)
                @php [$pill, $pillLabel] = \App\Models\PapStatus::pill($row['status']); @endphp
                <tr>
                    <td class="mono nowrap">
                        @if(!$print && \Illuminate\Support\Facades\Gate::allows('paps.view'))
                            <a href="{{ route('paps.show', $row['pap_id']) }}">{{ $row['pap_code'] }}</a>
                        @else
                            {{ $row['pap_code'] }}
                        @endif
                    </td>
                    <td>
                        {{ $row['pap_name'] }}
                        <span class="rpt-sub">{{ $row['division'] ?? 'No division' }}</span>
                    </td>
                    <td>{{ $row['focal_person'] ?? 'Unassigned' }}</td>
                    <td><x-status :status="$pill" :label="$pillLabel" /></td>
                    <td class="num">{{ $row['activities_total'] }}</td>
                    <td class="num">{{ $row['activities_completed'] }}</td>
                    <td class="rpt-col-progress">
                        @include('reports.partials.bar', ['value' => $row['physical_pct'], 'label' => 'Physical accomplishment of ' . $row['pap_code']])
                    </td>
                    <td class="num">{{ $row['tasks_completed'] }}/{{ $row['tasks_total'] }}</td>
                    <td class="num">{{ R::pct($row['task_pct']) }}</td>
                </tr>
            @empty
                <tr>
                    <td colspan="9" class="rpt-empty">
                        No PAPs match these filters. Try another fiscal year or clear the status filter.
                    </td>
                </tr>
            @endforelse
        </tbody>
        @if($report['rows']->isNotEmpty())
            <tfoot>
                <tr>
                    @if($print)
                        <th scope="row" colspan="4">Total, {{ $t['paps'] }} {{ (int) $t['paps'] === 1 ? 'PAP' : 'PAPs' }}</th>
                    @else
                        {{-- One cell per column (no colspan), so hiding a column hides its total too. --}}
                        <th scope="row" class="nowrap">Total, {{ $t['paps'] }} {{ (int) $t['paps'] === 1 ? 'PAP' : 'PAPs' }}</th>
                        <td></td>
                        <td></td>
                        <td></td>
                    @endif
                    <td class="num">{{ $t['activities_total'] }}</td>
                    <td class="num">{{ $t['activities_completed'] }}</td>
                    <td class="num">{{ R::pct($t['physical_pct']) }}</td>
                    <td class="num">{{ $t['tasks_completed'] }}/{{ $t['tasks_total'] }}</td>
                    <td class="num">{{ R::pct($t['task_pct']) }}</td>
                </tr>
            </tfoot>
        @endif
    </table>
</div>
