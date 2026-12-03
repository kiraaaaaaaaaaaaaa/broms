{{--
    <x-control-no :value="$document->controlNumber()" :href="route('documents.show', $document)" />

    A control number (I-2026-11-0003), ORS/DV reference or PAP code in
    monospace, with a copy button. Staff copy these into logbooks, emails
    and the routing slip, so the button copies the exact text.

    Props:
      value  string|null  the number; blank renders "—"
      href   string|null  makes the number a link
      label  string       what the number is, read out by the copy button
                          ("Copy control number I-2026-11-0003")
      copy   bool         show the copy button (default true). Set it to false
                          when the number sits inside another link or button:
                          a button inside a link is invalid HTML.

    Copy works on plain http (office LAN) too: it falls back to a hidden
    textarea when navigator.clipboard is not available.
--}}
@props([
    'value' => null,
    'href' => null,
    'label' => 'control number',
    'copy' => true,
])

@php
    $text = trim((string) ($value ?? ''));
@endphp

@if($text === '')
<span {{ $attributes->class(['x-control-no', 'x-control-no--blank']) }}>—</span>
@else
<span {{ $attributes->class(['x-control-no']) }}>@if($href)<a href="{{ $href }}" class="x-control-no__value">{{ $text }}</a>@else<span class="x-control-no__value">{{ $text }}</span>@endif @if($copy)<button type="button" class="x-control-no__copy" data-copy-value="{{ $text }}" aria-label="Copy {{ $label }} {{ $text }}" title="Copy {{ $label }}"><x-icon concept="copy" /></button>@endif</span>

@if($copy)
@once
<script>
(function () {
    if (window.__broCopyBound) return;
    window.__broCopyBound = true;

    function liveRegion() {
        var el = document.getElementById('x-copy-status');
        if (!el) {
            el = document.createElement('div');
            el.id = 'x-copy-status';
            el.className = 'visually-hidden';
            el.setAttribute('role', 'status');
            el.setAttribute('aria-live', 'polite');
            document.body.appendChild(el);
        }
        return el;
    }

    // Create the live region up front: a region added and filled in the
    // same tick is often not announced.
    if (document.body) {
        liveRegion();
    } else {
        document.addEventListener('DOMContentLoaded', liveRegion);
    }

    // Clear, then set on the next tick, so a repeat of the same message is
    // announced again.
    function announce(message) {
        var status = liveRegion();
        status.textContent = '';
        setTimeout(function () { status.textContent = message; }, 50);
    }

    function fallbackCopy(text) {
        var prev = document.activeElement;
        var area = document.createElement('textarea');
        area.value = text;
        area.setAttribute('readonly', '');
        area.style.position = 'fixed';
        area.style.opacity = '0';
        document.body.appendChild(area);
        area.select();
        var ok = false;
        try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
        document.body.removeChild(area);
        // select() moved focus to the textarea; give it back to the button.
        if (prev && prev.focus) prev.focus();
        return ok ? Promise.resolve() : Promise.reject();
    }

    function copyText(text) {
        if (navigator.clipboard && window.isSecureContext) {
            return navigator.clipboard.writeText(text).catch(function () { return fallbackCopy(text); });
        }
        return fallbackCopy(text);
    }

    document.addEventListener('click', function (event) {
        var button = event.target.closest('.x-control-no__copy');
        if (!button) return;

        var text = button.getAttribute('data-copy-value') || '';
        if (!button.hasAttribute('data-title')) button.setAttribute('data-title', button.getAttribute('title') || 'Copy');

        copyText(text).then(function () {
            button.classList.remove('is-failed');
            button.classList.add('is-copied');
            button.setAttribute('title', 'Copied');
            announce('Copied ' + text);
        }, function () {
            button.classList.remove('is-copied');
            button.classList.add('is-failed');
            button.setAttribute('title', 'Copy failed. Select the number and press Ctrl+C');
            announce('Could not copy. Select the number and press Ctrl+C.');
        }).then(function () {
            clearTimeout(button.__copyTimer);
            button.__copyTimer = setTimeout(function () {
                button.classList.remove('is-copied', 'is-failed');
                button.setAttribute('title', button.getAttribute('data-title'));
            }, 1600);
        });
    });
})();
</script>
@endonce
@endif
@endif
