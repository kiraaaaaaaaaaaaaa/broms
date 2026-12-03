{{-- Progress bar with its number. $value: float|null (0-100), $label: accessible name. --}}
@php
    $pctValue = $value === null ? null : max(0, min(100, (float) $value));
    $tone = $tone ?? ($pctValue === null ? 'none' : ($pctValue >= 100 ? 'done' : 'part'));
@endphp
<div class="rpt-bar rpt-bar--{{ $tone }}">
    <span class="rpt-bar__num">{{ \App\Services\ReportService::pct($value === null ? null : (float) $value) }}</span>
    <span class="rpt-bar__track"
          role="progressbar"
          aria-label="{{ $label }}"
          aria-valuemin="0"
          aria-valuemax="100"
          @if($pctValue !== null) aria-valuenow="{{ round($pctValue, 1) }}" @else aria-valuetext="No data" @endif>
        <span class="rpt-bar__fill" style="width: {{ $pctValue ?? 0 }}%"></span>
    </span>
</div>
