/*
 * BROMS searchable dropdowns (loaded on every page by layouts/app, after
 * the self-hosted Tom Select in public/vendor/tom-select; styles in
 * public/css/select.css).
 *
 * Which <select>s are enhanced:
 *   - select[data-searchable], select[data-remote], and any select with
 *     more than 7 options;
 *   - never select[data-native] (or anything inside [data-native-selects]).
 *
 * Behaviour:
 *   - type to filter the list; multi-selects show removable chips;
 *   - select[data-remote="{url}"] searches the server as you type
 *     (LookupController: ?q=, 250 ms pause, 1+ characters, 20 results,
 *     JSON {"results": [{"id", "text", "sub"}]});
 *   - inside a <dialog> (x-modal) the list is shown above the dialog's
 *     scroll area, so it is never cut off; inside a scrolling or clipping
 *     box on the page (a table row editor, a card) it is drawn on <body>;
 *   - selects added later (MutationObserver) are enhanced too; when other
 *     scripts change a select's options or value, the dropdown follows.
 *
 * The original <select> stays in the form and is what gets submitted. If
 * Tom Select did not load, nothing happens and the native select works.
 * Its aria-invalid / aria-describedby (error and help text) are copied to
 * the typing box people actually use, and focusing the hidden original
 * (x-modal, "first invalid field" scripts) moves focus to that box.
 *
 * window.BroSelect.enhance(root) / .sync(root) for pages that need it.
 */
