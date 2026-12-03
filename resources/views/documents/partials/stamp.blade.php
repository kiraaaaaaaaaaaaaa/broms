{{--
    A Received / Acted / Released stamp: label, date, time and initials.
    @include('documents.partials.stamp', ['label' => 'Received', 'at' => $hop->received_at, 'by' => $hop->receivedBy, 'actingBy' => $hop->receivedActingBy, 'tone' => 'received'])
    actingBy (optional): the administrator who did it while acting as $by.
--}}
@php
    $initials = \App\Models\DocumentRouting::initials($by ?? null);
    $actingBy = $actingBy ?? null;
    $byName = $by?->name ?? 'Unknown';
    $whoLabel = $actingBy ? $actingBy->name . ' (acting as ' . $byName . ')' : $byName;
@endphp
<div class="doc-stamp doc-stamp--{{ $tone ?? 'received' }}">
    <span class="doc-stamp-label">{{ $label }}</span>
    <time class="doc-stamp-date" datetime="{{ $at->toIso8601String() }}">{{ mb_strtoupper($at->display()) }}</time>
    <span class="doc-stamp-time">{{ $at->format('g:i A') }}</span>
    <span class="doc-stamp-initials" title="{{ $whoLabel }}">
        <span aria-hidden="true">{{ $initials }}</span>
        <span class="visually-hidden">by {{ $actingBy ? $whoLabel : ($by?->name ?? 'unknown') }}</span>
    </span>
    @if($actingBy)
    <span class="doc-stamp-acting" aria-hidden="true">{{ $actingBy->name }} <span class="acting-by__note">(acting as {{ $byName }})</span></span>
    @endif
</div>
