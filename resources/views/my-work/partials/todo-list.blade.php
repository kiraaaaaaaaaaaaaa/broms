{{-- To-do view: Returned to me, Today, This week, Later, No date, With reviewers, On hold, Done. --}}
@php
    $groupLabels = [
        'today' => 'Today',
        'week' => 'This week',
        'later' => 'Later',
        'none' => 'No date',
    ];
    $groupHints = [
        'today' => 'Due today or overdue',
        'week' => 'Through ' . $mw['endOfWeek']->format('D') . ', ' . $mw['endOfWeek']->display(),
        'later' => 'After ' . $mw['endOfWeek']->display(),
        'none' => 'No due date set',
    ];
    $withReviewers = $mw['withReviewers'] ?? collect();
    $onHold = $mw['onHold'] ?? collect();
    $hasAnything = $mw['returned']->isNotEmpty()
        || $withReviewers->isNotEmpty()
        || $onHold->isNotEmpty()
        || collect($mw['groups'])->flatten(1)->isNotEmpty()
        || $mw['doneTodos']->isNotEmpty();
@endphp

@if($mw['returned']->isNotEmpty())
    <div class="mw-group mw-group--returned">
        <h3 class="mw-group__title" id="mw-group-returned" tabindex="-1">
            Returned to me <span class="mw-num mw-count">{{ $mw['returned']->count() }}</span>
            <span class="mw-group__hint">Fix and resubmit from the task page</span>
        </h3>
        <ul class="mw-list">
            @foreach($mw['returned'] as $task)
                @include('my-work.partials.task-row', ['task' => $task, 'showReturn' => true])
            @endforeach
        </ul>
    </div>
@else
    <span id="mw-group-returned" tabindex="-1" class="mw-sr">Nothing returned to you</span>
@endif

@foreach($groupLabels as $key => $label)
    @php $rows = $mw['groups'][$key]; @endphp
    @if(count($rows))
        <div class="mw-group">
            <h3 class="mw-group__title" id="mw-group-{{ $key }}" tabindex="-1">
                {{ $label }} <span class="mw-num mw-count">{{ count($rows) }}</span>
                <span class="mw-group__hint">{{ $groupHints[$key] }}</span>
            </h3>
            <ul class="mw-list">
                @foreach($rows as $row)
                    @if($row['kind'] === 'task')
                        @include('my-work.partials.task-row', ['task' => $row['model'], 'showReturn' => false])
                    @else
                        @include('my-work.partials.todo-row', ['item' => $row['model']])
                    @endif
                @endforeach
            </ul>
        </div>
    @elseif($key === 'today')
        <span id="mw-group-today" tabindex="-1" class="mw-sr">Nothing due today</span>
    @endif
@endforeach

{{-- Waiting on someone else: not counted as due or overdue. --}}
@if($withReviewers->isNotEmpty())
    <div class="mw-group mw-group--waiting">
        <h3 class="mw-group__title" id="mw-group-reviewers" tabindex="-1">
            With reviewers <span class="mw-num mw-count">{{ $withReviewers->count() }}</span>
            <span class="mw-group__hint">Nothing to do until a reviewer acts</span>
        </h3>
        <ul class="mw-list">
            @foreach($withReviewers as $task)
                @include('my-work.partials.task-row', ['task' => $task, 'showReturn' => false, 'waiting' => true])
            @endforeach
        </ul>
    </div>
@endif

@if($onHold->isNotEmpty())
    <div class="mw-group mw-group--waiting">
        <h3 class="mw-group__title" id="mw-group-hold" tabindex="-1">
            On hold <span class="mw-num mw-count">{{ $onHold->count() }}</span>
            <span class="mw-group__hint">Paused until the task owner resumes it</span>
        </h3>
        <ul class="mw-list">
            @foreach($onHold as $task)
                @include('my-work.partials.task-row', ['task' => $task, 'showReturn' => false, 'waiting' => true])
            @endforeach
        </ul>
    </div>
@endif

@if($mw['doneTodos']->isNotEmpty())
    <details class="mw-done">
        <summary>Done <span class="mw-num mw-count">{{ $mw['doneTodos']->count() }}</span></summary>
        <ul class="mw-list">
            @foreach($mw['doneTodos'] as $item)
                @include('my-work.partials.todo-row', ['item' => $item])
            @endforeach
        </ul>
    </details>
@endif

@unless($hasAnything)
    <div class="mw-empty">
        <p class="mw-empty__title">Your list is empty.</p>
        <p>Official tasks assigned to you will appear here with their due dates. Add a personal to-do above to track your own steps.</p>
    </div>
@endunless
