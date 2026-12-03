/*
 * BROMS light / dark theme switch (self-hosted, no dependencies).
 *
 * The theme itself is set before the page paints by the inline script in
 * resources/views/partials/theme-head.blade.php. This file only runs the
 * controls that change it:
 *
 *   <button type="button" data-theme-toggle aria-pressed="false"
 *           data-theme-url="/profile/theme">Dark mode</button>
 *       Switches between light and dark. aria-pressed = dark is on.
 *
 *   <form data-theme-form> with <input type="radio" name="theme"
 *       value="light|dark">: My profile > Appearance. Choosing a radio
 *       applies and saves it at once; the form's own Save button still
 *       works without JavaScript.
 *
 * A change sets data-theme on <html>, the theme-color meta, and
 * localStorage['bro360.theme'] (so the sign-in page shows the same theme),
 * and, for a signed-in user, saves it to the account with a PATCH (JSON,
 * CSRF token from <meta name="csrf-token">). Light is the default; the
 * computer's own light/dark setting is never used.
 */
(function () {
    'use strict';

    var KEY = 'bro360.theme';
    var root = document.documentElement;
    var script = document.currentScript;
    var colors = { light: '#153b2a', dark: '#0e1511' };

    try {
        var given = script && script.getAttribute('data-theme-colors');
        if (given) colors = JSON.parse(given);
    } catch (e) {}

    function current() {
        return root.getAttribute('data-theme') === 'dark' ? 'dark' : 'light';
    }

    function sync(theme) {
        Array.prototype.forEach.call(document.querySelectorAll('[data-theme-toggle]'), function (button) {
            button.setAttribute('aria-pressed', theme === 'dark' ? 'true' : 'false');
        });
        Array.prototype.forEach.call(document.querySelectorAll('[data-theme-form] input[name="theme"]'), function (input) {
            input.checked = input.value === theme;
        });
    }

    // Shows a theme on this page only (no localStorage write, no save).
    function show(theme) {
        theme = theme === 'dark' ? 'dark' : 'light';
        root.setAttribute('data-theme', theme);

        var meta = document.querySelector('meta[name="theme-color"]');
        if (meta && colors[theme]) meta.setAttribute('content', colors[theme]);

        sync(theme);

        return theme;
    }

    function apply(theme) {
        theme = show(theme);

        try {
            localStorage.setItem(KEY, theme);
        } catch (e) {}

        return theme;
    }

    function stored() {
        try {
            var value = localStorage.getItem(KEY);
            if (value === 'dark' || value === 'light') return value;
        } catch (e) {}

        return null;
    }

    // Brings this page in line with a choice made elsewhere (another tab,
    // or a later page before Back). Never saves to the account.
    function follow(theme) {
        if (theme !== 'dark' && theme !== 'light') {
            sync(current());
            return;
        }
        if (theme === current()) {
            sync(theme);
            return;
        }

        show(theme);
        Array.prototype.forEach.call(document.querySelectorAll('[data-theme-form] [data-theme-status]'), function (status) {
            status.textContent = theme === 'dark' ? 'Dark mode is on.' : 'Dark mode is off.';
        });
    }

    function csrfToken() {
        var meta = document.querySelector('meta[name="csrf-token"]');

        return meta ? meta.getAttribute('content') : '';
    }

    function save(url, theme) {
        if (!url || !window.fetch) return;

        window.fetch(url, {
            method: 'PATCH',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': csrfToken()
            },
            body: JSON.stringify({ theme: theme })
        }).then(function (response) {
            if (!response.ok) throw new Error('HTTP ' + response.status);
        }).catch(function () {
            var message = 'Your theme could not be saved. Check your connection and try again.';
            if (window.BroDialog && window.BroDialog.toast) {
                window.BroDialog.toast(message, 'error');
            }
        });
    }

    function init() {
        sync(current());

        // A page restored from the back/forward cache skips the head script
        // and this init, so re-read the saved choice.
        window.addEventListener('pageshow', function (event) {
            if (event.persisted) follow(stored());
        });

        // Another open BROMS tab changed the theme.
        window.addEventListener('storage', function (event) {
            if (event.key === KEY) follow(event.newValue);
        });

        document.addEventListener('click', function (event) {
            var button = event.target.closest ? event.target.closest('[data-theme-toggle]') : null;
            if (!button) return;

            event.preventDefault();
            var theme = apply(current() === 'dark' ? 'light' : 'dark');
            save(button.getAttribute('data-theme-url'), theme);
        });

        document.addEventListener('change', function (event) {
            var input = event.target;
            if (!input || input.name !== 'theme' || !input.closest || !input.closest('[data-theme-form]')) return;

            var form = input.closest('[data-theme-form]');
            var theme = apply(input.value);
            save(form.getAttribute('data-theme-url') || form.getAttribute('action'), theme);

            var status = form.querySelector('[data-theme-status]');
            if (status) status.textContent = theme === 'dark' ? 'Dark mode is on.' : 'Dark mode is off.';
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
