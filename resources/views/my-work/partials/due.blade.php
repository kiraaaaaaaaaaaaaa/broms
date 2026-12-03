{{-- Due label. $due (Carbon|null), $done (bool, optional) --}}
@if($due)
    @php
        $done = $done ?? false;
        $tone = $done ? '' : ($due->lt(today()) ? 'is-overdue' : ($due->isToday() ? 'is-today' : ''));
    @endphp
    <time class="mw-due {{ $tone }}" datetime="{{ $due->toDateString() }}" title="{{ $due->format('l') }}, {{ $due->display() }}">
        {{ $done ? 'Was due ' . $due->display() : \App\Http\Controllers\MyWorkController::dueLabel($due) }}
    </time>
@endif
