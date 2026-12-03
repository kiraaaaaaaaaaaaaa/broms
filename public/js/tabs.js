/**
 * BROMS tabs (resources/views/components/tabs/index.blade.php).
 *
 * Turns the server-rendered list of section links into an ARIA tablist:
 *   - role="tablist" / "tab" / "tabpanel", aria-selected, aria-controls,
 *     roving tabindex; Left/Right arrows, Home and End move between tabs
 *     (the tab opens as focus moves).
 *   - The tab to open: a #hash naming a tab or an element inside a panel
 *     (#budget, #line-5, #resubmit), else the tab the server was told to
 *     open (validation error, ?tab=), else ?tab= in the address bar,
 *     else the tab this account used last on this record type
 *     (localStorage "bro360.tab.{userId}.{name}"), else the first tab.
 *   - Choosing a tab updates ?tab= in the address bar (replaceState), so a
 *     reload or a copied link opens the same tab.
 * Without this script every panel stays visible, one under the other.
 *
 * Also: any [data-print-page] button prints the page.
 */
(function () {
    'use strict';

    if (window.BroTabs) {
        return;
    }

    function userKey() {
        var meta = document.querySelector('meta[name="bro360-user"]');
        var id = meta ? (meta.getAttribute('content') || '').trim() : '';
        return id || 'guest';
    }

    function storageKey(root) {
        return 'bro360.tab.' + userKey() + '.' + (root.getAttribute('data-tabs') || 'page');
    }

    function readStored(root) {
        try {
            return window.localStorage.getItem(storageKey(root));
        } catch (e) {
            return null;
        }
    }

    function writeStored(root, key) {
        try {
            window.localStorage.setItem(storageKey(root), key);
        } catch (e) { /* storage blocked: the choice lasts for this page only */ }
    }

    function ownPanels(root) {
        return Array.prototype.filter.call(root.querySelectorAll('[data-tab-panel]'), function (panel) {
            return panel.closest('.x-tabs') === root;
        });
    }

    function init(root) {
        if (!root || root.hasAttribute('data-tabs-ready')) {
            return;
        }

        var nav = root.querySelector('.x-tabs__nav');
        var list = root.querySelector('.x-tabs__list');
        var tabs = Array.prototype.slice.call(root.querySelectorAll('.x-tabs__tab[data-tab]'));
        var panels = {};

        ownPanels(root).forEach(function (panel) {
            panels[panel.getAttribute('data-tab-panel')] = panel;
        });

        tabs = tabs.filter(function (tab) {
            return panels[tab.getAttribute('data-tab')];
        });

        if (!nav || !list || !tabs.length) {
            return;
        }

        root.setAttribute('data-tabs-ready', '');

        // The strip is now one tablist, not a navigation landmark.
        list.setAttribute('role', 'tablist');
        list.setAttribute('aria-label', nav.getAttribute('aria-label') || 'Page sections');
        nav.setAttribute('role', 'none');
        nav.removeAttribute('aria-label');

        tabs.forEach(function (tab) {
            var key = tab.getAttribute('data-tab');
            var panel = panels[key];

            if (tab.parentNode && tab.parentNode.tagName === 'LI') {
                tab.parentNode.setAttribute('role', 'presentation');
            }

            tab.setAttribute('role', 'tab');
            tab.setAttribute('aria-controls', panel.id);
            tab.removeAttribute('aria-current');

            panel.setAttribute('role', 'tabpanel');
            panel.setAttribute('aria-labelledby', tab.id);
            panel.setAttribute('tabindex', '0');
        });

        function keyExists(key) {
            return !!(key && panels[key]);
        }

        // A #hash that names a tab, or an element inside one of the panels.
        function keyFromHash() {
            var id = '';

            try {
                id = decodeURIComponent((window.location.hash || '').slice(1));
            } catch (e) {
                id = '';
            }

            if (!id) {
                return null;
            }

            if (keyExists(id)) {
                return id;
            }

            var target = document.getElementById(id);

            if (!target || !root.contains(target)) {
                return null;
            }

            var panel = target.closest('[data-tab-panel]');

            return panel && panel.closest('.x-tabs') === root ? panel.getAttribute('data-tab-panel') : null;
        }

        function revealTab(tab) {
            // Scroll the strip sideways only (never the page) on phones.
            // Measured against the strip itself (offsetLeft would count the
            // strip's own distance from the page edge and the sidebar).
            var listBox = list.getBoundingClientRect();
            var tabBox = tab.getBoundingClientRect();
            var left = tabBox.left - listBox.left - list.clientLeft + list.scrollLeft;
            var right = left + tabBox.width;

            if (left < list.scrollLeft) {
                list.scrollLeft = left - 8;
            } else if (right > list.scrollLeft + list.clientWidth) {
                list.scrollLeft = right - list.clientWidth + 8;
            }
        }

        function updateUrl(key) {
            if (!window.history || !window.history.replaceState || !window.URL) {
                return;
            }

            try {
                var url = new URL(window.location.href);
                url.searchParams.set('tab', key);
                url.hash = '';
                window.history.replaceState(window.history.state, '', url.toString());
            } catch (e) { /* old browser: the address bar keeps the old tab */ }
        }

        function select(key, options) {
            options = options || {};

            if (!keyExists(key)) {
                return;
            }

            tabs.forEach(function (tab) {
                var on = tab.getAttribute('data-tab') === key;
                tab.setAttribute('aria-selected', on ? 'true' : 'false');
                tab.setAttribute('tabindex', on ? '0' : '-1');
                tab.classList.toggle('is-active', on);

                if (on) {
                    revealTab(tab);

                    if (options.focus) {
                        tab.focus();
                    }
                }
            });

            Object.keys(panels).forEach(function (panelKey) {
                var on = panelKey === key;
                panels[panelKey].hidden = !on;
                panels[panelKey].classList.toggle('is-active', on);
            });

            root.setAttribute('data-tabs-active', key);

            if (options.persist) {
                writeStored(root, key);
            }

            if (options.url) {
                updateUrl(key);
            }

            if (options.announce !== false) {
                var event;

                try {
                    event = new CustomEvent('bro:tab-shown', { bubbles: true, detail: { key: key } });
                } catch (e) {
                    event = document.createEvent('CustomEvent');
                    event.initCustomEvent('bro:tab-shown', true, false, { key: key });
                }

                panels[key].dispatchEvent(event);
            }
        }

        // ?tab= in the address bar (normally already applied by the server,
        // but a cached page may have been rendered for another URL).
        function keyFromQuery() {
            try {
                var key = new URL(window.location.href).searchParams.get('tab');

                return keyExists(key) ? key : null;
            } catch (e) {
                return null;
            }
        }

        // First tab to show.
        var fromHash = keyFromHash();
        var serverKey = root.getAttribute('data-tabs-active');
        var stored = readStored(root);
        var first = tabs[0].getAttribute('data-tab');
        var initial = fromHash
            || (root.hasAttribute('data-tabs-explicit') && keyExists(serverKey) ? serverKey : null)
            || keyFromQuery()
            || (keyExists(stored) ? stored : null)
            || (keyExists(serverKey) ? serverKey : first);

        select(initial, { announce: false });

        // A #hash pointing inside a panel: bring that element into view once
        // the panel is shown (the browser tried while it was still hidden).
        if (fromHash && window.location.hash.slice(1) !== fromHash) {
            var scrollToTarget = function () {
                var target = null;

                try {
                    target = document.getElementById(decodeURIComponent(window.location.hash.slice(1)));
                } catch (e) {
                    target = null;
                }

                if (target && target.scrollIntoView) {
                    target.scrollIntoView({ block: 'start' });
                }
            };

            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', scrollToTarget);
            } else {
                scrollToTarget();
            }
        }

        tabs.forEach(function (tab, index) {
            tab.addEventListener('click', function (event) {
                // Ctrl/Cmd/Shift-click or middle click: open the link normally.
                if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || event.button > 0) {
                    return;
                }

                event.preventDefault();
                select(tab.getAttribute('data-tab'), { focus: true, persist: true, url: true });
            });

            tab.addEventListener('keydown', function (event) {
                var next = null;

                switch (event.key) {
                    case 'ArrowRight':
                    case 'Right':
                        next = tabs[(index + 1) % tabs.length];
                        break;
                    case 'ArrowLeft':
                    case 'Left':
                        next = tabs[(index - 1 + tabs.length) % tabs.length];
                        break;
                    case 'Home':
                        next = tabs[0];
                        break;
                    case 'End':
                        next = tabs[tabs.length - 1];
                        break;
                    case ' ':
                    case 'Spacebar':
                        // Links open on Enter only; Space works like a button here.
                        event.preventDefault();
                        select(tab.getAttribute('data-tab'), { focus: true, persist: true, url: true });
                        return;
                    default:
                        return;
                }

                event.preventDefault();
                select(next.getAttribute('data-tab'), { focus: true, persist: true, url: true });
            });
        });

        // In-page links to an element inside another tab (e.g. "Upload the
        // corrected file under Files") open that tab.
        window.addEventListener('hashchange', function () {
            var key = keyFromHash();

            if (key) {
                select(key, { persist: false, url: false });

                var target = document.getElementById(window.location.hash.slice(1));

                if (target && target.scrollIntoView) {
                    target.scrollIntoView({ block: 'start' });
                }
            }
        });
    }

    function initAll() {
        document.querySelectorAll('.x-tabs[data-tabs]:not([data-tabs-ready])').forEach(init);
    }

    document.addEventListener('click', function (event) {
        var button = event.target.closest ? event.target.closest('[data-print-page]') : null;

        if (button) {
            event.preventDefault();
            window.print();
        }
    });

    window.BroTabs = { init: init, initAll: initAll };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initAll);
    } else {
        initAll();
    }
})();
