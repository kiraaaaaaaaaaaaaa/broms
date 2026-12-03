/*
 * BROMS service worker (registered by public/js/pwa.js on HTTPS or
 * localhost only). Its job is to make BROMS installable and to show a
 * friendly page when the office network is down. It is deliberately
 * conservative:
 *
 *   - Pages (HTML) are NEVER cached: they carry CSRF tokens and personal
 *     data, and office PCs are shared. A page request goes to the network;
 *     if the network is down, the precached offline.html is shown instead.
 *   - Cache-first only for the static, versioned files under css/, js/,
 *     vendor/ and images/ (their URLs change with ?v= when they change).
 *     When a new version of a file is cached, older versions are removed.
 *   - Static files there WITHOUT ?v= (the logo, web fonts loaded from the
 *     vendor CSS): network first, so a changed file shows at once; the
 *     cached copy is used only when the network is down.
 *   - Everything else goes straight to the network: non-GET requests,
 *     other origins, /storage (uploads), downloads, JSON lookups.
 *
 * Bump VERSION to drop every cached file on the next visit.
 */
'use strict';

var VERSION = 'bro360-v4'; // v4: offline page renamed to BROMS
var CACHE = VERSION + '-static';
var SCOPE = new URL(self.registration.scope);
var OFFLINE_URL = new URL('offline.html', SCOPE).href;
var PRECACHE = [
    OFFLINE_URL,
    new URL('images/icons/icon-192.png', SCOPE).href
];
var STATIC_DIRS = ['css/', 'js/', 'vendor/', 'images/'];

self.addEventListener('install', function (event) {
    event.waitUntil(
        caches.open(CACHE)
            .then(function (cache) { return cache.addAll(PRECACHE); })
            .then(function () { return self.skipWaiting(); })
    );
});

self.addEventListener('activate', function (event) {
    event.waitUntil(
        caches.keys()
            .then(function (keys) {
                return Promise.all(keys.filter(function (key) {
                    return key.indexOf('bro360-') === 0 && key !== CACHE;
                }).map(function (key) { return caches.delete(key); }));
            })
            .then(function () { return self.clients.claim(); })
    );
});

/** Path inside the app ('' when outside the service worker's scope). */
function appPath(url) {
    if (url.origin !== SCOPE.origin || url.pathname.indexOf(SCOPE.pathname) !== 0) return null;
    return url.pathname.slice(SCOPE.pathname.length);
}

function isStaticAsset(path) {
    if (path === null || path.indexOf('storage/') === 0) return false;

    return STATIC_DIRS.some(function (dir) { return path.indexOf(dir) === 0; });
}

/** Fetch from the network and keep a copy of a good static response. */
function fetchAndStore(cache, request) {
    return fetch(request).then(function (response) {
        var type = response.headers.get('Content-Type') || '';

        if (response.ok && response.type === 'basic' && type.indexOf('text/html') === -1) {
            var copy = response.clone();
            var url = new URL(request.url);

            // Drop older ?v= versions of the same file, then store this one.
            cache.keys().then(function (keys) {
                return Promise.all(keys.filter(function (key) {
                    var old = new URL(key.url);
                    return old.pathname === url.pathname && old.search !== url.search;
                }).map(function (key) { return cache.delete(key); }));
            }).then(function () {
                return cache.put(request, copy);
            }).catch(function () { /* storage full: serve without caching */ });
        }

        return response;
    });
}

function cacheFirst(request) {
    return caches.open(CACHE).then(function (cache) {
        return cache.match(request).then(function (hit) {
            return hit || fetchAndStore(cache, request);
        });
    });
}

function networkFirst(request) {
    return caches.open(CACHE).then(function (cache) {
        return fetchAndStore(cache, request).catch(function (error) {
            return cache.match(request).then(function (hit) {
                if (hit) return hit;
                throw error;
            });
        });
    });
}

self.addEventListener('fetch', function (event) {
    var request = event.request;

    // Network only: anything that is not a plain GET.
    if (request.method !== 'GET' || request.headers.has('range')) return;

    var url = new URL(request.url);

    // Pages: network, with the offline page as the fallback. Never cached.
    if (request.mode === 'navigate') {
        event.respondWith(
            fetch(request).catch(function () {
                return caches.match(OFFLINE_URL).then(function (offline) {
                    return offline || new Response('BROMS is offline.', {
                        status: 503,
                        headers: { 'Content-Type': 'text/plain; charset=utf-8' }
                    });
                });
            })
        );
        return;
    }

    if (isStaticAsset(appPath(url))) {
        // Versioned (?v=) files never change under the same URL.
        event.respondWith(url.searchParams.has('v') ? cacheFirst(request) : networkFirst(request));
    }

    // Everything else: the browser's normal network request.
});

/*
 * Device push notifications (public/js/push.js subscribes). Payloads come
 * from App\Notifications\Concerns\SendsWebPush::toWebPush()
 * (laravel-notification-channels/webpush): { title, body, icon, badge, tag,
 * data: { url } }.
 */
self.addEventListener('push', function (event) {
    var payload = {};

    try {
        payload = event.data ? event.data.json() : {};
    } catch (e) {
        payload = { body: event.data ? event.data.text() : '' };
    }

    event.waitUntil(self.registration.showNotification(payload.title || 'BROMS', {
        body: payload.body || 'You have a new notification.',
        icon: payload.icon || new URL('images/icons/icon-192.png', SCOPE).href,
        badge: payload.badge || undefined,
        tag: payload.tag || undefined,
        renotify: Boolean(payload.tag),
        data: payload.data || {}
    }));
});

self.addEventListener('notificationclick', function (event) {
    event.notification.close();

    var target = new URL((event.notification.data && event.notification.data.url) || 'notifications', SCOPE);

    // Only ever open pages on this site.
    if (target.origin !== SCOPE.origin) return;

    event.waitUntil(
        self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(function (windows) {
            for (var i = 0; i < windows.length; i++) {
                var client = windows[i];
                if (new URL(client.url).origin === target.origin && 'focus' in client) {
                    return client.focus().then(function (focused) {
                        return 'navigate' in focused ? focused.navigate(target.href) : focused;
                    });
                }
            }

            return self.clients.openWindow(target.href);
        })
    );
});

// The browser rotated the subscription: send the new one to the server.
self.addEventListener('pushsubscriptionchange', function (event) {
    var old = event.oldSubscription;

    event.waitUntil(
        Promise.resolve(event.newSubscription || (old ? self.registration.pushManager.subscribe(old.options) : null))
            .then(function (subscription) {
                if (!subscription) return;

                return fetch(new URL('push/resubscribe', SCOPE).href, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                    body: JSON.stringify({
                        old_endpoint: old ? old.endpoint : null,
                        subscription: subscription.toJSON()
                    })
                });
            })
    );
});
