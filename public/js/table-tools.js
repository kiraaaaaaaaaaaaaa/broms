/*
 * BROMS list tables (loaded on every page by layouts/app; styles in
 * public/css/table-tools.css). Vanilla JS, no dependencies.
 *
 * 1. Rows per page (<x-pagination>): changing "Rows per page" submits its
 *    form; the Apply button (for no-JS) is hidden.
 *
 * 2. Column visibility (<x-column-toggle for="{tableId}">):
 *      <table data-table-id="{tableId}" data-col-toggle>
 *        <th data-col="key" [data-col-label="…"] [data-col-required]
 *            [data-col-priority="low"]>
 *    One checkbox per column. Required columns are always shown. Low
 *    priority columns start hidden on screens 900px wide or less. Choices
 *    are saved in localStorage "bro360.cols.{userId}.{tableId}" (user id
 *    from <meta name="bro360-user">, because office PCs are shared).
 *
 * 3. Client-side paging: <table data-client-page="10"> shows that many body
 *    rows at a time with a "Rows per page" choice (5 / 10 / 50, as on
 *    server-paged lists) and Previous / Next under the table (for detail
 *    sub-tables and reports that are not paginated by the server). With
 *    data-table-id the choice is remembered per user, like column choices.
 *    Print shows all.
 *
 * window.BroTableTools.init(root) re-runs the setup for content added later.
 */
