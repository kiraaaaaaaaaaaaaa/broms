{{--
    <x-empty title="Nothing overdue" body="No active task is past its due date." />

    <x-empty title="No budget lines yet"
             body="Add the allotment by object code to track ORS and DV against it."
             :action="['label' => 'Add budget line', 'href' => route('paps.show', $pap)]" />

    Empty state for a panel, list or table. Say what is empty and, when
    there is one, the next step. No illustrations.

    Props:
      title    string  what is empty, in a few words (required)
      body     string|null  why, or what fills it
      action   array|null   ['label' => .., 'href' => ..] for a single link;
                            or pass <x-slot:action> for a button or form
      icon     string|null  icon concept from config/icons.php (e.g. "empty",
                            "documents") or a Font Awesome solid name
      compact  bool    tighter padding, for table cells and short queues

    Inside a table: <tr><td colspan="5"><x-empty compact title=".." /></td></tr>
--}}
@props([
    'title',
    'body' => null,
    'action' => null,
    'icon' => null,
    'compact' => false,
])

@php
    $actionIsSlot = $action instanceof \Illuminate\Contracts\Support\Htmlable;
    $actionLink = is_array($action) && !empty($action['href']) && !empty($action['label']) ? $action : null;
@endphp

<div {{ $attributes->class(['x-empty', 'x-empty--compact' => $compact]) }}>
    @if($icon)
        <x-icon :concept="$icon" class="x-empty__icon" />
    @endif
    <p class="x-empty__title">{{ $title }}</p>
    @if($body)
        <p class="x-empty__body">{{ $body }}</p>
    @endif
    @if($actionIsSlot && trim((string) $action) !== '')
        <div class="x-empty__action">{{ $action }}</div>
    @elseif($actionLink)
        <a href="{{ $actionLink['href'] }}" class="x-empty__action x-empty__link">{{ $actionLink['label'] }}</a>
    @endif
</div>
