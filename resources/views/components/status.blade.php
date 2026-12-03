{{--
    <x-status :status="$task->status?->name" />
    <x-status kind="state" :status="$fiscalYear->is_active" />      Active / Inactive
    <x-status kind="state" status="Draft" />

    One pill for every status in BROMS, so the same word always gets the
    same colour. Unknown values render in the neutral tone.

    kind="workflow" (default): the 7 task statuses, reviewer statuses and
    external routing statuses. Null renders "Pending".

    kind="state": record states in the configuration modules:
      Active    success          Inactive  neutral, hollow dot
      Open      progress         Locked    hold
      Draft     review           Closed    neutral
      Archived  neutral, hollow dot
    A boolean (is_active) renders Active / Inactive. Null renders Inactive.

    Props:
      status  string|bool|null  the status text (or is_active for kind="state")
      label   string|null  display text when it should differ from status
      kind    string  "workflow" (default) or "state"
--}}
@props([
    'status' => null,
    'label' => null,
    'kind' => 'workflow',
])

@php
    $isState = $kind === 'state';

    if ($isState && (is_bool($status) || is_int($status) || $status === null || in_array($status, ['0', '1'], true))) {
        $text = (bool) $status ? 'Active' : 'Inactive';
    } else {
        $text = trim((string) ($status ?? '')) ?: 'Pending';
    }

    $workflowTones = [
        // Done
        'completed' => 'success',
        'approved' => 'success',
        'released' => 'success',

        // Moving
        'in progress' => 'progress',
        'received' => 'progress',
        'dispatched' => 'progress',
        'acted' => 'progress',

        // Waiting on a reviewer / in transit
        'for review' => 'review',
        'submitted' => 'review',
        'routed' => 'review',

        // Document closed out
        'filed' => 'success',

        // Sent back / late
        'for revision' => 'danger',
        'returned' => 'danger',
        'overdue' => 'danger',

        // Paused
        'on hold' => 'hold',

        // Not started / not counted
        'pending' => 'neutral',
        'not applicable' => 'neutral',
        'cancelled' => 'cancelled',
    ];

    $stateTones = [
        'active' => 'success',
        'inactive' => 'cancelled',
        'open' => 'progress',
        'locked' => 'hold',
        'draft' => 'review',
        'closed' => 'neutral',
        'archived' => 'cancelled',
    ];

    $tones = $isState ? $stateTones : $workflowTones;
    $tone = $tones[strtolower($text)] ?? 'neutral';
@endphp

<span {{ $attributes->merge([
    'class' => 'x-status x-status--' . $tone . ($isState ? ' x-status--state' : ''),
    'data-status' => $text,
]) }}>{{ $label ?? $text }}</span>
