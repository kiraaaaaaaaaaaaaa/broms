@extends('layouts.app')

@use('App\Models\PapActivity')

@section('title', $activity->title)
@section('page-title', 'Activity')


@push('styles')
    <link rel="stylesheet" href="{{ asset('css/activities-ui.css') }}?v={{ @filemtime(public_path('css/activities-ui.css')) }}">
@endpush

@section('content')
@php
    [$pill, $pillLabel] = PapActivity::monitoringPill($monitoringStatus);
    $progress = min(100, max(0, $activity->progress));
    $taskCount = $activity->tasks->count();
    $quarter = ltrim((string) $activity->quarter, 'Qq');
    $quarterLabel = match ($quarter) {
        '1' => 'Q1, January to March',
        '2' => 'Q2, April to June',
        '3' => 'Q3, July to September',
        '4' => 'Q4, October to December',
        default => null,
    };
    $pap = $activity->pap;

    // Hierarchy, not history: PAPs > PAP > Activity.
    $breadcrumbs = array_values(array_filter([
        $canViewPap ? ['PAPs', route('paps.index')] : ['Activities', route('activities.index')],
        $pap ? [$pap->pap_code, $canViewPap ? route('paps.show', $pap) : null] : null,
        [$activity->title],
    ]));

    $createTaskUrl = $canCreateTask
        ? route('tasks.create', ['pap_id' => $activity->pap_id, 'activity_id' => $activity->id, 'from' => 'activity:' . $activity->id])
        : null;

    $readyCount = $readiness->where('state', 'done')->count();
    $canSeeDocuments = \Illuminate\Support\Facades\Gate::allows('viewAny', \App\Models\Document::class);

    $tabs = [
        'details' => 'Details',
        'tasks' => ['label' => 'Tasks', 'count' => $taskCount],
        'documents' => ['label' => 'Documents', 'count' => $readyCount . '/' . $readiness->count()],
        'timeline' => 'Timeline',
    ];
