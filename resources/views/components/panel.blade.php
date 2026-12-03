{{--
    <x-panel title="Linked documents" description="Documents routed with this task.">
        <x-slot:actions>
            <a href="..." class="btn btn--secondary btn--sm"><x-icon concept="link" /> Link document</a>
        </x-slot:actions>

        ...content...
    </x-panel>

    A titled section of a page. The heading is an <h3> by default (pass
    :level="2" for top-level sections), under the page's <h1>
    (<x-page-header>). The section is labelled by its
    title, so screen-reader users can jump to it.

    Props:
      title        string|null  panel heading; leave out for a plain panel
      description  string|null  one line under the title
      level        int     heading level, 2 to 4 (default 3)
      variant      string|null  "action" (needs the viewer's action: gold
                            rule on the left) or "muted" (secondary info)
      id           string|null  id for the section (for #anchor links);
                            the heading id is "{id}-title"

    Slots:
      default  body
      actions  buttons or links beside the title
      footer   bottom row, e.g. a "View all" link
--}}
@props([
    'title' => null,
    'description' => null,
    'level' => 3,
    'variant' => null,
    'id' => null,
])

@php
    $level = min(4, max(2, (int) $level));
    $sectionId = $id ?: (filled($title) ? 'panel-' . \Illuminate\Support\Str::slug($title) . '-' . \Illuminate\Support\Str::lower(\Illuminate\Support\Str::random(4)) : null);
    $titleId = $sectionId ? $sectionId . '-title' : null;
@endphp

<section @if($id) id="{{ $id }}" @endif
         {{ $attributes->class(['panel', 'panel--' . $variant => in_array($variant, ['action', 'muted'], true)]) }}
         @if(filled($title)) aria-labelledby="{{ $titleId }}" @endif>
    @if(filled($title) || isset($actions))
        <header class="panel__head">
            @if(filled($title))
                <div class="panel__heading">
                    <h{{ $level }} class="panel__title" id="{{ $titleId }}">{{ $title }}</h{{ $level }}>
                    @if(filled($description))
                        <p class="panel__description">{{ $description }}</p>
                    @endif
                </div>
            @endif
            @isset($actions)
                <div class="panel__actions">{{ $actions }}</div>
            @endisset
        </header>
    @endif

    {{ $slot }}

    @isset($footer)
        <footer class="panel__footer">{{ $footer }}</footer>
    @endisset
</section>
