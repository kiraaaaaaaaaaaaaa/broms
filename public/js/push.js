/*
 * BROMS push notifications (Web Push).
 *
 * Registers /sw.js on every page, and drives every [data-push-control]
 * block (bell dropdown, notifications page): turn on, send a test, turn off.
 *
 * Phones:
 *  - Android (Chrome, Edge, Samsung Internet): works in the browser; installing is optional.
 *  - iPhone/iPad: iOS 16.4+ and only inside the app added to the Home Screen.
 * Needs HTTPS (http://localhost also counts as secure for testing).
 *
 * Signing out (form[data-logout-form]) turns this device off first: the
 * browser's subscription is dropped and its endpoint is sent with the form
 * (push_endpoint), so the server removes it. A shared office PC then stops
 * showing the previous person's notifications.
 */
(function () {
    'use strict';

    var vapidMeta = document.querySelector('meta[name="vapid-public-key"]');
    var csrfMeta = document.querySelector('meta[name="csrf-token"]');
    var vapidKey = vapidMeta ? vapidMeta.content : '';
    var csrf = csrfMeta ? csrfMeta.content : '';
    // An administrator acting as another user (layouts/app): this device's
    // notifications are left alone (never turned on for the person, and
    // never turned off on the way out).
    var actingMeta = document.querySelector('meta[name="bro360-acting"]');
    var acting = !!actingMeta && actingMeta.content === '1';

    var supported = window.isSecureContext
        && 'serviceWorker' in navigator
        && 'PushManager' in window
        && 'Notification' in window;

    var isIos = /iphone|ipad|ipod/i.test(navigator.userAgent)
        || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
    var isStandalone = window.matchMedia('(display-mode: standalone)').matches || navigator.standalone === true;

    var registrationPromise = null;

    if (window.isSecureContext && 'serviceWorker' in navigator) {
        registrationPromise = navigator.serviceWorker.register('/sw.js', { scope: '/' })
            .then(function () { return navigator.serviceWorker.ready; })
            .catch(function () { return null; });
    }

    function urlBase64ToUint8Array(base64) {
        var padding = '='.repeat((4 - (base64.length % 4)) % 4);
        var raw = atob((base64 + padding).replace(/-/g, '+').replace(/_/g, '/'));
        var out = new Uint8Array(raw.length);
        for (var i = 0; i < raw.length; i++) {
            out[i] = raw.charCodeAt(i);
        }
        return out;
    }

    function post(url, body) {
        return fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': csrf,
                'X-Requested-With': 'XMLHttpRequest',
            },
            body: JSON.stringify(body || {}),
        }).then(function (res) {
            if (!res.ok) {
                throw new Error('Request failed (' + res.status + ')');
            }
            return res.json().catch(function () { return {}; });
        });
    }

    function currentSubscription() {
        if (!registrationPromise) {
            return Promise.resolve(null);
        }
        return registrationPromise.then(function (reg) {
            return reg ? reg.pushManager.getSubscription() : null;
        });
    }

    function subscribe() {
        return Notification.requestPermission().then(function (permission) {
            if (permission !== 'granted') {
                throw new Error('denied');
            }
            return registrationPromise;
        }).then(function (reg) {
            if (!reg) {
                throw new Error('The notification service could not start.');
            }
            return reg.pushManager.getSubscription().then(function (existing) {
                return existing || reg.pushManager.subscribe({
                    userVisibleOnly: true,
                    applicationServerKey: urlBase64ToUint8Array(vapidKey),
                });
            });
        }).then(function (subscription) {
            return post('/push/subscribe', subscription.toJSON());
        });
    }

    function unsubscribe() {
        return currentSubscription().then(function (subscription) {
            if (!subscription) {
                return;
            }
            var endpoint = subscription.endpoint;
            return subscription.unsubscribe().then(function () {
                return post('/push/unsubscribe', { endpoint: endpoint });
            });
        });
    }

    /* ---------- Sign out ---------- */

    // Wait at most this long for the browser before signing out anyway
    // (the server still removes endpoints turned on in this session).
    var LOGOUT_WAIT_MS = 1500;

    function withTimeout(promise, ms) {
        return new Promise(function (resolve) {
            var timer = window.setTimeout(resolve, ms);
            promise.then(function (value) {
                window.clearTimeout(timer);
                resolve(value);
            }, function () {
                window.clearTimeout(timer);
                resolve();
            });
        });
    }

    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (!(form instanceof HTMLFormElement) || !form.hasAttribute('data-logout-form')) return;
        if (acting || form.hasAttribute('data-push-cleared') || !registrationPromise) return;

        event.preventDefault();
        form.setAttribute('data-push-cleared', '');

        var button = form.querySelector('[type="submit"]');
        if (button) button.disabled = true;

        withTimeout(currentSubscription().then(function (subscription) {
            if (!subscription) return;
            var input = document.createElement('input');
            input.type = 'hidden';
            input.name = 'push_endpoint';
            input.value = subscription.endpoint;
            form.appendChild(input);
            return subscription.unsubscribe();
        }), LOGOUT_WAIT_MS).then(function () {
            form.submit();
        });
    });

    /* ---------- UI ---------- */

    var controls = acting ? [] : Array.prototype.slice.call(document.querySelectorAll('[data-push-control]'));

    function setState(state, note) {
        controls.forEach(function (el) {
            el.hidden = false;
            el.setAttribute('data-push-state', state);
            el.querySelectorAll('[data-push-show]').forEach(function (part) {
                part.hidden = part.getAttribute('data-push-show').split(' ').indexOf(state) === -1;
            });
            var noteEl = el.querySelector('[data-push-note]');
            if (noteEl) {
                noteEl.textContent = note || '';
                noteEl.hidden = !note;
            }
        });
    }

    function refresh(note) {
        if (!vapidKey) {
            setState('unavailable');
            return;
        }
        if (!supported) {
            setState(isIos && !isStandalone ? 'ios-install' : 'unsupported');
            return;
        }
        if (Notification.permission === 'denied') {
            setState('blocked');
            return;
        }
        currentSubscription().then(function (sub) {
            setState(sub ? 'on' : 'off', note);
        });
    }

    function busy(button, promise, doneNote) {
        button.disabled = true;
        return promise.then(function () {
            refresh(doneNote);
        }).catch(function (err) {
            if (err && err.message === 'denied') {
                refresh();
                return;
            }
            refresh('Something went wrong. Please try again.');
        }).then(function () {
            button.disabled = false;
        });
    }

    controls.forEach(function (el) {
        el.addEventListener('click', function (event) {
            var button = event.target.closest('[data-push-action]');
            if (!button) {
                return;
            }
            event.preventDefault();
            event.stopPropagation();

            var action = button.getAttribute('data-push-action');

            if (action === 'enable') {
                busy(button, subscribe(), 'Notifications are on for this device.');
            } else if (action === 'disable') {
                busy(button, unsubscribe(), 'Notifications are off for this device.');
            } else if (action === 'test') {
                busy(button, post('/push/test'), 'Test sent. It should arrive in a few seconds.');
            }
        });
    });

    if (controls.length) {
        refresh();
    }
})();
