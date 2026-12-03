{{--
    One form field inside an admin dialog form (docs/DESIGN-SYSTEM.md, Forms).
    Shared by the admin and configuration modules.

    @include('organizational-management.partials.field', [
        'dialog'   => 'edit-fund-source',   // dialog/form key; also the id prefix
        'name'     => 'code',
        'label'    => 'Code',
        'value'    => $fundSource->code,    // value when this dialog was not the one submitted
        'type'     => 'text',               // text|email|number|date|password|textarea|select
        'required' => false,
        'help'     => 'Short unique code, e.g. GAAB.',
        'options'  => [id => label],        // select only
        'empty'    => 'No sector',          // select only: label of the blank option (null = none)
        'attrs'    => ['maxlength' => 60],
    ])

    The form must post a hidden _dialog field equal to `dialog`. Old input
    and validation errors are shown only in the dialog that was submitted,
    so an Add and an Edit dialog with the same field names never share an
    error. Password values are never echoed.
--}}
@php
    $type = $type ?? 'text';
    $required = $required ?? false;
    $help = $help ?? null;
    $attrs = $attrs ?? [];
    $options = $options ?? [];
    $empty = $empty ?? null;

    $fieldId = $dialog . '-field-' . \Illuminate\Support\Str::slug(str_replace(['[]', '_'], ['', '-'], $name));
    $isSubmitted = old('_dialog') === $dialog;
    $current = $isSubmitted ? old($name, $value ?? null) : ($value ?? null);
    if ($type === 'password') {
        $current = null;
    }
    $error = $isSubmitted ? $errors->first($name) : null;

    $helpId = $help ? $fieldId . '-help' : null;
    $errorId = $error ? $fieldId . '-error' : null;
    $describedBy = trim(($helpId ?? '') . ' ' . ($errorId ?? ''));

    $rows = $attrs['rows'] ?? 3;
    $extra = collect($attrs)->except('rows')->map(function ($v, $k) {
        if ($v === true) {
            return e($k);
        }
        if ($v === false || $v === null) {
            return '';
        }

        return e($k) . '="' . e($v) . '"';
    })->filter()->implode(' ');
@endphp
<div class="field">
    <label for="{{ $fieldId }}">{{ $label }}@if($required)<span class="req" aria-hidden="true">*</span>@endif</label>

    @if($type === 'textarea')
        <textarea id="{{ $fieldId }}" name="{{ $name }}" rows="{{ $rows }}"
                  @if($required) required @endif
                  @if($describedBy) aria-describedby="{{ $describedBy }}" @endif
                  @if($error) aria-invalid="true" @endif
                  {!! $extra !!}>{{ $current }}</textarea>
    @elseif($type === 'select')
        <select id="{{ $fieldId }}" name="{{ $name }}"
                @if($required) required @endif
                @if($describedBy) aria-describedby="{{ $describedBy }}" @endif
                @if($error) aria-invalid="true" @endif
                {!! $extra !!}>
            @if($empty !== null)
                <option value="">{{ $empty }}</option>
            @endif
            @foreach($options as $optionValue => $optionLabel)
                <option value="{{ $optionValue }}" @selected((string) $current === (string) $optionValue)>{{ $optionLabel }}</option>
            @endforeach
        </select>
    @else
        <input type="{{ $type }}" id="{{ $fieldId }}" name="{{ $name }}"
               @if($type !== 'password') value="{{ $current }}" @endif
               @if($required) required @endif
               @if($describedBy) aria-describedby="{{ $describedBy }}" @endif
               @if($error) aria-invalid="true" @endif
               {!! $extra !!}>
    @endif

    @if($help)
        <p class="field-help" id="{{ $helpId }}">{{ $help }}</p>
    @endif
    @if($error)
        <p class="field-error" id="{{ $errorId }}"><x-icon concept="error" /> {{ $error }}</p>
    @endif
</div>
