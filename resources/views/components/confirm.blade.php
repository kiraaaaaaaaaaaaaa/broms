{{--
    <x-confirm :action="route('tasks.destroy', $task)" method="DELETE"
               label="Delete"
               confirm-label="Confirm: delete {{ $task->controlNumber() }}"
               description="The task leaves every list. An administrator can restore it." />

    A one-button form for destructive or hard-to-undo actions. Pressing the
    button opens a confirmation dialog (public/js/dialog.js, declarative
    data-confirm): a title, the description, Cancel and a coloured confirm
    button. Without JavaScript the button submits directly, so use it only
    where the server action is itself safe to reach (it is
    permission-checked and, where possible, reversible).

    Props:
      action        string  form action URL (required)
      method        string  POST, PATCH, PUT or DELETE (default POST)
      label         string  button text (required); also the dialog's
                            confirm button text
      confirmLabel  string  dialog title (default "{label}?"); a leading
                            "Confirm: " is turned into a question, so
                            "Confirm: delete TSK-2026-0005" reads
                            "Delete TSK-2026-0005?"
      description   string|null  what will happen, in plain words
      icon          string|null  icon concept for the button (e.g. "delete")
      size          string  "sm" (default, for rows) or "md"
      tone          string  "danger" (default) or "secondary" for actions
                            that are not destructive but still need a check
                            (the dialog then uses the warning tone)
      typeToConfirm string|null  a word the person must type first (e.g.
                            "RESET"), for very destructive actions

    Slot: extra hidden inputs to send with the form.
--}}
@props([
    'action',
    'method' => 'POST',
    'label',
    'confirmLabel' => null,
    'description' => null,
    'icon' => null,
    'size' => 'sm',
    'tone' => 'danger',
    'typeToConfirm' => null,
])

@php
    $verb = strtoupper((string) $method);
    $formMethod = $verb === 'GET' ? 'GET' : 'POST';

    $title = filled($confirmLabel)
        ? trim((string) $confirmLabel)
        : \Illuminate\Support\Str::ucfirst(trim((string) $label));
    if (\Illuminate\Support\Str::startsWith($title, 'Confirm: ')) {
        $title = \Illuminate\Support\Str::ucfirst(trim(\Illuminate\Support\Str::after($title, 'Confirm: ')));
    }
    if (! preg_match('/[?.!]$/', $title)) {
        $title .= '?';
    }

    $dialogTone = $tone === 'secondary' ? 'warning' : 'danger';
@endphp

<form method="{{ $formMethod }}" action="{{ $action }}"
      {{ $attributes->class(['x-confirm']) }}
      data-x-confirm
      data-confirm
      data-confirm-title="{{ $title }}"
      @if(filled($description)) data-confirm-text="{{ $description }}" @endif
      data-confirm-tone="{{ $dialogTone }}"
      data-confirm-button="{{ \Illuminate\Support\Str::ucfirst(trim((string) $label)) }}"
      @if(filled($typeToConfirm)) data-confirm-type="{{ $typeToConfirm }}" @endif>
    @if($formMethod === 'POST')
        @csrf
    @endif
    @if(!in_array($verb, ['GET', 'POST'], true))
        @method($verb)
    @endif
    {{ $slot }}

    <button type="submit"
            class="btn btn--{{ $tone === 'secondary' ? 'secondary' : 'danger' }} {{ $size === 'md' ? '' : 'btn--sm' }} x-confirm__submit">@if($icon)<x-icon :concept="$icon" />@endif<span class="x-confirm__label">{{ $label }}</span></button>
</form>