(function () {
    'use strict';

    if (window.BroTableTools) return;

    var SMALL = window.matchMedia('(max-width: 900px)');

    /* ---------------- Helpers ---------------- */

    function userKey() {
        var meta = document.querySelector('meta[name="bro360-user"]');
        var id = meta ? (meta.getAttribute('content') || '').trim() : '';
        return id || 'guest';
    }

    function storageKey(tableId) {
        return 'bro360.cols.' + userKey() + '.' + tableId;
    }

    function readHidden(tableId) {
        try {
            var raw = window.localStorage.getItem(storageKey(tableId));
            if (!raw) return null;
            var data = JSON.parse(raw);
            return data && Array.isArray(data.hidden) ? data.hidden.map(String) : null;
        } catch (e) {
            return null;
        }
    }

    function writeHidden(tableId, hidden) {
        try {
            window.localStorage.setItem(storageKey(tableId), JSON.stringify({ hidden: hidden }));
        } catch (e) { /* storage blocked: choices last for this page only */ }
    }

    function cssEscape(value) {
        return window.CSS && CSS.escape ? CSS.escape(value) : String(value).replace(/[^a-zA-Z0-9_-]/g, '\\$&');
    }

    function labelOf(th) {
        var label = th.getAttribute('data-col-label');
        if (label) return label.trim();
        return (th.textContent || '').replace(/\s+/g, ' ').trim() || th.getAttribute('data-col');
    }

    /* ---------------- 1. Rows per page ---------------- */

    function initPerPage(root) {
        root.querySelectorAll('form[data-per-page-form]:not([data-tt-ready])').forEach(function (form) {
            form.setAttribute('data-tt-ready', '');
            var apply = form.querySelector('[data-per-page-apply]');
            if (apply) apply.hidden = true;

            var select = form.querySelector('select[data-per-page]');
            if (!select) return;
            select.addEventListener('change', function () {
                if (form.requestSubmit) {
                    form.requestSubmit();
                } else {
                    form.submit();
                }
            });
        });
    }

    /* ---------------- 2. Column visibility ---------------- */

    function columnsOf(table) {
        var headRow = table.tHead ? table.tHead.rows[table.tHead.rows.length - 1] : null;
        if (!headRow) return [];

        var columns = [];
        var index = 0;
        Array.prototype.forEach.call(headRow.cells, function (cell) {
            var span = parseInt(cell.getAttribute('colspan') || '1', 10) || 1;
            if (cell.hasAttribute('data-col')) {
                columns.push({
                    key: cell.getAttribute('data-col'),
                    label: labelOf(cell),
                    required: cell.hasAttribute('data-col-required'),
                    low: cell.getAttribute('data-col-priority') === 'low',
                    position: index + 1
                });
            }
            index += span;
        });
        return columns;
    }

    function defaultHidden(columns) {
        if (!SMALL.matches) return [];
        return columns.filter(function (c) { return c.low && !c.required; }).map(function (c) { return c.key; });
    }

    function apply(state) {
        var selector = '[data-table-id="' + cssEscape(state.id) + '"]';
        var rules = state.columns
            .filter(function (c) { return !c.required && state.hidden.indexOf(c.key) !== -1; })
            .map(function (c) {
                // Rows whose cells line up with the header (no colspan rows).
                return selector + ' tr > :nth-child(' + c.position + '):not([colspan])';
            });

        state.style.textContent = rules.length ? rules.join(',\n') + ' { display: none; }' : '';
        state.table.setAttribute('data-cols-hidden', String(rules.length));

        var shown = state.columns.length - rules.length;
        if (state.count) {
            state.count.textContent = rules.length ? '(' + shown + ' of ' + state.columns.length + ')' : '';
        }

        if (state.list) {
            state.list.querySelectorAll('input[data-col-key]').forEach(function (box) {
                box.checked = state.hidden.indexOf(box.getAttribute('data-col-key')) === -1;
            });
        }
    }

    function announce(state) {
        if (!state.status) return;
        var hidden = state.columns.filter(function (c) { return !c.required && state.hidden.indexOf(c.key) !== -1; }).length;
        state.status.textContent = (state.columns.length - hidden) + ' of ' + state.columns.length + ' columns shown.';
    }

    function buildList(state) {
        var list = state.list;
        while (list.firstChild) list.removeChild(list.firstChild);

        state.columns.forEach(function (column) {
            var id = 'col-' + state.id + '-' + column.key;
            var option = document.createElement('label');
            option.className = 'col-toggle__option' + (column.required ? ' col-toggle__option--required' : '');
            option.setAttribute('for', id);

            var box = document.createElement('input');
            box.type = 'checkbox';
            box.id = id;
            box.setAttribute('data-col-key', column.key);
            box.checked = true;

            var text = document.createElement('span');
            text.textContent = column.label;

            option.appendChild(box);
            option.appendChild(text);

            if (column.required) {
                box.disabled = true;
                var note = document.createElement('small');
                note.textContent = 'Always shown';
                option.appendChild(note);
            } else {
                box.addEventListener('change', function () {
                    var at = state.hidden.indexOf(column.key);
                    if (box.checked && at !== -1) state.hidden.splice(at, 1);
                    if (!box.checked && at === -1) state.hidden.push(column.key);
                    state.saved = true;
                    writeHidden(state.id, state.hidden);
                    apply(state);
                    announce(state);
                });
            }

            list.appendChild(option);
        });
    }

    function setPanel(state, open, returnFocus) {
        state.panel.hidden = !open;
        state.button.setAttribute('aria-expanded', open ? 'true' : 'false');
        if (open) {
            var first = state.panel.querySelector('input:not([disabled]), button');
            if (first) first.focus();
        } else if (returnFocus) {
            state.button.focus();
        }
    }

    function initColumnToggle(table) {
        if (table.hasAttribute('data-tt-cols-ready')) return;
        var id = table.getAttribute('data-table-id');
        if (!id) return;

        var columns = columnsOf(table);
        if (!columns.length) return;
        table.setAttribute('data-tt-cols-ready', '');

        var style = document.createElement('style');
        style.setAttribute('data-col-style', id);
        document.head.appendChild(style);

        var saved = readHidden(id);
        var state = {
            id: id,
            table: table,
            columns: columns,
            style: style,
            saved: saved !== null,
            hidden: saved !== null ? saved : defaultHidden(columns)
        };

        var control = document.querySelector('[data-col-toggle-for="' + cssEscape(id) + '"]');
        if (control && !control.hasAttribute('data-tt-ready')) {
            control.setAttribute('data-tt-ready', '');
            state.button = control.querySelector('[data-col-toggle-button]');
            state.panel = control.querySelector('[data-col-toggle-panel]');
            state.list = control.querySelector('[data-col-toggle-list]');
            state.count = control.querySelector('[data-col-toggle-count]');
            state.status = control.querySelector('[data-col-toggle-status]');

            if (state.button && state.panel && state.list) {
                buildList(state);
                control.hidden = false;

                state.button.addEventListener('click', function () {
                    setPanel(state, state.panel.hidden, false);
                });

                var close = control.querySelector('[data-col-toggle-close]');
                if (close) close.addEventListener('click', function () { setPanel(state, false, true); });

                var reset = control.querySelector('[data-col-toggle-reset]');
                if (reset) {
                    // "Show all columns" is a choice too: it is kept, so
                    // columns hidden by default on phones stay shown.
                    reset.addEventListener('click', function () {
                        state.saved = true;
                        state.hidden = [];
                        writeHidden(id, state.hidden);
                        apply(state);
                        announce(state);
                    });
                }

                control.addEventListener('keydown', function (event) {
                    if (event.key === 'Escape' && !state.panel.hidden) {
                        event.preventDefault();
                        event.stopPropagation();
                        setPanel(state, false, true);
                    }
                });

                control.addEventListener('focusout', function (event) {
                    if (!state.panel.hidden && event.relatedTarget && !control.contains(event.relatedTarget)) {
                        setPanel(state, false, false);
                    }
                });

                document.addEventListener('click', function (event) {
                    if (!state.panel.hidden && !control.contains(event.target)) {
                        setPanel(state, false, false);
                    }
                });
            }
        }

        // No saved choice: follow the screen size (low priority columns
        // hide on small screens and come back on wide ones).
        var onResize = function () {
            if (state.saved) return;
            state.hidden = defaultHidden(columns);
            apply(state);
        };
        if (SMALL.addEventListener) {
            SMALL.addEventListener('change', onResize);
        } else if (SMALL.addListener) {
            SMALL.addListener(onResize);
        }

        apply(state);
    }

    /* ---------------- 3. Client-side paging ---------------- */

    var ROW_OPTIONS = [5, 10, 50]; // Controller::PER_PAGE_OPTIONS
    var pagerCount = 0;

    function rowsKey(tableId) {
        return 'bro360.rows.' + userKey() + '.' + tableId;
    }

    function readRows(tableId) {
        if (!tableId) return null;
        try {
            var value = parseInt(window.localStorage.getItem(rowsKey(tableId)), 10);
            return ROW_OPTIONS.indexOf(value) !== -1 ? value : null;
        } catch (e) {
            return null;
        }
    }

    function writeRows(tableId, value) {
        if (!tableId) return;
        try {
            window.localStorage.setItem(rowsKey(tableId), String(value));
        } catch (e) { /* storage blocked: the choice lasts for this page only */ }
    }

    function initClientPaging(table) {
        if (table.hasAttribute('data-tt-page-ready')) return;
        var initial = parseInt(table.getAttribute('data-client-page'), 10);
        if (!(initial > 0) || !table.tBodies.length) return;

        var rows = [];
        Array.prototype.forEach.call(table.tBodies, function (body) {
            Array.prototype.forEach.call(body.rows, function (row) {
                if (!row.hasAttribute('data-client-page-skip')) rows.push(row);
            });
        });

        var options = ROW_OPTIONS.slice();
        if (options.indexOf(initial) === -1) options.push(initial);
        options.sort(function (a, b) { return a - b; });

        // Nothing to choose when every row fits in the smallest page.
        if (rows.length <= options[0]) return;
        table.setAttribute('data-tt-page-ready', '');

        var tableId = table.getAttribute('data-table-id');
        var size = readRows(tableId) || initial;
        var pages = 1;
        var page = 1;
        var label = table.getAttribute('data-client-page-label') || 'rows';

        var pager = document.createElement('div');
        pager.className = 'client-pager';

        var count = document.createElement('p');
        count.className = 'client-pager__count';
        count.setAttribute('aria-live', 'polite');

        pagerCount += 1;
        var sizeId = 'client-rows-' + pagerCount;
        var sizeBox = document.createElement('div');
        sizeBox.className = 'table-pagination__size';
        var sizeLabel = document.createElement('label');
        sizeLabel.setAttribute('for', sizeId);
        sizeLabel.textContent = 'Rows per page';
        var sizeSelect = document.createElement('select');
        sizeSelect.id = sizeId;
        sizeSelect.className = 'table-pagination__select';
        sizeSelect.setAttribute('data-native', '');
        options.forEach(function (n) {
            var option = document.createElement('option');
            option.value = String(n);
            option.textContent = String(n);
            option.selected = n === size;
            sizeSelect.appendChild(option);
        });
        sizeBox.appendChild(sizeLabel);
        sizeBox.appendChild(sizeSelect);

        var nav = document.createElement('div');
        nav.className = 'client-pager__nav';
        nav.setAttribute('role', 'group');
        nav.setAttribute('aria-label', 'Pages of ' + label);

        function button(text, iconClass, after) {
            var b = document.createElement('button');
            b.type = 'button';
            b.className = 'btn btn--secondary btn--sm';
            var icon = document.createElement('i');
            icon.className = 'fa-solid fa-fw ' + iconClass;
            icon.setAttribute('aria-hidden', 'true');
            var span = document.createElement('span');
            span.textContent = text;
            if (after) {
                b.appendChild(span);
                b.appendChild(document.createTextNode(' '));
                b.appendChild(icon);
            } else {
                b.appendChild(icon);
                b.appendChild(document.createTextNode(' '));
                b.appendChild(span);
            }
            return b;
        }

        var prev = button('Previous', 'fa-chevron-left', false);
        var where = document.createElement('span');
        var next = button('Next', 'fa-chevron-right', true);
        nav.appendChild(prev);
        nav.appendChild(where);
        nav.appendChild(next);

        pager.appendChild(count);
        pager.appendChild(sizeBox);
        pager.appendChild(nav);

        function render() {
            pages = Math.max(1, Math.ceil(rows.length / size));
            page = Math.min(Math.max(page, 1), pages);
            nav.hidden = pages === 1;
            var first = (page - 1) * size;
            var last = Math.min(first + size, rows.length);
            rows.forEach(function (row, i) {
                if (i >= first && i < last) {
                    row.removeAttribute('data-client-hidden');
                } else {
                    row.setAttribute('data-client-hidden', '');
                }
            });
            count.textContent = 'Showing ' + (first + 1) + '–' + last + ' of ' + rows.length + ' ' + label;
            where.textContent = 'Page ' + page + ' of ' + pages;
            setDisabled(prev, page === 1);
            setDisabled(next, page === pages);
        }

        function setDisabled(b, off) {
            // aria-disabled keeps the button focusable, so focus is not lost.
            if (off) {
                b.setAttribute('aria-disabled', 'true');
            } else {
                b.removeAttribute('aria-disabled');
            }
        }

        prev.addEventListener('click', function () {
            if (page > 1) { page -= 1; render(); }
        });
        next.addEventListener('click', function () {
            if (page < pages) { page += 1; render(); }
        });
        sizeSelect.addEventListener('change', function () {
            var value = parseInt(sizeSelect.value, 10);
            if (!(value > 0)) return;
            // Stay on the page that holds the first row shown now.
            var first = (page - 1) * size;
            size = value;
            page = Math.floor(first / size) + 1;
            writeRows(tableId, size);
            render();
        });

        var anchor = table.closest('.table-wrap') || table;
        anchor.parentNode.insertBefore(pager, anchor.nextSibling);
        render();
    }

    /* ---------------- Setup ---------------- */

    function init(root) {
        root = root || document;
        initPerPage(root);
        root.querySelectorAll('table[data-col-toggle][data-table-id]').forEach(initColumnToggle);
        root.querySelectorAll('table[data-client-page]').forEach(initClientPaging);
    }

    window.BroTableTools = { init: init };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () { init(document); });
    } else {
        init(document);
    }
})();
