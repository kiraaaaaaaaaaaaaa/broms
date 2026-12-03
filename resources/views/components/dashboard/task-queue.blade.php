@props([
    'tasks',
    'empty' => 'Nothing is waiting here.',
    'emptyTitle' => 'Nothing here',
    'showAssignee' => false,
    'showControlNo' => false,
    'linkable' => true,
    'meta' => null,
    'side' => null,
    'status' => null,
])

{{--
    <x-dashboard.task-queue :tasks="$overdueTasks" :show-assignee="true"
                            empty-title="Nothing overdue" empty="No active task is past its due date." />

    The short task list used by every dashboard panel ("Overdue", "Returned
    for revision", "Waiting for your review", ...). Each row shows the task
    title, its task number / PAP code, a status pill and the due date.

    Props:
      tasks          Task models, or arrays with a 'task' key (e.g. ['task' => $task, 'stage' => [...]])
      empty          plain-language text shown when there is nothing to list
      emptyTitle     the short heading of that empty message
      showAssignee   add the assignee's name ("Unassigned" when none)
      showControlNo  add the task number before the PAP code
      linkable       true: every row opens the task; false: plain text rows;
                     'permitted': a row links only when the viewer may open
                     the task (WorkflowProgressService::canOpenTask), so no
                     row leads to a 403
      meta           fn ($item, $task): string[]  extra details under the title
      side           fn ($item, $task): string[]  extra notes beside the status (e.g. "Waiting 3 days")
      status         fn ($item, $task): ?string   the pill text (default: the task's status)

    All texts are escaped; the closures return plain strings, never HTML.
--}}
@php
    $viewer = auth()->user();
    $progress = $linkable === 'permitted' ? app(\App\Services\WorkflowProgressService::class) : null;
@endphp

@if($tasks->isEmpty())
    <x-empty :title="$emptyTitle" :body="$empty" />
@else
    <ul {{ $attributes->class(['dash-queue']) }}>
        @foreach($tasks as $item)
            @php
                $task = is_array($item) ? $item['task'] : $item;
                $canOpen = $linkable === 'permitted'
                    ? ($viewer && $progress->canOpenTask($viewer, $task))
                    : (bool) $linkable;
                $metaItems = $meta ? array_filter((array) $meta($item, $task), 'filled') : [];
                $sideItems = $side ? array_filter((array) $side($item, $task), 'filled') : [];
                $statusText = $status ? $status($item, $task) : $task->status?->name;
            @endphp
            <li>
                @if($canOpen)<a href="{{ route('tasks.show', $task->id) }}" class="dash-queue-item">@else<div class="dash-queue-item dash-queue-item--static">@endif
                    <span class="dash-queue-main">
                        <span class="dash-queue-title">{{ $task->title }}</span>
                        <span class="dash-queue-meta">
                            @if($showControlNo)
                                <x-control-no :value="\App\Services\DashboardMetrics::taskControlNo($task)" :copy="false" label="task number" />
                            @endif
                            @if($task->pap?->pap_code)
                                <x-control-no :value="$task->pap->pap_code" :copy="false" label="PAP code" />
                            @elseif($task->isGeneral())
                                <x-general-badge />
                            @endif
                            @foreach($metaItems as $text)
                                <span>{{ $text }}</span>
                            @endforeach
                            @if($showAssignee)
                                <span>{{ $task->assignee?->name ?? 'Unassigned' }}</span>
                            @endif
                        </span>
                    </span>
                    <span class="dash-queue-side">
                        <x-status :status="$statusText" />
                        @foreach($sideItems as $text)
                            <span class="dash-queue-age">{{ $text }}</span>
                        @endforeach
                        <x-dashboard.due :date="$task->due_date" :status="$task->status?->name" />
                    </span>
                @if($canOpen)</a>@else</div>@endif
            </li>
        @endforeach
    </ul>
@endif