@endphp
<div class="act-page">

    <x-page-header :title="$activity->title" :breadcrumbs="$breadcrumbs">
        <x-slot:actions>
            @if($canUpdate)
                <a href="{{ route('activities.edit', $activity) }}" class="btn btn--secondary"><x-icon concept="edit" /> Edit activity</a>
            @endif
            @if($createTaskUrl)
                <a href="{{ $createTaskUrl }}" class="btn btn--primary"><x-icon concept="add" /> Create task for this activity</a>
            @endif
            <button type="button" class="btn btn--secondary" data-print-page><x-icon concept="print" /> Print summary</button>
        </x-slot:actions>
    </x-page-header>

    {{-- SUMMARY --}}
    <section class="x-summary" aria-label="Activity summary">
        <div>
            <p class="x-summary__id">
                @if($pap)
                    <x-control-no :value="$pap->pap_code" :href="$canViewPap ? route('paps.show', $pap) : null" label="PAP code" />
                @endif
                <x-status :status="$pill" :label="$pillLabel" />
            </p>
            <dl class="x-summary__facts">
                <div><dt>PAP</dt><dd>{{ $pap?->name ?? 'No PAP' }}</dd></div>
                <div><dt>Division</dt><dd>{{ $pap?->division?->name ?? '—' }}</dd></div>
                <div>
                    <dt>Schedule</dt>
                    <dd class="tnum">
                        @if($activity->start_date || $activity->end_date)
                            {{ $activity->start_date?->display() ?? '—' }}
                            @if($activity->end_date && (! $activity->start_date || ! $activity->end_date->isSameDay($activity->start_date)))
                                to {{ $activity->end_date->display() }}
                            @endif
                        @else
                            Not scheduled
                        @endif
                    </dd>
                </div>
                <div><dt>Focal person</dt><dd>{{ $activity->focalPerson?->name ?? 'Unassigned' }}</dd></div>
                <div><dt>Tasks</dt><dd><strong class="tnum">{{ $taskCount }}</strong> {{ \Illuminate\Support\Str::plural('task', $taskCount) }}</dd></div>
            </dl>
        </div>

        <div class="x-summary__meters">
            <div>
                <p class="x-summary__meter-label"><span>Progress</span></p>
                @include('reports.partials.bar', ['value' => $taskCount ? $progress : null, 'label' => 'Progress of ' . $activity->title])
                <p class="x-summary__meter-note">Average workflow progress of the tasks, Cancelled tasks left out.</p>
            </div>
            <div>
                <p class="x-summary__meter-label"><span>Documents ready</span> <strong class="tnum">{{ $readyCount }} of {{ $readiness->count() }}</strong></p>
                @include('reports.partials.bar', ['value' => $readiness->count() ? round($readyCount / $readiness->count() * 100, 1) : null, 'label' => 'Documents ready'])
            </div>
        </div>
    </section>

    <x-tabs name="activity" label="Activity sections" :tabs="$tabs">

        {{-- DETAILS --}}
        <x-tabs.panel name="details" title="Details" print>
            <div class="act-grid">
                <x-panel id="activity-details" title="Details">
                    <dl class="act-details">
                        <div>
                            <dt>PAP</dt>
                            <dd>
                                @if($pap)
                                    @if($canViewPap)
                                        <a href="{{ route('paps.show', $pap) }}" class="mono">{{ $pap->pap_code }}</a>
                                    @else
                                        <span class="mono">{{ $pap->pap_code }}</span>
                                    @endif
                                    <span class="act-sub">{{ $pap->name }}</span>
                                @else
                                    <span class="nil">—</span>
                                @endif
                            </dd>
                        </div>
                        <div>
                            <dt>Division</dt>
                            <dd>{!! $pap?->division ? e($pap->division->name) : '<span class="nil">—</span>' !!}</dd>
                        </div>
                        <div>
                            <dt>Location</dt>
                            <dd>{!! $activity->location ? e($activity->location) : '<span class="nil">—</span>' !!}</dd>
                        </div>
                        <div>
                            <dt>Focal person</dt>
                            <dd>{!! $activity->focalPerson ? e($activity->focalPerson->name) : '<span class="nil">Unassigned</span>' !!}</dd>
                        </div>
                        <div>
                            <dt>Start date</dt>
                            <dd class="tnum">{{ $activity->start_date?->display() ?? '—' }}</dd>
                        </div>
                        <div>
                            <dt>End date</dt>
                            <dd class="tnum">{{ $activity->end_date?->display() ?? '—' }}</dd>
                        </div>
                        <div>
                            <dt>Quarter</dt>
                            <dd>{!! $quarterLabel ? e($quarterLabel) : '<span class="nil">—</span>' !!}</dd>
                        </div>
                        <div>
                            <dt>Recorded status</dt>
                            <dd>{{ $activity->status }}</dd>
                        </div>
                        <div>
                            <dt>Added by</dt>
                            <dd>
                                {!! $activity->creator ? e($activity->creator->name) : '<span class="nil">—</span>' !!}
                                @if($activity->created_at)<span class="act-sub">{{ $activity->created_at->displayTime() }}</span>@endif
                            </dd>
                        </div>
                        <div>
                            <dt>Last changed by</dt>
                            <dd>
                                {!! $activity->updater ? e($activity->updater->name) : '<span class="nil">—</span>' !!}
                                @if($activity->updated_at)<span class="act-sub">{{ $activity->updated_at->displayTime() }}</span>@endif
                            </dd>
                        </div>
                        <div class="act-details__wide">
                            <dt>Description</dt>
                            <dd class="act-description">{!! $activity->description ? nl2br(e($activity->description)) : '<span class="nil">—</span>' !!}</dd>
                        </div>
                    </dl>
                </x-panel>

                <x-panel id="activity-progress" title="Progress" description="Average workflow progress of the tasks, Cancelled tasks left out." variant="muted">
                    @include('reports.partials.bar', ['value' => $taskCount ? $progress : null, 'label' => 'Progress of ' . $activity->title])
                    <p class="act-note">
                        {{ $pillLabel }}: status worked out from the dates and tasks, as in the Activity Monitoring report.
                        @if($activity->status !== $pillLabel && in_array($monitoringStatus, ['Upcoming', 'Ongoing', 'Delayed'], true))
                            Recorded as {{ $activity->status }}.
                        @endif
                    </p>
                </x-panel>
            </div>

            @if($canDelete)
                <x-panel id="activity-delete" title="Delete activity" variant="muted" data-print-hide>
                    @if($deleteBlocker)
                        <p class="act-note">{{ $deleteBlocker }}</p>
                        @if($canUpdate)
                            <div class="btn-row">
                                <a href="{{ route('activities.edit', $activity) }}" class="btn btn--secondary btn--sm"><x-icon concept="edit" /> Change status instead</a>
                            </div>
                        @endif
                    @else
                        <p class="act-note">
                            It leaves the activity list, the calendar and the Activity Monitoring report for {{ $pap?->pap_code ?? 'its PAP' }}.
                            No tasks are attached. An administrator can restore it from the database.
                        </p>
                        <x-confirm :action="route('activities.destroy', $activity)" method="DELETE" size="md"
                                   label="Delete activity" icon="delete"
                                   :confirm-label="'Confirm: delete ' . \Illuminate\Support\Str::limit($activity->title, 40)"
                                   :description="'It leaves the activity list, the calendar and the Activity Monitoring report for ' . ($pap?->pap_code ?? 'its PAP') . '. An administrator can restore it from the database.'" />
                    @endif
                </x-panel>
            @endif
        </x-tabs.panel>

        {{-- TASKS --}}
        <x-tabs.panel name="tasks" title="Tasks">
            <x-panel id="activity-tasks" title="Tasks" :description="$taskCount ? 'Tasks under this activity. Titles link to the tasks you can open.' : null">
                @if($createTaskUrl && $taskCount)
                    <x-slot:actions>
                        <a href="{{ $createTaskUrl }}" class="btn btn--secondary btn--sm"><x-icon concept="add" /> Create task</a>
                    </x-slot:actions>
                @endif

                @if($activity->tasks->isEmpty())
                    <x-empty compact icon="tasks"
                             title="No tasks yet"
                             body="Tasks created for this activity count toward its progress."
                             :action="$createTaskUrl ? ['label' => 'Create task for this activity', 'href' => $createTaskUrl] : null" />
                @else
                    <div class="table-wrap">
                        <table class="table" data-client-page="10" data-client-page-label="tasks">
                            <caption class="visually-hidden">Tasks under {{ $activity->title }}</caption>
                            <thead>
                                <tr>
                                    <th scope="col">Control no.</th>
                                    <th scope="col">Task</th>
                                    <th scope="col">Assignee</th>
                                    <th scope="col">Due</th>
                                    <th scope="col">Status</th>
                                    <th scope="col" class="act-col-progress">Progress</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($activity->tasks as $task)
                                    @php
                                        $canOpen = in_array((int) $task->id, $openableTaskIds, true);
                                        $taskUrl = $canOpen ? route('tasks.show', ['task' => $task, 'from' => 'activity:' . $activity->id]) : null;
                                        $detail = $taskProgress[(int) $task->id] ?? ['percent' => 0, 'groups_done' => 0, 'groups_total' => 0];
                                        $isLate = $task->due_date && $task->due_date->lt(today())
                                            && in_array($task->status?->name, \App\Services\WorkflowProgressService::ACTIVE_STATUSES, true);
                                    @endphp
                                    <tr>
                                        <td class="nowrap"><x-control-no :value="$task->controlNumber()" :href="$taskUrl" label="task control no." /></td>
                                        <td >
                                            <div class="d-flex justify-content-between">
                                            @if($taskUrl)
                                                <a href="{{ $taskUrl }}">{{ $task->task_name }}</a>
                                            @else
                                                {{ $task->task_name }}
                                                <span class="act-sub">Open to its assignees, reviewers and their heads</span>
                                            @endif
                                            @if($task->priority && $task->priority !== 'Normal')
                                                <span class="act-sub"><x-priority :value="$task->priority" /></span>
                                            @endif
                                            </div>
                                        </td>
                                        <td>{!! $task->assignee ? e($task->assignee->name) : '<span class="nil">Unassigned</span>' !!}</td>
                                        <td class="nowrap tnum {{ $isLate ? 'act-late' : '' }}">
                                            {{ $task->due_date?->display() ?? '—' }}
                                            @if($isLate)<span class="act-sub act-late">Past due</span>@endif
                                        </td>
                                        <td><x-status :status="$task->status?->name" /></td>
                                        <td class="act-col-progress">
                                            @include('reports.partials.bar', ['value' => $detail['percent'], 'label' => 'Progress of ' . $task->title])
                                            @if($detail['groups_total'])
                                                <span class="act-sub tnum">{{ $detail['groups_done'] }} of {{ $detail['groups_total'] }} steps</span>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </x-panel>
        </x-tabs.panel>

        {{-- DOCUMENTS: readiness checklist + linked logbook documents --}}
        <x-tabs.panel name="documents" title="Documents">
            <x-panel id="activity-readiness" title="Document readiness" description="The papers this activity needs. Each one is ready when its task (by task type) is completed.">
                <ol class="x-checklist" aria-label="Document readiness: {{ $readyCount }} of {{ $readiness->count() }} ready">
                    @foreach($readiness as $item)
                        @php
                            $readyTask = $item['task'];
                            $readyUrl = $readyTask && in_array((int) $readyTask->id, $openableTaskIds, true)
                                ? route('tasks.show', ['task' => $readyTask, 'from' => 'activity:' . $activity->id])
                                : null;
                            [$stateIcon, $stateText] = match ($item['state']) {
                                'done' => ['completed', 'ready'],
                                'started' => ['in-progress', 'in progress'],
                                default => ['pending', 'not started'],
                            };
                        @endphp
                        <li class="x-checklist__item x-checklist__item--{{ $item['state'] }}">
                            <span class="x-checklist__icon" aria-hidden="true">
                                <x-icon :concept="$stateIcon" />
                            </span>
                            <div>
                                <p class="x-checklist__name">
                                    {{ $item['label'] }}
                                    <span class="visually-hidden">: {{ $stateText }}</span>
                                </p>
                                <p class="x-checklist__note">
                                    @if($readyTask)
                                        <x-status :status="$readyTask->status?->name" />
                                        <x-control-no :value="$readyTask->controlNumber()" :href="$readyUrl" :copy="false" />
                                    @elseif($createTaskUrl)
                                        Not started. <a href="{{ $createTaskUrl }}">Create the {{ $item['label'] }} task</a>
                                    @else
                                        Not started yet
                                    @endif
                                </p>
                            </div>
                        </li>
                    @endforeach
                </ol>
            </x-panel>

            @include('paps.partials.linked-documents', [
                'documents' => $linkedDocuments,
                'description' => 'Logbook documents linked to the tasks of this activity.',
                'from' => 'activity:' . $activity->id,
                'emptyBody' => 'Documents appear here when someone links them to one of this activity\'s tasks from the document page.',
                'openableTaskIds' => $openableTaskIds,
                'level' => 3,
            ])
        </x-tabs.panel>

        {{-- TIMELINE --}}
        <x-tabs.panel name="timeline" title="Timeline">
            <x-panel id="activity-timeline" title="Timeline" description="What happened to this activity and its tasks, newest first.">
                @if($timeline->isEmpty())
                    <x-empty compact icon="history" title="Nothing recorded yet" />
                @else
                    <div class="table-wrap">
                        <table class="table table--compact" data-client-page="10" data-client-page-label="timeline entries">
                            <caption class="visually-hidden">Timeline of {{ $activity->title }}</caption>
                            <thead>
                                <tr>
                                    <th scope="col">When</th>
                                    <th scope="col">What happened</th>
                                    <th scope="col">By</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($timeline as $entry)
                                    <tr>
                                        <td class="nowrap tnum"><time datetime="{{ $entry['at']->toIso8601String() }}">{{ $entry['at']->displayTime() }}</time></td>
                                        <td>
                                            {{ $entry['action'] }}
                                            @if($entry['detail'])<span class="act-sub">{{ $entry['detail'] }}</span>@endif
                                        </td>
                                        <td>{!! $entry['who'] ? e($entry['who']) : '<span class="nil">—</span>' !!}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </x-panel>
        </x-tabs.panel>

    </x-tabs>
</div>
@endsection
