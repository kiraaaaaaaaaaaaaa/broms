{{--
    <x-money :amount="$line->allocated_amount" />

    Peso amount in the accounting format used on BRO budget reports:
    ₱1,250,000.00, negatives in parentheses (₱45,000.00), tabular figures
    so columns line up. Null or a non-numeric value renders the blank mark.

    Props:
      amount    int|float|string|null  the value (decimal casts arrive as strings)
      decimals  int     digits after the point (default 2)
      symbol    bool    show the ₱ sign (default true; turn off inside a
                        column whose header already says "₱")
      blank     string  what to show when there is no amount (default "—")
--}}
@props([
    'amount' => null,
    'decimals' => 2,
    'symbol' => true,
    'blank' => '—',
])

@php
    $hasValue = $amount !== null && $amount !== '' && is_numeric($amount);
    $value = $hasValue ? (float) $amount : null;
    $decimals = max(0, (int) $decimals);
    // Round first so -0.004 does not print as "(₱0.00)".
    $rounded = $hasValue ? round($value, $decimals) : null;
    $negative = $hasValue && $rounded < 0;
    $digits = $hasValue ? number_format(abs($rounded), $decimals) : null;
    $text = $hasValue ? (($symbol ? '₱' : '') . $digits) : null;
@endphp

@if($hasValue)
<span {{ $attributes->class(['x-money', 'x-money--negative' => $negative, 'x-money--zero' => $rounded == 0]) }} data-amount="{{ number_format($rounded, $decimals, '.', '') }}">@if($negative)<span class="visually-hidden">negative </span><span aria-hidden="true">(</span>{{ $text }}<span aria-hidden="true">)</span>@else{{ $text }}@endif</span>
@else
<span {{ $attributes->class(['x-money', 'x-money--blank']) }}>{{ $blank }}</span>
@endif
