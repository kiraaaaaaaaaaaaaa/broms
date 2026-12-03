/*
 * Install BROMS as an app (loaded by partials/pwa-head on every page).
 *
 *   - Registers public/sw.js, only in a secure context (HTTPS or
 *     localhost): browsers refuse service workers anywhere else.
 *   - Install buttons: elements with [data-pwa-install] start hidden. When
 *     the browser offers installing (beforeinstallprompt, Chrome / Edge /
 *     Android) they are shown and a click opens the browser's install
 *     prompt. On iPhone / iPad (no prompt) and on plain-HTTP addresses
 *     (install impossible) they are shown as links to the matching
 *     User's Guide section instead. Already running as an app: hidden.
 *   - [data-pwa-install-label] text says what the button does: its own
 *     text when the browser can install, else data-pwa-label-insecure
 *     (plain-HTTP address) or data-pwa-label-ios (iPhone / iPad), so a
 *     button never offers an install that cannot happen.
 *   - [data-pwa-status] elements (User's Guide) get a one-line, plain
 *     explanation of what this browser can do. Text only (textContent).
 *
 * The script tag carries data-sw-url (sw.js) and data-help-url (the
 * User's Guide).
 */
(function () {
    'use strict';

    var script = document.currentScript;
    var swUrl = script ? script.getAttribute('data-sw-url') : null;
    var helpUrl = script ? script.getAttribute('data-help-url') : null;

    var deferredPrompt = null;
    var ua = window.navigator.userAgent || '';
    var isIos = /iPad|iPhone|iPod/.test(ua)
        || (window.navigator.platform === 'MacIntel' && window.navigator.maxTouchPoints > 1);
    var isAndroid = /Android/i.test(ua);
    var secure = window.isSecureContext === true;

    function standalone() {
        return (window.matchMedia && window.matchMedia('(display-mode: standalone)').matches)
            || window.navigator.standalone === true;
    }

    /* ---------------- Service worker ---------------- */

    if (secure && swUrl && 'serviceWorker' in window.navigator) {
        window.addEventListener('load', function () {
            window.navigator.serviceWorker.register(swUrl).catch(function () {
                /* The app still works without it. */
            });
        });
    }

    /* ---------------- Install buttons ---------------- */

    function each(selector, fn) {
        Array.prototype.forEach.call(document.querySelectorAll(selector), fn);
    }

    function helpSection() {
        if (!secure) return 'install-trouble';
        if (isIos) return 'install-ios';
        if (isAndroid) return 'install-android';
        return 'install-desktop';
    }

    function linkTarget() {
        return helpUrl ? helpUrl + '#' + helpSection() : null;
    }

    // An administrator acting as another user (layouts/app): no install prompt.
    var actingMeta = document.querySelector('meta[name="bro360-acting"]');
    var acting = !!actingMeta && actingMeta.content === '1';

    function setInstallVisible(visible) {
        var target = linkTarget();
        visible = visible && !acting;

        each('[data-pwa-install]', function (node) {
            node.hidden = !visible;
        });

        each('[data-pwa-install-button]', function (node) {
            if (node.tagName === 'A' && target) node.setAttribute('href', target);
        });

        each('[data-pwa-install-label]', function (node) {
            if (!node.hasAttribute('data-pwa-label-install')) {
                node.setAttribute('data-pwa-label-install', node.textContent);
            }
            var text = node.getAttribute('data-pwa-label-install');
            if (!deferredPrompt) {
                if (!secure) {
                    text = node.getAttribute('data-pwa-label-insecure') || text;
                } else if (isIos) {
                    text = node.getAttribute('data-pwa-label-ios') || text;
                }
            }
            node.textContent = text;
        });
    }

    function status() {
        if (standalone()) {
            return 'You are using BROMS as an installed app.';
        }
        if (!secure) {
            return 'This address is not secure (it starts with http://), so this browser cannot install BROMS. Ask IT for the secure (https://) address. See "If it does not work" below.';
        }
        if (deferredPrompt) {
            return 'This browser can install BROMS. Use the Install button.';
        }
        if (isIos) {
            return 'On iPhone or iPad, install BROMS from Safari\'s Share menu. See the steps below.';
        }
        return 'If you do not see an Install button, follow the steps for your device below.';
    }

    function refresh() {
        // Prompt available, or an iPhone / insecure address to explain.
        var show = !standalone() && (deferredPrompt !== null || isIos || !secure);
        setInstallVisible(show);

        each('[data-pwa-status]', function (node) {
            node.textContent = status();
        });
    }

    window.addEventListener('beforeinstallprompt', function (event) {
        event.preventDefault();
        deferredPrompt = event;
        refresh();
    });

    window.addEventListener('appinstalled', function () {
        deferredPrompt = null;
        setInstallVisible(false);
        each('[data-pwa-status]', function (node) {
            node.textContent = 'BROMS is installed. Open it from your Start menu, desktop or home screen.';
        });
    });

    document.addEventListener('click', function (event) {
        var trigger = event.target.closest ? event.target.closest('[data-pwa-install-button]') : null;
        if (!trigger || !deferredPrompt) return;

        event.preventDefault();

        var promptEvent = deferredPrompt;
        deferredPrompt = null;

        promptEvent.prompt();
        promptEvent.userChoice.then(function () {
            refresh();
        }, function () {
            refresh();
        });
    });

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', refresh);
    } else {
        refresh();
    }
})();
