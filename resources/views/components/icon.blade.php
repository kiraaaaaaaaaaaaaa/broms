{{--
    <x-icon concept="edit" />                 meaning from config/icons.php (preferred)
    <x-icon name="pen" />                     a Font Awesome solid name, no "fa-"
    <x-icon concept="delete" label="Delete PAP-T-001" />   icon-only control

    The one icon set: Font Awesome 6 Free, solid, self-hosted. Always renders
    <i class="fa-solid fa-{name} fa-fw" aria-hidden="true">. The icon itself
    is never announced; when it is the only content of a link or button,
    pass `label` and a visually-hidden text is rendered next to it (or put
    aria-label on the button and leave label out).

    Props:
      concept  string|null  key in config/icons.php (modules, actions,
                            records, feedback). Unknown concepts fall back
                            to being read as a Font Awesome name.
      name     string|null  Font Awesome solid name; used when no concept
      label    string|null  screen-reader text for an icon-only control
      fw       bool         fixed width (default true), so icons in lists
                            and menus line up
--}}
@props([
    'concept' => null,
    'name' => null,
    'label' => null,
    'fw' => true,
])

@php
    $iconName = $concept !== null
        ? (collect(config('icons', []))->collapse()->get($concept) ?? $concept)
        : $name;
    $iconName = preg_replace('/[^a-z0-9-]/', '', strtolower((string) $iconName));
    $iconName = preg_replace('/^fa-/', '', $iconName) ?: 'circle';
@endphp
<i {{ $attributes->class(['fa-solid', 'fa-' . $iconName, 'fa-fw' => $fw]) }} aria-hidden="true"></i>@if(filled($label))<span class="visually-hidden">{{ $label }}</span>@endif
