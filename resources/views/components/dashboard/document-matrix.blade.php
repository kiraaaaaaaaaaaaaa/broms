@props([
    'rows',
    'total' => null,
    'heading' => 'Document readiness',
    'empty' => 'No PAP activities in this fiscal year yet.',
    'level' => 2,
])

{{-- Concept Note / APF / Memo / PAR per activity: the office's own
     checklist. Columns come from the task's task type (task_types), never
     from the task title. See DashboardMetrics::READINESS_TASK_TYPES.
     Activity titles, PAP codes and task numbers link only where the viewer
     may open them. --}}
@php
    $columns = \App\Services\DashboardMetrics::READINESS_COLUMNS;
    $metrics = app(\App\Services\DashboardMetrics::class);
    $viewer = auth()->user();
    $total = $total ?? $rows->count();
    $hidden = max(0, $total - $rows->count());
    $canListActivities = $viewer?->can('activities.view') ?? false;
@endphp

<x-panel :title="$heading" :level="$level"
         description="Latest task of each document type per activity. A dash means no task of that type has been created yet."
         {{ $attributes->merge(['class' => 'dash-panel']) }}>
    <x-slot:actions>
        <span class="dash-panel-count">@if($hidden > 0){{ $rows->count() }} of {{ $total }} activities @else{{ $rows->count() }} {{ $rows->count() === 1 ? 'activity' : 'activities' }}@endif</span>
    </x-slot:actions>

    <div class="table-wrap">
        <table class="table dash-matrix">
            <thead>
                <tr>
                    <th scope="col">Activity</th>
                    @foreach($columns as $label)
                        <th scope="col">{{ $label }}</th>
                    @endforeach
                    <th scope="col" class="num">Done</th>
                </tr>
            </thead>
            <tbody>
                @forelse($rows as $row)
                    <tr>
                        <th scope="row">
                            @if($viewer && $metrics->canViewActivity($viewer, $row['activity_id']))
                                <a href="{{ route('activities.show', $row['activity_id']) }}">{{ $row['activity_title'] }}</a>
                            @else
                                {{ $row['activity_title'] }}
                            @endif
                            <span class="dash-sub">
                                @if($row['pap_code'])<x-dashboard.pap-code :id="$row['pap_id'] ?? null" :code="$row['pap_code']" :copy="false" />@endif
                                {{ $row['pap_name'] }}
                            </span>
                        </th>
                        @foreach($columns as $key => $label)
                            @php $cell = $row['categories'][$key] ?? null; @endphp
                            <td data-readiness="{{ $key }}">
                                @if($cell)
                                    <span class="dash-matrix-cell" title="{{ $cell['title'] }}">
                                        <x-status :status="$cell['status']" />
                                        <x-control-no :value="$cell['control_no']" :href="$cell['can_open'] ? route('tasks.show', $cell['id']) : null" :copy="false" label="task number" />
                                    </span>
                                @else
                                    <span class="dash-matrix-none"><span aria-hidden="true">—</span><span class="visually-hidden">No {{ $label }} task yet</span></span>
                                @endif
                            </td>
                        @endforeach
                        <td class="num">{{ $row['ready'] }}/{{ count($columns) }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="{{ count($columns) + 2 }}"><x-empty compact title="No activities yet" :body="$empty" /></td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @if($hidden > 0 && $canListActivities)
        <x-slot:footer>
            <a class="dash-more-link" href="{{ route('activities.index') }}">{{ $hidden }} more {{ $hidden === 1 ? 'activity' : 'activities' }} in Activities</a>
        </x-slot:footer>
    @endif
</x-panel>
