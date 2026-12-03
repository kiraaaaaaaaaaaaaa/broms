{{--
    <button type="button" class="btn btn--primary" data-modal-open="add-fund-source">
        <x-icon concept="add" /> Add fund source
    </button>

    <x-modal id="add-fund-source" title="Add fund source" :open="$errors->any()">
        <form method="POST" action="{{ route('fund-sources.store') }}" id="add-fund-source-form">
            @csrf
            ...fields with @error and old()...
        </form>
        <x-slot:footer>
            <button type="button" class="btn btn--secondary" data-modal-close>Cancel</button>
            <button type="submit" class="btn btn--primary" form="add-fund-source-form">Save fund source</button>
        </x-slot:footer>
    </x-modal>

    Native <dialog> opened with showModal(): focus is trapped, Escape
    closes it, the page behind is inert. Any element with
    data-modal-open="{id}" opens it; any element with data-modal-close
    inside it closes it. Focus returns to the opener on close. The first
    invalid field (aria-invalid="true"), else an [autofocus] field, else
    the first field gets focus on open.

    Props:
      id           string  required, unique on the page
      title        string  required; labels the dialog
      description  string|null  one line under the title
      size         string  sm | md (default) | lg
      open         bool    open on page load (e.g. after a validation error)

    Slots:
      default  body content (usually a form)
      footer   action buttons, right-aligned; a submit button outside the
               form needs form="{form id}"
--}}
@props([
    'id',
    'title',
    'description' => null,
    'size' => 'md',
    'open' => false,
])

@php
    $titleId = $id . '-title';
    $descriptionId = $id . '-description';
@endphp

<dialog id="{{ $id }}"
        {{ $attributes->class(['x-modal', 'x-modal--' . $size]) }}
        aria-labelledby="{{ $titleId }}"
        @if(filled($description)) aria-describedby="{{ $descriptionId }}" @endif
        @if($open) data-open-on-load @endif>
    <div class="x-modal__header">
        <div>
            <h2 class="x-modal__title" id="{{ $titleId }}">{{ $title }}</h2>
            @if(filled($description))
                <p class="x-modal__description" id="{{ $descriptionId }}">{{ $description }}</p>
            @endif
        </div>
        <button type="button" class="x-modal__close" data-modal-close aria-label="Close {{ \Illuminate\Support\Str::lcfirst($title) }}"><x-icon concept="close" /></button>
    </div>

    <div class="x-modal__body">
        {{ $slot }}
    </div>

    @isset($footer)
        <div class="x-modal__footer">{{ $footer }}</div>
    @endisset
</dialog>

@once
<script>
// Modal component: [data-modal-open="id"] opens, [data-modal-close] closes,
// focus goes back to the opener.
(function () {
    if (window.__broModalBound) return;
    window.__broModalBound = true;

    var openers = new WeakMap();

    function firstField(dialog) {
        return dialog.querySelector('[aria-invalid="true"]') ||
            dialog.querySelector('[autofocus]') ||
            dialog.querySelector('.x-modal__body :is(input:not([type="hidden"]):not([disabled]), select:not([disabled]), textarea:not([disabled]))');
    }

    function open(dialog, opener) {
        if (!dialog || dialog.open) return;
        openers.set(dialog, opener || document.activeElement);
        if (typeof dialog.showModal === 'function') {
            dialog.showModal();
        } else {
            dialog.setAttribute('open', '');
        }
        document.body.classList.add('x-modal-open');
        var field = firstField(dialog);
        // A searchable dropdown hides its <select>; focus its typing box.
        if (field && field.tomselect) {
            field.tomselect.focus();
        } else if (field) {
            field.focus();
        }
    }

    function close(dialog) {
        if (!dialog) return;
        if (typeof dialog.close === 'function') {
            dialog.close();
        } else {
            dialog.removeAttribute('open');
            dialog.dispatchEvent(new Event('close'));
        }
    }

    document.addEventListener('click', function (event) {
        var opener = event.target.closest('[data-modal-open]');
        if (opener) {
            event.preventDefault();
            open(document.getElementById(opener.getAttribute('data-modal-open')), opener);
            return;
        }

        var closer = event.target.closest('dialog.x-modal [data-modal-close]');
        if (closer) {
            event.preventDefault();
            close(closer.closest('dialog'));
        }
    });

    // "close" does not bubble; listen in the capture phase.
    document.addEventListener('close', function (event) {
        var dialog = event.target;
        if (!dialog.classList || !dialog.classList.contains('x-modal')) return;
        if (!document.querySelector('dialog.x-modal[open]')) {
            document.body.classList.remove('x-modal-open');
        }
        var opener = openers.get(dialog);
        if (opener && document.contains(opener) && typeof opener.focus === 'function') {
            opener.focus();
        }
    }, true);

    function openOnLoad() {
        var dialog = document.querySelector('dialog.x-modal[data-open-on-load]');
        if (dialog) {
            open(dialog, document.querySelector('[data-modal-open="' + dialog.id + '"]'));
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', openOnLoad);
    } else {
        openOnLoad();
    }
})();
</script>
@endonce
