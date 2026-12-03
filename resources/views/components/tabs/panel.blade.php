{{--
    <x-tabs.panel name="budget" title="Budget">...</x-tabs.panel>

    One section of <x-tabs>. Its heading names the section when the panels
    are shown one under the other (no JavaScript, print); with tabs it is
    kept for screen readers only, the tab shows the name.

    Props:
      name   string  the tab key it belongs to (required)
      title  string  section heading (required)
      level  int     heading level, 2 or 3 (default 2)
      print  bool    also printed when another tab is open (summary info)
--}}
@props([
    'name',
    'title',
    'level' => 2,
    'print' => false,
])

@php
    $level = min(3, max(2, (int) $level));
@endphp

<section id="tab-{{ $name }}"
         data-tab-panel="{{ $name }}"
         aria-labelledby="tab-{{ $name }}-title"
         @if($print) data-tab-print @endif
         {{ $attributes->class(['x-tabs__panel']) }}>
    <h{{ $level }} class="x-tabs__panel-title" id="tab-{{ $name }}-title">{{ $title }}</h{{ $level }}>
    {{ $slot }}
</section>
