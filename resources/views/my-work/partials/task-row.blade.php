{{-- Official task row (not tickable). $task, $showReturn, $waiting (optional: due shown muted, not as overdue) --}}
@php
    $controlNo = \App\Http\Controllers\MyWorkController::taskControlNo($task);
    $returnedReview = $showReturn
        ? $task->reviews
            ->where('status', 'Returned')
            ->sortByDesc(fn ($review) => $review->returned_at ?? $review->updated_at)
            ->first()
        : null;
@endphp
<li class="mw-row mw-row--task" data-kind="task" data-task-id="{{ $task->id }}">
    <span class="mw-row__marker" aria-hidden="true" title="Official task">
        <x-icon concept="task" />
    </span>

    <div class="mw-row__main">
        <a href="{{ route('tasks.show', $task->id) }}" class="mw-row__title">{{ $task->title }}</a>

        <div class="mw-row__meta">
            <span class="mw-ctl">{{ $controlNo }}</span>
            @if($task->pap?->pap_code)
                <span class="mw-meta-item">{{ \Illuminate\Support\Str::startsWith($task->pap->pap_code, 'PAP') ? $task->pap->pap_code : 'PAP ' . $task->pap->pap_code }}</span>
            @elseif($task->isGeneral())
                <x-general-badge class="mw-meta-item" />
            @endif
            @include('my-work.partials.due', ['due' => $task->due_date, 'done' => $waiting ?? false])
        </div>

        @if($returnedReview)
            <p class="mw-row__return">
                Returned by {{ $returnedReview->reviewer?->name ?? 'a reviewer' }}@if($returnedReview->returned_at) on {{ $returnedReview->returned_at->display() }}@endif:
                <q>{{ \Illuminate\Support\Str::limit($returnedReview->remarks ?: 'No remarks given.', 160) }}</q>
            </p>
        @endif
    </div>

    <div class="mw-row__status">
        <x-status :status="$task->status?->name" />
    </div>
</li>
