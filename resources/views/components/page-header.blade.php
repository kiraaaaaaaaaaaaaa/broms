{{--
    <x-page-header
        title="I-2026-11-0003"
        description="Letter from BIR RR 19 on the Cotabato tax mapping schedule"
        :breadcrumbs="[
            ['Incoming logbook', route('documents.index', ['classification' => 'Incoming'])],
            ['I-2026-11-0003'],
        ]">
        <x-slot:actions>
            <a href="..." class="btn btn--primary"><x-icon concept="print" /> Print routing slip</a>
        </x-slot:actions>
        <x-slot:meta>
            <x-status :status="$document->status()" />
        </x-slot:meta>
    </x-page-header>

    The page's header: breadcrumbs, title, description, meta and actions
    on the right. Its title is the page's one <h1> (the topbar only shows a
    small module label, layouts/app). Pages without an <x-page-header> get
    a fallback header from the layout (from @section('page-title')), so
    every page has exactly one <h1>. Use it for the record or list the page
    is about. Pass :level="2" only for a second, nested header.

    Props:
      title        string  required
      description  string|null
      breadcrumbs  array   any of these shapes, in order from the top:
                             [['PAPs', '/paps'], ['PAP-T-001']]                 [label, href]
                             [['label' => 'PAPs', 'href' => '/paps'], ...]
                             ['PAPs' => '/paps', 'PAP-T-001' => null]
                           Crumbs with an href are links; the last crumb is
                           the current page (aria-current="page", not a link).
      level        int     heading level, 1 to 4 (default 1)

    Slots:
      actions  buttons or links, right-aligned (wraps below on phones)
      meta     facts under the description: status pill, dates,
               <ul class="page-meta"> counts (replaces summary tiles)
      default  same place as meta (kept for older pages)
--}}
@props([
    'title',
    'description' => null,
    'breadcrumbs' => [],
    'level' => 1,
])

@php
    $level = min(4, max(1, (int) $level));

    // Tell layouts/app this page has its own <h1>, so it renders no
    // fallback header (the content section renders before the layout).
    if ($level === 1) {
        request()->attributes->set('bro360.page_header', true);
    }

    $crumbs = collect($breadcrumbs)->map(function ($crumb, $key) {
        if (is_array($crumb)) {
            // [label, href] or ['label' => .., 'href' => ..]
            if (array_key_exists('label', $crumb)) {
                return ['label' => (string) $crumb['label'], 'href' => $crumb['href'] ?? null];
            }

            $crumb = array_values($crumb);

            return ['label' => (string) ($crumb[0] ?? ''), 'href' => $crumb[1] ?? null];
        }

        // ['Label' => href] or ['Label', ...]
        return is_string($key)
            ? ['label' => $key, 'href' => $crumb]
            : ['label' => (string) $crumb, 'href' => null];
    })->filter(fn ($crumb) => $crumb['label'] !== '')->values();

    $lastIndex = $crumbs->count() - 1;
    $hasMeta = isset($meta) && $meta->isNotEmpty();
@endphp

<header {{ $attributes->class(['x-page-header']) }}>
    @if($crumbs->isNotEmpty())
        <nav class="x-page-header__crumbs" aria-label="Breadcrumb">
            <ol>
                @foreach($crumbs as $i => $crumb)
                    <li>
                        @if($crumb['href'] && $i !== $lastIndex)
                            <a href="{{ $crumb['href'] }}">{{ $crumb['label'] }}</a>
                        @else
                            <span{!! $i === $lastIndex ? ' aria-current="page"' : '' !!}>{{ $crumb['label'] }}</span>
                        @endif
                    </li>
                @endforeach
            </ol>
        </nav>
    @endif

    <div class="x-page-header__row">
        <div class="x-page-header__text">
            <h{{ $level }} class="x-page-header__title">{{ $title }}</h{{ $level }}>

            @if($description)
                <p class="x-page-header__description">{{ $description }}</p>
            @endif

            @if($hasMeta || $slot->isNotEmpty())
                <div class="x-page-header__meta">@if($hasMeta){{ $meta }}@endif{{ $slot }}</div>
            @endif
        </div>

        @isset($actions)
            <div class="x-page-header__actions">{{ $actions }}</div>
        @endisset
    </div>
</header>
