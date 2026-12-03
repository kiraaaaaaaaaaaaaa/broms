@props([
    'paps',
    'average' => 0,
    'showDivision' => false,
    'emptyTitle' => 'No PAPs for this fiscal year',
    'empty' => 'PAPs show here once they are encoded under the active fiscal year.',
    'emptyAction' => null,
    'level' => 2,
])

{{--
    <x-dashboard.pap-table :paps="$papImplementation" :average="$overallImplementation" :show-division="true" />

    The "PAP implementation" panel shared by the office, sector and division
    dashboards: one row per PAP with its code, name, (division), number of
    activities and a progress bar. Rows come from
    DashboardMetrics (['id', 'code', 'name', 'division', 'division_id',
    'activity_count', 'progress']). The division links to Reports only for
    viewers with reports.view; the PAP code links only where the viewer may
    open the PAP (<x-dashboard.pap-code>).
--}}
@php
    $canReports = auth()->user()?->can('reports.view') ?? false;
    $count = $paps->count();
    $columns = $showDivision ? 5 : 4;
@endphp

<x-panel :level="$level" title="PAP implementation" description="Average of activity progress. Activity progress counts completed review steps." {{ $attributes->merge(['class' => 'dash-panel']) }}>
    <x-slot:actions>
        <span class="dash-panel-count">Average {{ number_format($average, 1) }}% · {{ $count }} {{ $count === 1 ? 'PAP' : 'PAPs' }}</span>
    </x-slot:actions>

    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th scope="col">PAP code</th>
                    <th scope="col">Name</th>
                    @if($showDivision)
                        <th scope="col">Division</th>
                    @endif
                    <th scope="col" class="num">Activities</th>
                    <th scope="col">Progress</th>
                </tr>
            </thead>
            <tbody>
                @forelse($paps as $pap)
                    <tr>
                        <td><x-dashboard.pap-code :id="$pap['id']" :code="$pap['code']" /></td>
                        <td>{{ $pap['name'] }}</td>
                        @if($showDivision)
                            <td>
                                @if($pap['division'] && $canReports && $pap['division_id'])
                                    <a href="{{ route('reports.index', ['division_id' => $pap['division_id']]) }}">{{ $pap['division'] }}</a>
                                @else
                                    {{ $pap['division'] ?? '—' }}
                                @endif
                            </td>
                        @endif
                        <td class="num">{{ $pap['activity_count'] }}</td>
                        <td>
                            <span class="dash-meter">
                                <span class="dash-meter-track"><span class="dash-meter-fill" style="width: {{ max(0, min(100, (float) $pap['progress'])) }}%"></span></span>
                                <span class="dash-meter-value">{{ number_format($pap['progress'], 0) }}%</span>
                            </span>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="{{ $columns }}"><x-empty compact :title="$emptyTitle" :body="$empty" :action="$emptyAction" /></td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</x-panel>
