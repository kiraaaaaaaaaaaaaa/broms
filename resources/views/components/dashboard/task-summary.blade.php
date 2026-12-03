@props([
    'summary',
    'figures' => [],
    'caption' => null,
    'heading' => 'Task status',
    'filters' => [],
])

{{--
    Linked headline counts plus one segmented status bar.
    $figures: list of ['value' => int, 'label' => string, 'href' => ?string, 'tone' => null|'warn'|'danger']
    A figure without 'href', or with a zero value, renders as plain text.
    $filters: the dashboard's task-list scope (e.g. ['division' => 4]);
    each legend item links to the task list with that scope and ?status=.
--}}
@php
    $total = max(0, (int) $summary['total']);
    $segments = collect($summary['by_status'])->filter(fn ($count) => $count > 0);
    $headingId = 'dash-summary-' . \Illuminate\Support\Str::random(6);
    $barLabel = $segments->map(fn ($count, $status) => $count . ' ' . $status)->implode(', ');
@endphp

<section class="dash-summary" aria-labelledby="{{ $headingId }}">
    <div class="dash-summary-head">
        <h2 id="{{ $headingId }}" class="dash-summary-title">{{ $heading }}</h2>
        @if($caption)
            <span class="dash-summary-caption">{{ $caption }}</span>
        @endif
    </div>

    @if(!empty($figures))
        <ul class="dash-figures">
            @foreach($figures as $figure)
                @php
                    $value = (int) ($figure['value'] ?? 0);
                    $tone = $value > 0 ? ($figure['tone'] ?? null) : null;
                @endphp
                <li>
                    @if($value > 0 && !empty($figure['href']))
                        <a href="{{ $figure['href'] }}" class="dash-figure {{ $tone ? 'dash-figure--' . $tone : '' }}">
                            <span class="dash-figure-value">{{ number_format($value) }}</span>
                            <span class="dash-figure-label">{{ $figure['label'] }}</span>
                        </a>
                    @else
                        <span class="dash-figure dash-figure--static {{ $tone ? 'dash-figure--' . $tone : '' }}">
                            <span class="dash-figure-value">{{ number_format($value) }}</span>
                            <span class="dash-figure-label">{{ $figure['label'] }}</span>
                        </span>
                    @endif
                </li>
            @endforeach
        </ul>
    @endif

    @if($total > 0)
        <div class="dash-statusbar" role="img" aria-label="{{ $total }} tasks: {{ $barLabel }}">
            @foreach($segments as $status => $count)
                <span class="dash-seg dash-seg--{{ \Illuminate\Support\Str::slug($status) }}"
                      style="flex-grow: {{ $count }}"></span>
            @endforeach
        </div>

        <ul class="dash-legend">
            @foreach($segments as $status => $count)
                <li>
                    <a href="{{ \App\Services\DashboardMetrics::taskListUrl($filters + ['status' => $status]) }}" class="dash-legend-item">
                        <span class="dash-legend-swatch dash-seg--{{ \Illuminate\Support\Str::slug($status) }}" aria-hidden="true"></span>
                        <span class="dash-legend-label">{{ $status }}</span>
                        <span class="dash-legend-count">{{ number_format($count) }}</span>
                    </a>
                </li>
            @endforeach
        </ul>
    @else
        <p class="dash-muted">No tasks recorded for this scope yet. Tasks appear here once they are created under a PAP activity.</p>
    @endif
</section>
