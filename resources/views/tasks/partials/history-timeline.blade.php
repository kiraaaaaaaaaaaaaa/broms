{{--
    The task's History: ONE timeline, newest first (task activity log and
    review / external routing history), built by
    App\View\Presenters\TaskHistoryTimeline. Expects:
      $timeline        Collection of entries (see the presenter)
      $historyVisible  int  entries shown before "Show earlier entries"

    An entry recorded while an administrator was acting as another user
    reads "by Admin X (acting as Y)" (entry acting_by).
--}}
@php
    $historyVisible = $historyVisible ?? 8;
@endphp

@if($timeline->isNotEmpty())

<ol class="p1-timeline" id="taskTimeline">
    @foreach($timeline as $entry)
    <li class="p1-timeline-item p1-timeline-item--{{ $entry['kind'] }}" @if($loop->index >= $historyVisible) hidden data-older @endif>

        <div class="p1-timeline-head">
            <strong class="p1-timeline-action">{{ $entry['action'] }}</strong>

            @if($entry['at'])
            <time class="p1-num" datetime="{{ $entry['at']->toIso8601String() }}">{{ $entry['at']->displayTime() }}</time>
            @endif
        </div>

        <p class="p1-timeline-who">
            @if(!empty($entry['acting_by']))
                by {{ $entry['acting_by'] }} (acting as {{ $entry['who'] }})
            @else
                {{ $entry['who'] }}
            @endif
            @if($entry['context'])<span class="p1-timeline-context"> · {{ $entry['context'] }}</span>@endif
        </p>

        @if($entry['from'] || $entry['to'])
        <p class="p1-timeline-change">
            @if($entry['from'])
            <x-status :status="$entry['from']" />
            <x-icon concept="next" class="p1-timeline-arrow" />
            <span class="visually-hidden">changed to</span>
            @else
            <span>Set to</span>
            @endif
            @if($entry['to'])
            <x-status :status="$entry['to']" />
            @endif
        </p>
        @endif

        @if($entry['note'])
        <p class="p1-timeline-who p1-timeline-context">{{ $entry['note'] }}</p>
        @endif

        @if($entry['remarks'])
        <blockquote class="p1-timeline-remarks">{{ $entry['remarks'] }}</blockquote>
        @endif

        @if(!empty($entry['details']))
        <dl class="p1-timeline-details">
            @foreach($entry['details'] as $label => $value)
            <div>
                <dt>{{ $label }}</dt>
                <dd>{{ $value }}</dd>
            </div>
            @endforeach
        </dl>
        @endif

    </li>
    @endforeach
</ol>

@if($timeline->count() > $historyVisible)
@php $older = $timeline->count() - $historyVisible; @endphp
<button type="button" class="btn btn--secondary btn--sm p1-timeline-toggle" id="taskTimelineToggle" aria-controls="taskTimeline" aria-expanded="false" data-more="Show {{ $older }} earlier {{ \Illuminate\Support\Str::plural('entry', $older) }}" data-less="Show only the latest {{ $historyVisible }}">
    Show {{ $older }} earlier {{ \Illuminate\Support\Str::plural('entry', $older) }}
</button>
@endif

@else

<x-empty compact icon="history" title="No history yet" body="Status changes, reviews, forwarding and file uploads will be listed here as they happen." />

@endif
