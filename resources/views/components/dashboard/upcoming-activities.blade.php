@props([
    'activities',
    'limit' => 6,
    'empty' => 'No activities scheduled from today onward.',
    'level' => 2,
    // Also list the next office calendar entries (CalendarEvent::visibleTo).
    'office' => true,
    'officeLimit' => 3,
])

{{-- Next activities (already limited to PapActivity::visibleTo by the
     controller). A row links to the activity only when the viewer may open
     it; the rest live in the calendar. No inner scroll. --}}
@php
    $shown = $activities->take($limit);
    $more = max(0, $activities->count() - $shown->count());
    $metrics = app(\App\Services\DashboardMetrics::class);
    $viewer = auth()->user();
    // Next office calendar entries the viewer may see (holidays, meetings…).
    $officeEvents = $office && $viewer
        ? \App\Models\CalendarEvent::query()->visibleTo($viewer)->upcoming()->limit($officeLimit)->get()
        : collect();
@endphp

@if($officeEvents->isNotEmpty())
    @pushOnce('styles', 'calendar-events-css')
    <link rel="stylesheet" href="{{ asset('css/calendar-events.css') }}?v={{ @filemtime(public_path('css/calendar-events.css')) }}">
    @endPushOnce
@endif

@pushOnce('styles', 'dashboards-ui-css')
<link rel="stylesheet" href="{{ asset('css/dashboards-ui.css') }}?v={{ @filemtime(public_path('css/dashboards-ui.css')) }}">
@endPushOnce

<x-panel title="Upcoming activities" :level="$level" {{ $attributes->merge(['class' => 'dash-panel dash-upcoming']) }}>
    <x-slot:actions>
        <a href="{{ route('calendar.index') }}" class="btn btn--ghost btn--sm"><x-icon concept="calendar" /> Open calendar</a>
    </x-slot:actions>

    @if($shown->isEmpty())
        <x-empty title="No upcoming activities" :body="$empty" />
    @else
        <ul class="dash-upcoming-list">
            @foreach($shown as $activity)
                @php
                    $isOngoing = $activity->start_date
                        && $activity->end_date
                        && today()->betweenIncluded($activity->start_date, $activity->end_date);
                    $canOpen = $viewer && $metrics->canViewActivity($viewer, $activity->id);
                @endphp
                <li>
                    @if($canOpen)<a href="{{ route('activities.show', $activity->id) }}" class="upcoming-activity-item">@else<div class="upcoming-activity-item dash-upcoming-item--static">@endif
                        <span class="activity-date-block {{ $activity->start_date?->isToday() ? 'activity-today' : '' }}" aria-hidden="true">
                            <span class="activity-month">{{ $activity->start_date?->format('M') }}</span>
                            <strong class="activity-day">{{ $activity->start_date?->format('j') }}</strong>
                        </span>

                        <span class="activity-information">
                            <strong class="activity-title">{{ $activity->title }}</strong>

                            @if($activity->location)
                                <span class="dash-upcoming-location">
                                    <x-icon concept="location" />
                                    {{ $activity->location }}
                                </span>
                            @endif

                            <span class="activity-duration">
                                <time datetime="{{ $activity->start_date?->toDateString() }}">{{ $activity->start_date?->display() }}</time>
                                @if($activity->end_date && !$activity->end_date->isSameDay($activity->start_date))
                                    to <time datetime="{{ $activity->end_date->toDateString() }}">{{ $activity->end_date->display() }}</time>
                                @endif
                            </span>
                        </span>

                        @if($isOngoing)
                            <span class="dash-upcoming-when">Ongoing</span>
                        @endif
                    @if($canOpen)</a>@else</div>@endif
                </li>
            @endforeach
        </ul>
    @endif

    @if($officeEvents->isNotEmpty())
        @php $officeHeadingId = 'dash-office-events-' . \Illuminate\Support\Str::random(6); @endphp
        <section class="dash-office-events" aria-labelledby="{{ $officeHeadingId }}">
            <h{{ min(6, $level + 1) }} class="dash-office-events__title" id="{{ $officeHeadingId }}">Office calendar</h{{ min(6, $level + 1) }}>
            <ul class="dash-office-events__list">
                @foreach($officeEvents as $officeEvent)
                    <li>
                        <a href="{{ route('calendar.index', ['view' => 'dayGridMonth', 'date' => $officeEvent->starts_at->copy()->startOfMonth()->toDateString()]) }}"
                           class="dash-office-events__item calendar-event--{{ $officeEvent->colorKey() }}">
                            <span class="calendar-swatch" aria-hidden="true"></span>
                            <span class="dash-office-events__text">
                                <span class="dash-office-events__name">{{ $officeEvent->title }}</span>
                                <span class="dash-office-events__when">{{ $officeEvent->category }} · {{ $officeEvent->whenLabel() }}@if($officeEvent->location) · {{ $officeEvent->location }}@endif</span>
                            </span>
                        </a>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    @if($more > 0)
        <x-slot:footer>
            <a href="{{ route('calendar.index') }}" class="dash-more-link">{{ $more }} more in the calendar</a>
        </x-slot:footer>
    @endif
</x-panel>
