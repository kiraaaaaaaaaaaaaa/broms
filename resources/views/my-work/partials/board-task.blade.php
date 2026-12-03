{{-- Official task card. $task, $columnKey, $columns --}}
@php $controlNo = \App\Http\Controllers\MyWorkController::taskControlNo($task); @endphp
<li class="mw-card mw-card--task"
    draggable="true"
    data-kind="task"
    data-id="{{ $task->id }}"
    data-column="{{ $columnKey }}"
    data-move-url="{{ route('my-work.tasks.move', $task->id) }}">
    <div class="mw-card__top">
        <span class="mw-ctl">{{ $controlNo }}</span>
        <x-status :status="$task->status?->name" />
    </div>

    <a href="{{ route('tasks.show', $task->id) }}" class="mw-card__title">{{ $task->title }}</a>

    <div class="mw-card__foot">
        {{-- For Review waits on reviewers: show "Was due", not a red Overdue. --}}
        @include('my-work.partials.due', ['due' => $task->due_date, 'done' => in_array($columnKey, ['done', 'for_review'], true)])
        @include('my-work.partials.move-menu', [
            'id' => 'task-' . $task->id,
            'columnKey' => $columnKey,
            'columns' => $columns,
            'label' => $controlNo,
            // Only the moves the workflow allows from here (see MyWorkController::moveTask).
            'allowed' => match ($columnKey) {
                'open' => ['in_progress'],
                'in_progress', 'for_revision' => ['for_review'],
                default => [],
            },
            'taskUrl' => route('tasks.show', $task->id),
        ])
    </div>
</li>
