{{--
    <x-priority :value="$task->priority" />

    Task priority. Only the levels that need attention stand out:
      Low, Normal  muted text
      High         warning-coloured text with an up arrow
      Urgent       danger outline chip
    Blank renders "—". Unknown values render as muted text.

    Props:
      value  string|null  Low | Normal | High | Urgent (any case)
--}}
@props([
    'value' => null,
])

@php
    $text = trim((string) ($value ?? ''));
    $key = strtolower($text);
    $known = in_array($key, ['low', 'normal', 'high', 'urgent'], true);
    $level = $known ? $key : ($text === '' ? 'blank' : 'normal');
    $display = $text === '' ? '—' : ($known ? ucfirst($key) : $text);
@endphp

<span {{ $attributes->class(['x-priority', 'x-priority--' . $level]) }} data-priority="{{ $level }}">@if($level === 'high')<x-icon concept="up" />@endif{{ $display }}</span>
