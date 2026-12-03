@props(['date' => null, 'status' => null])

{{-- Due date with an overdue / due-today signal. Same rule as WorkflowProgressService::isOverdue(). --}}
@php
    $active = in_array($status, \App\Services\WorkflowProgressService::ACTIVE_STATUSES, true);
@endphp

@if(!$date)
    <span class="dash-due dash-due--none">No due date</span>
@elseif($active && $date->lt(today()))
    @php $days = (int) $date->diffInDays(today()); @endphp
    <span class="dash-due dash-due--overdue">
        <time datetime="{{ $date->toDateString() }}">{{ $date->display() }}</time>
        · {{ $days }} {{ $days === 1 ? 'day' : 'days' }} overdue
    </span>
@elseif($active && $date->isToday())
    <span class="dash-due dash-due--today">Due today</span>
@else
    <span class="dash-due"><time datetime="{{ $date->toDateString() }}">{{ $date->display() }}</time></span>
@endif
