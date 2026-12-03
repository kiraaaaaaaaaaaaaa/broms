@extends('layouts.app')

@section('title', 'Sector overview')
@section('page-title', 'Sector overview')


@pushOnce('styles', 'dashboards-ui-css')
<link rel="stylesheet" href="{{ asset('css/dashboards-ui.css') }}?v={{ @filemtime(public_path('css/dashboards-ui.css')) }}">
@endPushOnce

@section('content')
@use('App\Services\DashboardMetrics')
@php
    $viewer = auth()->user();
    $canReports = $viewer->can('reports.view');
    $taskUrl = fn (array $extra = []) => DashboardMetrics::taskListUrl($taskFilters + $extra);
@endphp

<div class="dashboard-page dash-page">

    <x-dashboard.context :context="$context" />

    <x-dashboard.task-summary
        :summary="$summary"
        :filters="$taskFilters"
        heading="Tasks in the sector"
        :caption="number_format($summary['total']) . ' tasks'"
        :figures="[
            ['value' => $summary['open'], 'label' => 'open', 'href' => $taskUrl(['open' => 1])],
            ['value' => $summary['in_review'], 'label' => 'in review', 'href' => $taskUrl(['status' => DashboardMetrics::STATUS_IN_REVIEW])],
            ['value' => $summary['returned'], 'label' => 'returned for revision', 'href' => $taskUrl(['status' => DashboardMetrics::STATUS_RETURNED]), 'tone' => 'warn'],
            ['value' => $summary['overdue'], 'label' => 'overdue', 'href' => $taskUrl(['overdue' => 1]), 'tone' => 'danger'],
        ]" />

    {{-- DIVISION COMPARISON --}}
    @php
        $cmp = $divisionComparison['rows'];
        $cmpTotal = $divisionComparison['totals'];
        $divisionsDescription = "Physical: average PAP progress. Financial: obligations (ORS) ÷ allotment on the PAPs' budget lines. Documents overdue: routed or received more than " . \App\Models\Document::OVERDUE_DAYS . ' days with no action, held in the division.';
    @endphp
    <x-panel :level="2" id="divisions" title="Divisions side by side" class="dash-panel" :description="$divisionsDescription">
        <x-slot:actions>
            <span class="dash-panel-count">{{ $cmp->count() }} {{ $cmp->count() === 1 ? 'division' : 'divisions' }}</span>
        </x-slot:actions>

        <div class="table-wrap">
            <table class="table dash-compare">
                <thead>
                    <tr>
                        <th scope="col">Division</th>
                        <th scope="col" class="num">PAPs</th>
                        <th scope="col">Physical</th>
                        <th scope="col" class="num">Allotment</th>
                        <th scope="col" class="num">Obligations</th>
                        <th scope="col">Financial</th>
                        <th scope="col" class="num dash-compare-wrap">Open tasks</th>
                        <th scope="col" class="num dash-compare-wrap">Overdue tasks</th>
                        <th scope="col" class="num dash-compare-wrap">Documents overdue</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($cmp as $division)
                        <tr data-division="{{ $division['id'] }}">
                            <th scope="row">
                                @if($canReports)
                                    <a href="{{ route('reports.index', ['division_id' => $division['id']]) }}">{{ $division['name'] }}</a>
                                @else
                                    {{ $division['name'] }}
                                @endif
                                @if($division['code'])<span class="dash-sub">{{ $division['code'] }}</span>@endif
                            </th>
                            <td class="num">{{ $division['paps'] }}</td>
                            <td>
                                @if($division['physical'] === null)
                                    <span class="nil">No PAPs</span>
                                @else
                                    <span class="dash-meter">
                                        <span class="dash-meter-track"><span class="dash-meter-fill" style="width: {{ $division['physical'] }}%"></span></span>
                                        <span class="dash-meter-value">{{ number_format($division['physical'], 1) }}%</span>
                                    </span>
                                @endif
                            </td>
                            <td class="num"><x-money :amount="$division['allotment']" /></td>
                            <td class="num"><x-money :amount="$division['obligations']" /></td>
                            <td data-col="utilization">
                                @if($division['utilization'] === null)
                                    <span class="nil">No allotment</span>
                                @else
                                    @php $over = $division['utilization'] > 100; @endphp
                                    <span class="dash-meter dash-meter--finance {{ $over ? 'dash-meter--over' : '' }}">
                                        <span class="dash-meter-track"><span class="dash-meter-fill" style="width: {{ min(100, $division['utilization']) }}%"></span></span>
                                        <span class="dash-meter-value">@if($over)<span class="dash-num--danger">{{ number_format($division['utilization'], 1) }}%</span>@else{{ number_format($division['utilization'], 1) }}%@endif</span>
                                    </span>
                                    @if($over)<span class="dash-sub dash-num--danger">Obligations exceed allotment</span>@endif
                                @endif
                            </td>
                            <td class="num">
                                <x-dashboard.count :value="$division['open']" :href="DashboardMetrics::taskListUrl(['division' => $division['id'], 'open' => 1])" :label="'open tasks in ' . $division['name']" />
                            </td>
                            <td class="num {{ $division['overdue'] > 0 ? 'dash-num--danger' : '' }}">
                                <x-dashboard.count :value="$division['overdue']" :href="DashboardMetrics::taskListUrl(['division' => $division['id'], 'overdue' => 1])" :label="'overdue tasks in ' . $division['name']" />
                            </td>
                            <td class="num {{ $division['documents_overdue'] > 0 ? 'dash-num--danger' : '' }}">{{ $division['documents_overdue'] }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="9"><x-empty compact title="No divisions linked to this sector" body="An administrator links divisions to a sector in Organization." /></td></tr>
                    @endforelse
                </tbody>
                @if($cmp->count() > 1)
                    <tfoot>
                        <tr>
                            <th scope="row">Sector total</th>
                            <td class="num">{{ $cmpTotal['paps'] }}</td>
                            <td>{{ $cmpTotal['physical'] === null ? '—' : number_format($cmpTotal['physical'], 1) . '%' }}</td>
                            <td class="num"><x-money :amount="$cmpTotal['allotment']" /></td>
                            <td class="num"><x-money :amount="$cmpTotal['obligations']" /></td>
                            <td data-col="utilization">
                                @if($cmpTotal['utilization'] === null)
                                    —
                                @elseif($cmpTotal['utilization'] > 100)
                                    <span class="dash-meter dash-meter--finance dash-meter--over"><span class="dash-meter-value"><span class="dash-num--danger">{{ number_format($cmpTotal['utilization'], 1) }}%</span></span></span>
                                    <span class="dash-sub dash-num--danger">Obligations exceed allotment</span>
                                @else
                                    {{ number_format($cmpTotal['utilization'], 1) }}%
                                @endif
                            </td>
                            <td class="num"><x-dashboard.count :value="$cmpTotal['open']" :href="$taskUrl(['open' => 1])" label="open tasks in the sector" /></td>
                            <td class="num"><x-dashboard.count :value="$cmpTotal['overdue']" :href="$taskUrl(['overdue' => 1])" label="overdue tasks in the sector" /></td>
                            <td class="num">{{ $cmpTotal['documents_overdue'] }}</td>
                        </tr>
                    </tfoot>
                @endif
            </table>
        </div>

        @if(!empty($overdueDocuments))
            <x-slot:footer>
                <div class="dash-footnote">
                    Overdue documents you can open:
                    <x-dashboard.overdue-documents :counts="$overdueDocuments" />
                </div>
            </x-slot:footer>
        @endif
    </x-panel>

    <div class="dashboard-masonry">

        <div class="dashboard-masonry-left">

            <x-dashboard.document-matrix :rows="$taskOverview" :total="$taskOverviewTotal" />

            <x-dashboard.pap-table
                :paps="$papImplementation"
                :average="$overallImplementation"
                :show-division="true"
                empty-title="No PAPs in this sector yet"
                empty="PAPs of the sector's divisions show here once they are encoded for the active fiscal year." />

            {{-- STAFF WORKLOAD --}}
            <x-panel :level="2" id="workload" title="Staff workload" description="Everyone in the sector below Division Head, most overdue first. Select a name or count to open those tasks." class="dash-panel">
                <x-slot:actions>
                    <span class="dash-panel-count">{{ $staffWorkload->count() }} {{ $staffWorkload->count() === 1 ? 'person' : 'people' }}</span>
                </x-slot:actions>

                <div class="table-wrap">
                    <table class="table">
                        <thead>
                            <tr>
                                <th scope="col">Name</th>
                                <th scope="col">Division</th>
                                <th scope="col" class="num">Open</th>
                                <th scope="col" class="num">In review</th>
                                <th scope="col" class="num">Returned</th>
                                <th scope="col" class="num">Overdue</th>
                                <th scope="col" class="num">Completed</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($staffWorkload as $row)
                                @php
                                    $person = $row['user'];
                                    $personUrl = fn (array $extra = []) => $taskUrl(['assignee' => $person->id] + $extra);
                                @endphp
                                <tr>
                                    <th scope="row"><a href="{{ $personUrl() }}">{{ $person->name }}</a></th>
                                    <td>{{ $person->division?->name ?? '—' }}</td>
                                    <td class="num"><x-dashboard.count :value="$row['open']" :href="$personUrl(['open' => 1])" :label="'open tasks for ' . $person->name" /></td>
                                    <td class="num"><x-dashboard.count :value="$row['in_review']" :href="$personUrl(['status' => DashboardMetrics::STATUS_IN_REVIEW])" :label="'tasks in review for ' . $person->name" /></td>
                                    <td class="num {{ $row['returned'] > 0 ? 'dash-num--warn' : '' }}"><x-dashboard.count :value="$row['returned']" :href="$personUrl(['status' => DashboardMetrics::STATUS_RETURNED])" :label="'returned tasks for ' . $person->name" /></td>
                                    <td class="num {{ $row['overdue'] > 0 ? 'dash-num--danger' : '' }}"><x-dashboard.count :value="$row['overdue']" :href="$personUrl(['overdue' => 1])" :label="'overdue tasks for ' . $person->name" /></td>
                                    <td class="num"><x-dashboard.count :value="$row['completed']" :href="$personUrl(['status' => 'Completed'])" :label="'completed tasks for ' . $person->name" /></td>
                                </tr>
                            @empty
                                <tr><td colspan="7"><x-empty compact title="No staff assigned to this sector" /></td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </x-panel>

        </div>

        <div class="dashboard-masonry-right">

            {{-- APPROVALS QUEUE --}}
            <x-panel :level="2" id="review-queue" title="Approvals queue" description="Tasks at a review step assigned to you. Earlier steps are done and the task was forwarded to you." variant="action" class="dash-panel">
                <x-slot:actions>
                    <a href="{{ route('my-work.reviews') }}" class="btn btn--ghost btn--sm" title="Formerly the Action Center"><x-icon concept="my-reviews" /> Open my review list</a>
                </x-slot:actions>
                <x-dashboard.review-list :reviews="$myPendingReviews" empty="No task is waiting for your approval." />
            </x-panel>

            {{-- OVERDUE --}}
            <x-panel :level="2" id="overdue" title="Overdue" class="dash-panel">
                <x-slot:actions>
                    <span class="dash-panel-count">{{ $summary['overdue'] }} {{ $summary['overdue'] === 1 ? 'task' : 'tasks' }}</span>
                </x-slot:actions>

                <x-dashboard.task-queue
                    :tasks="$overdueTasks"
                    :show-assignee="true"
                    linkable="permitted"
                    empty-title="Nothing overdue"
                    empty="No active task in the sector is past its due date."
                    :meta="fn ($task) => [$task->pap?->division?->name ?? 'No division']" />
                @if($summary['overdue'] > $overdueTasks->count())
                    <x-slot:footer>
                        <a href="{{ $taskUrl(['overdue' => 1]) }}" class="dash-more-link">{{ $summary['overdue'] - $overdueTasks->count() }} more overdue in the task list</a>
                    </x-slot:footer>
                @endif
            </x-panel>

            <x-dashboard.upcoming-activities :activities="$upcomingActivities" empty="No sector activities scheduled from today onward." />

        </div>

    </div>

</div>

@endsection