(function () {
    'use strict';

    if (window.BroSelect) return;

    var MIN_OPTIONS = 8; // "more than 7 options"
    var REMOTE_LIMIT = 20;

    function available() {
        return typeof window.TomSelect === 'function';
    }

    function wants(select) {
        if (!(select instanceof HTMLSelectElement)) return false;
        if (select.tomselect || select.hasAttribute('data-native')) return false;
        if (select.closest('[data-native-selects]')) return false;
        if (select.hasAttribute('data-searchable') || select.hasAttribute('data-remote')) return true;
        return select.options.length >= MIN_OPTIONS;
    }

    function el(tag, className, text) {
        var node = document.createElement(tag);
        if (className) node.className = className;
        if (text !== undefined && text !== null && text !== '') node.textContent = String(text);
        return node;
    }

    // Render with DOM nodes and textContent (never HTML strings).
    function renderOption(data) {
        var row = el('div', 'ts-option');
        row.appendChild(el('span', 'ts-option__text', data.text));
        if (data.sub) row.appendChild(el('small', 'ts-option__sub', data.sub));
        return row;
    }

    function renderItem(data) {
        return el('div', null, data.text);
    }

    function nativeValue(select) {
        if (select.multiple) {
            return Array.prototype.filter.call(select.options, function (o) { return o.selected; })
                .map(function (o) { return o.value; });
        }
        return select.value;
    }

    function sameValue(ts, select) {
        var a = ts.getValue();
        var b = nativeValue(select);
        return JSON.stringify(Array.isArray(a) ? a.slice().sort() : a) === JSON.stringify(Array.isArray(b) ? b.slice().sort() : b);
    }

    // Did someone else change the native select (options or value)?
    // Tom Select's own updates leave both in step, so they are skipped.
    function needsSync(ts, select) {
        if (!sameValue(ts, select)) return true;
        if (select.hasAttribute('data-remote')) return false; // loaded rows are not in the native list
        var native = Array.prototype.map.call(select.options, function (o) { return o.value; }).sort();
        var known = Object.keys(ts.options).sort();
        return JSON.stringify(native) !== JSON.stringify(known);
    }

    // The typing box is what keyboard and screen-reader users reach, so it
    // carries the field's error state and its error / help text.
    function copyAria(ts, select) {
        var input = ts.control_input;
        ['aria-invalid', 'aria-describedby'].forEach(function (name) {
            var value = select.getAttribute(name);
            if (!input) return;
            if (value) {
                input.setAttribute(name, value);
            } else {
                input.removeAttribute(name);
            }
        });
        ts.wrapper.classList.toggle('is-invalid', select.getAttribute('aria-invalid') === 'true');
    }

    /* ---------- Position inside a <dialog> ---------- */

    function positionInDialog(ts) {
        var rect = ts.control.getBoundingClientRect();
        var below = window.innerHeight - rect.bottom;
        var above = rect.top;
        var dropdown = ts.dropdown;
        var openUp = below < 220 && above > below;
        var room = Math.max(120, (openUp ? above : below) - 16);

        dropdown.style.position = 'fixed';
        dropdown.style.left = rect.left + 'px';
        dropdown.style.width = rect.width + 'px';
        dropdown.style.maxHeight = room + 'px';
        if (openUp) {
            dropdown.style.top = 'auto';
            dropdown.style.bottom = (window.innerHeight - rect.top + 2) + 'px';
        } else {
            dropdown.style.bottom = 'auto';
            dropdown.style.top = (rect.bottom + 2) + 'px';
        }
        var content = dropdown.querySelector('.ts-dropdown-content');
        if (content) content.style.maxHeight = (room - 8) + 'px';
    }

    // Inside a box that clips or scrolls its content (a .table-wrap row
    // editor, a card with overflow: hidden) a list drawn in place would be
    // cut off, so it is drawn on <body> instead. Only boxes inside the page
    // content count (the app shell's own containers are left alone).
    function insideClippingBox(select) {
        for (var node = select.parentElement; node && node !== document.body && node.tagName !== 'MAIN'; node = node.parentElement) {
            var style = window.getComputedStyle(node);
            if (/(auto|scroll|hidden|clip)/.test(style.overflowX + ' ' + style.overflowY)) return true;
        }
        return false;
    }

    /* ---------- Enhance ---------- */

    function enhance(select) {
        if (!available() || !wants(select)) return null;

        var remote = select.getAttribute('data-remote');
        var dialog = select.closest('dialog');
        var multiple = select.multiple;

        var settings = {
            allowEmptyOption: true,
            create: false,
            maxOptions: null,
            hidePlaceholder: multiple,
            closeAfterSelect: !multiple,
            plugins: multiple ? { remove_button: { title: 'Remove' } } : {},
            render: {
                option: renderOption,
                item: renderItem,
                no_results: function () { return el('div', 'no-results', 'No matches. Try other words.'); },
                loading: function () { return el('div', 'ts-loading', 'Searching…'); }
            }
        };

        if (dialog) {
            settings.dropdownParent = dialog;
        } else if (insideClippingBox(select)) {
            settings.dropdownParent = 'body';
        }

        if (remote) {
            settings.valueField = 'id';
            settings.labelField = 'text';
            settings.searchField = ['text', 'sub'];
            settings.maxOptions = REMOTE_LIMIT;
            settings.loadThrottle = 250;
            settings.preload = false;
            settings.shouldLoad = function (query) { return query.trim().length >= 1; };
            // The server already matched; show its rows as they are.
            settings.score = function () { return function () { return 1; }; };
            settings.load = function (query, callback) {
                var url;
                try {
                    // Read again on each search: a page may change data-remote
                    // (e.g. the Act as dialog's role filter adds ?role=).
                    url = new URL(select.getAttribute('data-remote') || remote, window.location.href);
                } catch (e) {
                    callback();
                    return;
                }
                if (url.origin !== window.location.origin) { // same-site lookups only
                    callback();
                    return;
                }
                url.searchParams.set('q', query.trim());
                window.fetch(url.toString(), {
                    credentials: 'same-origin',
                    headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
                }).then(function (response) {
                    if (!response.ok) throw new Error('Lookup failed');
                    return response.json();
                }).then(function (json) {
                    var rows = json && Array.isArray(json.results) ? json.results : [];
                    callback(rows.slice(0, REMOTE_LIMIT).map(function (row) {
                        return { id: String(row.id), text: String(row.text || ''), sub: row.sub ? String(row.sub) : '' };
                    }));
                }).catch(function () {
                    callback();
                });
            };
        }

        var ts;
        try {
            ts = new window.TomSelect(select, settings);
        } catch (e) {
            return null; // leave the native select in place
        }

        ts.wrapper.classList.add('bro-select');
        // Opt the inner typing box out of the app-wide input border rule.
        if (ts.control_input) ts.control_input.classList.add('input--bare');
        copyAria(ts, select);

        // The original is hidden (tabindex -1, clipped); a script that
        // focuses it (x-modal's first field, "first error" scripts) means
        // the dropdown.
        select.addEventListener('focus', function () {
            if (select.tomselect && !select.tomselect.isDisabled) select.tomselect.focus();
        });
        if (document.activeElement === select) ts.focus(); // focused before it was enhanced

        // Remote lists: say what to do before anything is typed.
        if (remote && !select.getAttribute('placeholder') && ts.control_input) {
            ts.control_input.setAttribute('placeholder', multiple ? 'Type to search…' : '');
        }

        if (dialog) {
            // Esc with the list open closes only the list, not the dialog.
            if (ts.control_input) {
                ts.control_input.addEventListener('keydown', function (event) {
                    if (event.key === 'Escape' && ts.isOpen) {
                        event.preventDefault();
                        event.stopPropagation();
                        ts.close();
                    }
                }, true);
            }
            ts.positionDropdown = function () { positionInDialog(ts); };
            ts.on('dropdown_open', function () { positionInDialog(ts); });
        }

        // Other scripts that rebuild options or toggle disabled: follow them.
        var pending = null;
        var observer = new MutationObserver(function (mutations) {
            var current = select.tomselect;
            if (current && mutations.some(function (m) { return m.attributeName === 'aria-invalid' || m.attributeName === 'aria-describedby'; })) {
                copyAria(current, select);
            }
            if (pending) return;
            pending = window.setTimeout(function () {
                pending = null;
                var current = select.tomselect;
                if (!current) return;
                if (select.disabled !== current.isDisabled || needsSync(current, select)) current.sync();
            }, 0);
        });
        observer.observe(select, { childList: true, subtree: true, attributes: true, attributeFilter: ['disabled', 'aria-invalid', 'aria-describedby'] });

        // A script set the value and fired "change" itself.
        select.addEventListener('change', function () {
            if (select.tomselect && needsSync(select.tomselect, select)) select.tomselect.sync();
        });

        return ts;
    }

    function enhanceAll(root) {
        if (!available()) return;
        root = root || document;
        if (root instanceof HTMLSelectElement) {
            enhance(root);
            return;
        }
        if (!root.querySelectorAll) return;
        root.querySelectorAll('select').forEach(enhance);
    }

    function syncAll(root) {
        (root || document).querySelectorAll('select.tomselected').forEach(function (select) {
            if (select.tomselect && needsSync(select.tomselect, select)) select.tomselect.sync();
        });
    }

    /* ---------- Keep in step with the rest of the page ---------- */

    // Edit dialogs are filled from the row (record-dialog script, capture
    // phase) before they open; refresh their dropdowns afterwards.
    document.addEventListener('click', function (event) {
        var opener = event.target instanceof Element ? event.target.closest('[data-modal-open]') : null;
        if (!opener) return;
        var dialog = document.getElementById(opener.getAttribute('data-modal-open'));
        if (dialog) window.setTimeout(function () { syncAll(dialog); }, 0);
    });

    document.addEventListener('reset', function (event) {
        var form = event.target;
        window.setTimeout(function () { syncAll(form); }, 0);
    }, true);

    // Keep a dropdown under its field while a dialog body or a scrolling
    // box scrolls (Tom Select itself only follows the window).
    document.addEventListener('scroll', function () {
        document.querySelectorAll('select.tomselected').forEach(function (select) {
            var ts = select.tomselect;
            if (!ts || !ts.isOpen) return;
            if (select.closest('dialog[open]')) {
                positionInDialog(ts);
            } else if (ts.settings.dropdownParent) {
                ts.positionDropdown();
            }
        });
    }, true);

    window.addEventListener('resize', function () {
        document.querySelectorAll('dialog[open] select.tomselected').forEach(function (select) {
            var ts = select.tomselect;
            if (ts && ts.isOpen) positionInDialog(ts);
        });
    });

    function start() {
        enhanceAll(document);

        if (!available() || typeof MutationObserver !== 'function') return;

        var queued = [];
        var timer = null;
        new MutationObserver(function (mutations) {
            mutations.forEach(function (mutation) {
                mutation.addedNodes.forEach(function (node) {
                    if (node.nodeType === 1 && !(node.classList && node.classList.contains('ts-wrapper'))) queued.push(node);
                });
            });
            if (!queued.length || timer) return;
            timer = window.setTimeout(function () {
                var nodes = queued;
                queued = [];
                timer = null;
                nodes.forEach(function (node) {
                    if (document.contains(node)) enhanceAll(node);
                });
            }, 0);
        }).observe(document.body, { childList: true, subtree: true });
    }

    window.BroSelect = { enhance: enhanceAll, sync: syncAll };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
})();
