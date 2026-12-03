{{--
    <x-flash />

    Session feedback and the validation summary, in one place. The layout
    renders it once above the page content, so pages should not print
    session('success') themselves.

    Reads the session keys success, status, info, warning and error (a
    string, or an array of strings), plus the default error bag.
    success/status/info are announced politely (role="status");
    warning, error and validation problems interrupt (role="alert").
    Each message has a Dismiss button. public/js/dialog.js also shows each
    message (not the validation summary) as a toast in the corner
    (data-toast); the toast is hidden from screen readers, which read the
    message here.

    Props:
      summary   bool  show the validation summary (default true). Turn it
                      off on pages that show every error next to its field
                      and in a dialog.
      messages  array extra messages, ['warning' => 'Text', ...], for pages
                      that want to show feedback without the session
--}}
@props([
    'summary' => true,
    'messages' => [],
])

@php
    $tones = [
        'success' => ['tone' => 'success', 'role' => 'status', 'icon' => 'success'],
        'status' => ['tone' => 'success', 'role' => 'status', 'icon' => 'success'],
        'info' => ['tone' => 'info', 'role' => 'status', 'icon' => 'info'],
        'warning' => ['tone' => 'warning', 'role' => 'alert', 'icon' => 'warning'],
        'error' => ['tone' => 'error', 'role' => 'alert', 'icon' => 'error'],
    ];

    $items = [];
    foreach ($tones as $key => $meta) {
        $values = array_merge(
            (array) session($key, []),
            (array) ($messages[$key] ?? [])
        );

        foreach ($values as $text) {
            if (is_string($text) && trim($text) !== '') {
                $items[] = $meta + ['text' => $text];
            }
        }
    }

    $bag = $summary ? ($errors ?? $__env->shared('errors') ?? session('errors')) : null;
    $validation = $bag instanceof \Illuminate\Support\ViewErrorBag || $bag instanceof \Illuminate\Support\MessageBag
        ? array_values(array_unique($bag->all()))
        : [];
@endphp

@if(count($items) || count($validation))
<div {{ $attributes->class(['x-flash-stack']) }} data-x-flash>
    @foreach($items as $item)
        <div class="x-flash x-flash--{{ $item['tone'] }}" role="{{ $item['role'] }}" data-toast="{{ $item['tone'] }}">
            <x-icon :concept="$item['icon']" class="x-flash__icon" />
            <div class="x-flash__body">{{ $item['text'] }}</div>
            <button type="button" class="x-flash__dismiss" data-flash-dismiss aria-label="Dismiss message"><x-icon concept="dismiss" /></button>
        </div>
    @endforeach

    @if(count($validation))
        <div class="x-flash x-flash--error" role="alert">
            <x-icon concept="error" class="x-flash__icon" />
            <div class="x-flash__body">
                <p class="x-flash__title">{{ count($validation) === 1 ? 'Fix this problem and try again:' : 'Fix these ' . count($validation) . ' problems and try again:' }}</p>
                <ul class="x-flash__list">
                    @foreach($validation as $message)
                        <li>{{ $message }}</li>
                    @endforeach
                </ul>
            </div>
            <button type="button" class="x-flash__dismiss" data-flash-dismiss aria-label="Dismiss message"><x-icon concept="dismiss" /></button>
        </div>
    @endif
</div>

@once
<script>
(function () {
    if (window.__broFlashBound) return;
    window.__broFlashBound = true;

    // Live regions that are already in the page at load are not announced
    // by most screen readers. Empty each message and put the text back a
    // moment later, so the change inside role="status"/"alert" is read out
    // (WCAG 4.1.3). Sighted users see at most a 100 ms blink.
    function announceFlash() {
        Array.prototype.forEach.call(
            document.querySelectorAll('[data-x-flash] .x-flash__body:not([data-flash-announced])'),
            function (body) {
                var html = body.innerHTML;
                body.setAttribute('data-flash-announced', '');
                body.innerHTML = '';
                window.setTimeout(function () { body.innerHTML = html; }, 100);
            }
        );
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', announceFlash);
    } else {
        announceFlash();
    }

    document.addEventListener('click', function (event) {
        var button = event.target.closest('[data-flash-dismiss]');
        if (!button) return;

        var flash = button.closest('.x-flash');
        var stack = button.closest('[data-x-flash]');
        if (!flash) return;

        // Keep keyboard users in place: move focus to the next message's
        // Dismiss button, or to the main content when none is left.
        var next = flash.nextElementSibling || flash.previousElementSibling;
        flash.remove();

        var target = next ? next.querySelector('[data-flash-dismiss]') : null;
        if (!target) {
            target = document.getElementById('mainContent');
            if (stack && !stack.querySelector('.x-flash')) stack.remove();
        }
        if (target) {
            if (!target.hasAttribute('tabindex') && !/^(A|BUTTON|INPUT|SELECT|TEXTAREA)$/.test(target.tagName)) {
                target.setAttribute('tabindex', '-1');
            }
            target.focus();
        }
    });
})();
</script>
@endonce
@endif
