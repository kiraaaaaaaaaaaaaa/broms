{{--
    <x-tabs name="pap" label="PAP sections" :tabs="[
        'info' => 'PAP information',
        'activities' => ['label' => 'Activities', 'count' => 12],
        'budget' => $canSeeBudget ? 'Budget' : null,   (null = tab left out)
    ]">
        <x-tabs.panel name="info" title="PAP information" print>...</x-tabs.panel>
        <x-tabs.panel name="activities" title="Activities">...</x-tabs.panel>
    </x-tabs>

    Sections of a detail page (PAP, activity, task) as tabs.

    - Without JavaScript the tab strip is a list of links and every panel
      is shown, one under the other (links jump to the section).
    - With JavaScript (public/js/tabs.js, loaded once by the first
      <x-tabs> on the page) it is an ARIA tablist: Left/Right arrow keys,
      Home and End move between tabs, only the chosen panel is shown.
    - Deep links: ?tab=budget, #budget (a tab name) or #line-5 (any
      element inside a panel) open that tab. The choice is kept in the URL
      (?tab=) and, per account and record type ("name"), in localStorage,
      so the next PAP opens on the tab used last.
    - The strip scrolls sideways on phones. When printing, the strip is
      hidden and the active panel plus panels marked "print" are shown.

    Props:
      name    string  record type, used for the remembered tab (required)
      label   string  accessible name of the tab strip
      tabs    array   key => label, or key => ['label' => .., 'count' => int|null];
                      null/false entries are left out. Keys: a-z, 0-9, "-".
      active  string|null  tab to open regardless of the URL or the
                      remembered tab (e.g. the tab with a validation error)

    Panel ids are "tab-{key}"; tab ids "tab-{key}-tab". One <x-tabs> per page.
--}}
@props([
    'name',
    'label' => 'Page sections',
    'tabs' => [],
    'active' => null,
])

@php
    $items = collect($tabs)
        ->filter()
        ->mapWithKeys(fn ($tab, $key) => [
            (string) $key => is_array($tab)
                ? ['label' => (string) ($tab['label'] ?? $key), 'count' => $tab['count'] ?? null]
                : ['label' => (string) $tab, 'count' => null],
        ]);

    $keys = $items->keys()->all();
    $requested = request()->query('tab');
    $explicit = false;

    if (is_string($active) && in_array($active, $keys, true)) {
        $current = $active;
        $explicit = true;
    } elseif (is_string($requested) && in_array($requested, $keys, true)) {
        $current = $requested;
        $explicit = true;
    } else {
        $current = $keys[0] ?? null;
    }
@endphp

@once
{{-- Not deferred: each <x-tabs> sets itself up as soon as it is parsed,
     so the page does not show every panel first and then jump. --}}
<script src="{{ asset('js/tabs.js') }}?v={{ @filemtime(public_path('js/tabs.js')) }}"></script>
@endonce

<div {{ $attributes->class(['x-tabs']) }}
     data-tabs="{{ $name }}"
     data-tabs-active="{{ $current }}"
     @if($explicit) data-tabs-explicit @endif>
    <nav class="x-tabs__nav" aria-label="{{ $label }}">
        <ul class="x-tabs__list">
            @foreach($items as $key => $item)
                <li class="x-tabs__item">
                    <a href="{{ request()->fullUrlWithQuery(['tab' => $key]) }}#tab-{{ $key }}"
                       id="tab-{{ $key }}-tab"
                       data-tab="{{ $key }}"
                       @class(['x-tabs__tab', 'is-active' => $key === $current])
                       @if($key === $current) aria-current="true" @endif>
                        <span class="x-tabs__label">{{ $item['label'] }}</span>
                        @if($item['count'] !== null)
                            <span class="x-tabs__count"><span class="visually-hidden">(</span>{{ $item['count'] }}<span class="visually-hidden">)</span></span>
                        @endif
                    </a>
                </li>
            @endforeach
        </ul>
    </nav>

    <div class="x-tabs__panels">
        {{ $slot }}
    </div>

    <script>window.BroTabs && window.BroTabs.init(document.currentScript.parentNode);</script>
</div>
