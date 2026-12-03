@props([
    'reviews',
    'empty' => 'No reviews are waiting.',
    'showReviewer' => false,
    'upNext' => false,
])

{{-- A queue of task_reviews rows, drawn by <x-dashboard.task-queue>. A row
     links to the task only when the viewer may open it
     (WorkflowProgressService::canOpenTask mirrors
     TaskController::canAccessTask); otherwise it renders as plain text. --}}
@php
    $progress = app(\App\Services\WorkflowProgressService::class);
    $items = $reviews->map(fn ($review) => ['task' => $review->task, 'review' => $review]);
@endphp

<x-dashboard.task-queue
    :tasks="$items"
    empty-title="Nothing to review"
    :empty="$empty"
    :show-control-no="true"
    linkable="permitted"
    :status="fn ($item) => $item['review']->status"
    :meta="fn ($item, $task) => array_filter([
        \Illuminate\Support\Str::before($progress->currentStage($task)['label'], ' · '),
        $showReviewer ? 'Reviewer: ' . ($item['review']->reviewer?->name ?? 'Unassigned') : null,
        $upNext ? 'Waiting for ' . ($task->assignee?->name ?? 'the assignee') . ' to forward it' : null,
    ])"
    :side="function ($item) use ($progress, $upNext) {
        if ($upNext) {
            return [];
        }
        $days = $progress->daysWaiting($item['review']);

        return ['Waiting ' . ($days === 0 ? 'since today' : $days . ($days === 1 ? ' day' : ' days'))];
    }" />
