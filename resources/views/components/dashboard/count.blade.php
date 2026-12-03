@props([
    'value' => 0,
    'href' => null,
    'label' => null,
])

{{--
    <x-dashboard.count :value="$row['overdue']" :href="..." label="overdue tasks for Jamal Usman" />

    A count in a table cell. Non-zero counts with an href link to the
    filtered list (link contract); zero, or no href, renders plain text so
    a link never promises an empty list. "label" is read out instead of the
    bare number ("3 overdue tasks for Jamal Usman").
--}}
@php $count = (int) $value; @endphp
@if($count > 0 && filled($href))
<a href="{{ $href }}" {{ $attributes->class(['dash-count']) }}>{{ number_format($count) }}@if(filled($label))<span class="visually-hidden"> {{ $label }}</span>@endif</a>
@else
<span {{ $attributes->class(['dash-count', 'dash-count--zero' => $count === 0]) }}>{{ number_format($count) }}</span>
@endif
