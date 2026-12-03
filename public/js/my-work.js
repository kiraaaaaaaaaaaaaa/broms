/*
 * BROMS - My Work (to-do list, board, notes).
 * Plain JS. Every form works without this file; this adds in-place updates,
 * drag and drop, remembered view and undo.
 */
(function () {
    'use strict';

    var root = document.querySelector('[data-my-work]');
    if (!root) return;

    root.classList.add('mw-js');

    var region = root.querySelector('[data-mw-region]');
    var toast = root.querySelector('[data-mw-toast]');
    var toastText = root.querySelector('[data-mw-toast-text]');
    var undoBtn = root.querySelector('[data-mw-undo]');
    var live = root.querySelector('[data-mw-live]');
    var csrf = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';
    var onDashboard = !/\/my-work\/?$/.test(window.location.pathname);
    var toastTimer = null;
    var undoUrl = null;

    // Server-rendered no-JS undo form is replaced by the JS button.
    Array.prototype.forEach.call(toast.querySelectorAll('form'), function (f) { f.remove(); });
    if (!toastText.textContent.trim()) toast.hidden = true;

    // ------------------------------------------------------------------
    // Requests
    // ------------------------------------------------------------------

    function request(url, method, data) {
        var opts = {
            method: method,
            credentials: 'same-origin',
            headers: {
                'Accept': 'application/json',
                'X-CSRF-TOKEN': csrf,
                'X-Requested-With': 'XMLHttpRequest'
            }
        };
        if (data !== undefined) {
            opts.headers['Content-Type'] = 'application/json';
            opts.body = JSON.stringify(data);
        }
        return fetch(url, opts).then(function (res) {
            return res.json().catch(function () { return {}; }).then(function (body) {
                if (!res.ok) {
                    var msg = body.message || 'That did not save. Reload the page and try again.';
                    if (body.errors) {
                        var first = Object.keys(body.errors)[0];
                        if (first) msg = body.errors[first][0];
                    }
                    var err = new Error(msg);
                    err.status = res.status;
                    err.body = body;
                    throw err;
                }
                return body;
            });
        });
    }

    function formData(form) {
        var data = {};
        new FormData(form).forEach(function (value, key) {
            if (key === '_token' || key === '_method') return;
            data[key] = value;
        });
        return data;
    }

    function methodOf(form) {
        var m = form.querySelector('input[name="_method"]');
        return (m ? m.value : form.method || 'POST').toUpperCase();
    }

    // Re-render the workspace region, keeping focus where it was.
    // fallbackId is focused when focusId is gone or hidden (e.g. a ticked
    // to-do moved into the collapsed Done list). Resolves to true when
    // something was focused.
    function focusVisible(id) {
        if (!id) return false;
        var el = document.getElementById(id);
        if (el && el.offsetParent !== null) { el.focus(); return true; }
        return false;
    }

    function refresh(focusId, fallbackId) {
        var active = document.activeElement;
        var keep = focusId || (active && region.contains(active) ? active.id : null);

        var headers = { 'X-My-Work-Partial': '1', 'Accept': 'text/html' };
        if (onDashboard) headers['X-My-Work-Base'] = 'dashboard';

        return fetch(root.dataset.refreshUrl, { credentials: 'same-origin', headers: headers })
            .then(function (res) {
                if (!res.ok) throw new Error('refresh failed');
                return res.text();
            })
            .then(function (html) {
                region.innerHTML = html;
                return focusVisible(keep) || focusVisible(fallbackId);
            })
            .catch(function () {
                showToast('The list did not refresh. Reload the page to see the latest.', { error: true });
                return false;
            });
    }

    // ------------------------------------------------------------------
    // Status line
    // ------------------------------------------------------------------

    function showToast(message, options) {
        options = options || {};
        clearTimeout(toastTimer);
        toastText.textContent = message;
        if (live) {
            // Clear first so a repeated message is announced again.
            live.textContent = '';
            setTimeout(function () { live.textContent = message; }, 50);
        }
        toast.classList.toggle('is-error', !!options.error);
        toast.hidden = false;

        undoUrl = options.undoUrl || null;
        undoBtn.hidden = !undoUrl;
        if (undoUrl) undoBtn.focus({ preventScroll: true });

        toastTimer = setTimeout(function () {
            if (toast.contains(document.activeElement)) return; // keep while focused
            toast.hidden = true;
            undoUrl = null;
        }, undoUrl ? 10000 : 5000);
    }

    undoBtn.addEventListener('click', function () {
        if (!undoUrl) return;
        var url = undoUrl;
        undoUrl = null;
        undoBtn.hidden = true;
        request(url, 'POST').then(function () {
            showToast('Restored.');
            return refresh();
        }).catch(function (e) { showToast(e.message, { error: true }); });
    });

    // ------------------------------------------------------------------
    // Tabs (role=tablist; links work without JS)
    // These are the workspace's own view tabs ([data-mw-tab], inside the
    // region). The My Work page strip (My list / Assigned to me / Waiting
    // for my review, [data-my-work-tabs]) sits outside the region: it is
    // plain links between pages, never re-rendered by refresh() and never
    // handled here.
    // ------------------------------------------------------------------

    function selectView(view, opts) {
        opts = opts || {};
        var tabs = region.querySelectorAll('[data-mw-tab]');
        Array.prototype.forEach.call(tabs, function (tab) {
            var on = tab.dataset.mwTab === view;
            tab.setAttribute('aria-selected', on ? 'true' : 'false');
            tab.tabIndex = on ? 0 : -1;
            if (on && opts.focus) tab.focus();
        });
        Array.prototype.forEach.call(region.querySelectorAll('[data-mw-panel]'), function (panel) {
            panel.hidden = panel.dataset.mwPanel !== view;
        });

        var url = new URL(window.location.href);
        url.searchParams.delete('view');
        history.replaceState(null, '', url.pathname + url.search + url.hash);

        request(root.dataset.viewUrl, 'PATCH', { view: view }).catch(function () { /* preference only */ });
    }

    region.addEventListener('click', function (e) {
        var tab = e.target.closest('[data-mw-tab]');
        if (tab) {
            e.preventDefault();
            selectView(tab.dataset.mwTab);
            return;
        }

        var jump = e.target.closest('[data-mw-jump]');
        if (jump) {
            e.preventDefault();
            selectView(jump.dataset.mwJump);
            var target = document.getElementById(jump.dataset.mwTarget);
            if (target) {
                target.scrollIntoView({ block: 'start', behavior: 'smooth' });
                target.focus({ preventScroll: true });
            }
        }
    });

    region.addEventListener('keydown', function (e) {
        var tab = e.target.closest('[data-mw-tab]');
        if (!tab) return;
        var tabs = Array.prototype.slice.call(region.querySelectorAll('[data-mw-tab]'));
        var i = tabs.indexOf(tab);
        var next = null;
        if (e.key === 'ArrowRight') next = tabs[(i + 1) % tabs.length];
        if (e.key === 'ArrowLeft') next = tabs[(i - 1 + tabs.length) % tabs.length];
        if (e.key === 'Home') next = tabs[0];
        if (e.key === 'End') next = tabs[tabs.length - 1];
        if (e.key === ' ' || e.key === 'Enter') { e.preventDefault(); selectView(tab.dataset.mwTab); return; }
        if (next) {
            e.preventDefault();
            selectView(next.dataset.mwTab, { focus: true });
        }
    });

    // ------------------------------------------------------------------
    // Forms: quick add, toggle, delete, inline edit, notes
    // ------------------------------------------------------------------

    region.addEventListener('submit', function (e) {
        var form = e.target;

        if (form.matches('[data-mw-add]')) {
            e.preventDefault();
            var input = form.querySelector('input[name="body"]');
            if (!input.value.trim()) { input.focus(); return; }
            var data = formData(form);
            request(form.action, 'POST', data).then(function (res) {
                showToast(res.message || 'Added.');
                return refresh(input.id);
            }).catch(function (err) { showToast(err.message, { error: true }); });
            return;
        }

        if (form.matches('[data-mw-toggle]')) {
            e.preventDefault();
            var btn = form.querySelector('button');
            // Ticking moves the row into the collapsed Done list; keep focus
            // in the list by falling back to a neighbouring checkbox.
            var row = form.closest('.mw-row');
            var next = row && (row.nextElementSibling || row.previousElementSibling);
            var nextCheck = next && next.querySelector('.mw-check');
            var nextId = nextCheck ? nextCheck.id : null;
            request(form.action, 'PATCH').then(function (res) {
                showToast(res.message);
                return refresh(btn.id, nextId);
            }).catch(function (err) { showToast(err.message, { error: true }); });
            return;
        }

        if (form.matches('[data-mw-delete]')) {
            e.preventDefault();
            request(form.action, 'DELETE').then(function (res) {
                return refresh().then(function () {
                    showToast(res.message || 'Deleted.', { undoUrl: res.restore_url });
                });
            }).catch(function (err) { showToast(err.message, { error: true }); });
            return;
        }

        if (form.matches('[data-mw-edit-form]')) {
            e.preventDefault();
            var row = form.closest('.mw-row');
            request(form.action, 'PATCH', formData(form)).then(function () {
                showToast('Saved.');
                return refresh('mw-edit-' + row.dataset.id);
            }).catch(function (err) { showToast(err.message, { error: true }); });
            return;
        }

        if (form.matches('[data-mw-note-form]')) {
            e.preventDefault();
            var submitter = e.submitter;
            if (submitter && submitter.name === 'pinned') {
                notePatch(form, { pinned: submitter.value === '1' }, true, submitter.id);
            } else if (submitter && submitter.name === 'color') {
                notePatch(form, { color: submitter.value }, false);
                setNoteColor(form.closest('.mw-note'), submitter.value);
            } else {
                notePatch(form, formData(form), true);
            }
        }
    });

    // Inline edit for to-do rows.
    region.addEventListener('click', function (e) {
        var edit = e.target.closest('[data-mw-edit]');
        if (edit) {
            var row = edit.closest('.mw-row');
            var form = row.querySelector('[data-mw-edit-form]');
            row.classList.add('is-editing');
            form.hidden = false;
            var input = form.querySelector('input[name="body"]');
            input.focus();
            input.select();
            return;
        }
        var cancel = e.target.closest('[data-mw-edit-cancel]');
        if (cancel) closeEdit(cancel.closest('.mw-row'));
    });

    function closeEdit(row) {
        var form = row.querySelector('[data-mw-edit-form]');
        form.reset();
        form.hidden = true;
        row.classList.remove('is-editing');
        var btn = row.querySelector('[data-mw-edit]');
        if (btn) btn.focus();
    }

    region.addEventListener('keydown', function (e) {
        if (e.key !== 'Escape') return;
        var form = e.target.closest('[data-mw-edit-form]');
        if (form) { e.preventDefault(); closeEdit(form.closest('.mw-row')); return; }

        var details = e.target.closest('details[open]');
        if (details) {
            details.open = false;
            var summary = details.querySelector('summary');
            if (summary) summary.focus();
        }
    });

    // Notes: save text on blur, links on change.
    function notePatch(form, data, thenRefresh, focusId) {
        var note = form.closest('.mw-note');
        var saved = note.querySelector('[data-mw-saved]');
        if (saved) saved.textContent = 'Saving';
        return request(note.dataset.updateUrl, 'PATCH', data).then(function () {
            if (saved) saved.textContent = 'Saved';
            if (thenRefresh) return refresh(focusId);
        }).catch(function (err) {
            if (saved) saved.textContent = 'Not saved';
            showToast(err.message, { error: true });
        });
    }

    function setNoteColor(note, color) {
        ['manila', 'sage', 'sky', 'rose'].forEach(function (c) { note.classList.remove('mw-note--' + c); });
        note.classList.add('mw-note--' + color);
        Array.prototype.forEach.call(note.querySelectorAll('[data-mw-color]'), function (b) {
            b.setAttribute('aria-pressed', b.dataset.mwColor === color ? 'true' : 'false');
        });
    }

    region.addEventListener('focusin', function (e) {
        if (e.target.matches('[data-mw-note-body]')) e.target.dataset.original = e.target.value;
    });

    region.addEventListener('focusout', function (e) {
        var body = e.target;
        if (!body.matches('[data-mw-note-body]')) return;
        if (body.value === body.dataset.original) return;
        if (!body.value.trim()) {
            body.value = body.dataset.original;
            showToast('A note needs some text. Delete it instead if you no longer need it.', { error: true });
            return;
        }
        body.dataset.original = body.value;
        notePatch(body.form, { body: body.value }, false);
    });

    region.addEventListener('change', function (e) {
        var field = e.target;
        if (!field.matches('[data-mw-link-field]')) return;
        var data = {};
        data[field.name] = field.value === '' ? null : parseInt(field.value, 10);
        notePatch(field.form, data, true, field.id);
    });

    // Ctrl/Cmd+Enter in a note saves it.
    region.addEventListener('keydown', function (e) {
        if (e.key === 'Enter' && (e.ctrlKey || e.metaKey) && e.target.matches('[data-mw-note-body]')) {
            e.preventDefault();
            e.target.blur();
        }
    });

    // ------------------------------------------------------------------
    // Board: drag and drop + "Move to" menu
    // ------------------------------------------------------------------

    var dragged = null;
    var dropLine = document.createElement('li');
    dropLine.className = 'mw-drop-line';
    dropLine.setAttribute('aria-hidden', 'true');

    function boardMessage(text, isInfo) {
        var msg = region.querySelector('[data-mw-board-msg]');
        if (!msg) { showToast(text, { error: !isInfo }); return; }
        msg.textContent = text;
        msg.classList.toggle('is-info', !!isInfo);
        msg.hidden = false;
    }

    function clearBoardMessage() {
        var msg = region.querySelector('[data-mw-board-msg]');
        if (msg) msg.hidden = true;
    }

    function updateColumnCounts() {
        Array.prototype.forEach.call(region.querySelectorAll('.mw-col'), function (col) {
            var n = col.querySelectorAll('.mw-card').length;
            var count = col.querySelector('[data-mw-col-count]');
            var empty = col.querySelector('[data-mw-col-empty]');
            if (count) count.textContent = n;
            if (empty) empty.hidden = n > 0;
        });
    }

    function refuse(card, message) {
        boardMessage(message, false);
        card.classList.remove('is-refused');
        void card.offsetWidth; // restart animation
        card.classList.add('is-refused');
    }

    function columnLabel(key) {
        var h = region.querySelector('#mw-col-' + key);
        return h ? h.textContent.trim() : key;
    }

    // Move a card to a column at an index (null = top). Returns a promise.
    function moveCard(card, toColumn, beforeEl) {
        var list = region.querySelector('[data-mw-dropzone][data-column="' + toColumn + '"]');
        if (!list) return Promise.resolve();
        clearBoardMessage();

        var focusId = (card.querySelector('summary') || {}).id;

        if (card.dataset.kind === 'task') {
            if (card.dataset.column === toColumn) return Promise.resolve();
            return request(card.dataset.moveUrl, 'POST', { to: toColumn }).then(function (res) {
                if (res.action === 'open' && res.url) {
                    boardMessage(res.message, true);
                    window.location.assign(res.url);
                    return;
                }
                if (res.action === 'moved') {
                    showToast(res.message || 'Task moved.');
                    return refresh(focusId);
                }
            }).catch(function (err) {
                refuse(card, err.message);
            });
        }

        // Personal card: move now, then save the order of the target column.
        var fromColumn = card.dataset.column;
        if (beforeEl) list.insertBefore(card, beforeEl);
        else if (beforeEl === null && list.firstChild) list.insertBefore(card, list.querySelector('.mw-card'));
        else list.appendChild(card);
        card.dataset.column = toColumn;
        updateColumnCounts();

        var ids = Array.prototype.map.call(
            list.querySelectorAll('.mw-card[data-kind="todo"]'),
            function (c) { return parseInt(c.dataset.id, 10); }
        );

        return request(root.dataset.reorderUrl, 'POST', { ids: ids, status: toColumn }).then(function () {
            if (fromColumn !== toColumn) {
                showToast('Moved to ' + columnLabel(toColumn) + '.');
                return refresh(focusId);
            }
        }).catch(function (err) {
            showToast(err.message, { error: true });
            return refresh(focusId);
        });
    }

    // "Move to" menu (keyboard alternative)
    region.addEventListener('click', function (e) {
        var item = e.target.closest('[data-mw-move-to]');
        if (!item) return;
        var card = item.closest('.mw-card');
        var details = item.closest('details');
        if (details) {
            details.open = false;
            // Keep focus on the visible Move to button; a refused move is
            // read out from the role=alert message above the board.
            var summary = details.querySelector('summary');
            if (summary) summary.focus();
        }
        moveCard(card, item.dataset.mwMoveTo, null);
    });

    // Only one menu open at a time; click outside closes.
    document.addEventListener('click', function (e) {
        Array.prototype.forEach.call(region.querySelectorAll('details.mw-move[open], details.mw-note__link[open]'), function (d) {
            if (!d.contains(e.target)) d.open = false;
        });
    });

    region.addEventListener('dragstart', function (e) {
        var card = e.target.closest && e.target.closest('.mw-card');
        if (!card) return;
        dragged = card;
        card.classList.add('is-dragging');
        e.dataTransfer.effectAllowed = 'move';
        try { e.dataTransfer.setData('text/plain', card.dataset.kind + ':' + card.dataset.id); } catch (err) { /* IE */ }
    });

    region.addEventListener('dragend', function () {
        if (dragged) dragged.classList.remove('is-dragging');
        dragged = null;
        dropLine.remove();
        Array.prototype.forEach.call(region.querySelectorAll('.mw-col.is-over'), function (c) { c.classList.remove('is-over'); });
    });

    function cardAfter(list, y) {
        var cards = Array.prototype.filter.call(list.querySelectorAll('.mw-card'), function (c) { return c !== dragged; });
        for (var i = 0; i < cards.length; i++) {
            var box = cards[i].getBoundingClientRect();
            if (y < box.top + box.height / 2) return cards[i];
        }
        return undefined; // append
    }

    region.addEventListener('dragover', function (e) {
        if (!dragged) return;
        var col = e.target.closest('.mw-col');
        if (!col) return;
        e.preventDefault();
        e.dataTransfer.dropEffect = 'move';

        Array.prototype.forEach.call(region.querySelectorAll('.mw-col.is-over'), function (c) {
            if (c !== col) c.classList.remove('is-over');
        });
        col.classList.add('is-over');

        var list = col.querySelector('[data-mw-dropzone]');
        if (dragged.dataset.kind === 'todo') {
            var after = cardAfter(list, e.clientY);
            if (after) list.insertBefore(dropLine, after);
            else list.appendChild(dropLine);
        }
    });

    region.addEventListener('drop', function (e) {
        if (!dragged) return;
        var col = e.target.closest('.mw-col');
        if (!col) return;
        e.preventDefault();

        var card = dragged;
        var list = col.querySelector('[data-mw-dropzone]');
        var before = dropLine.parentNode === list ? dropLine.nextElementSibling : undefined;
        dropLine.remove();
        col.classList.remove('is-over');

        if (card.dataset.kind === 'todo') {
            moveCard(card, list.dataset.column, before || undefined);
        } else {
            moveCard(card, list.dataset.column, null);
        }
    });
})();
