/*
 * "Act as…" dialog (resources/views/partials/act-as-dialog.blade.php),
 * loaded by layouts/app only for administrators who may act as someone.
 *
 *   - The Role filter adds ?role={id} to the person search
 *     (select[data-act-as-user][data-remote], public/js/select.js reads
 *     data-remote on every search) and clears the current choice.
 *   - A Users row button ([data-modal-open="act-as-dialog"] with
 *     data-act-as-user / data-act-as-name / data-act-as-role) preselects
 *     that person.
 *   - The confirmation (public/js/dialog.js, data-confirm on the form)
 *     names the person: "You will see and act as Juan Dela Cruz (Staff)."
 *   - Submitting without a person shows a plain message instead.
 *
 * Text is set with textContent / option text only, never as HTML.
 */
(function () {
    'use strict';

    var form = document.querySelector('[data-act-as-form]');
    if (!form) return;

    var roleSelect = form.querySelector('[data-act-as-role]');
    var userSelect = form.querySelector('[data-act-as-user]');
    if (!userSelect) return;

    var baseUrl = userSelect.getAttribute('data-remote-base') || userSelect.getAttribute('data-remote');
    var DEFAULT_TEXT = form.getAttribute('data-confirm-text') || '';
    var known = {}; // id -> { name, role } for people preselected from a row

    function ts() {
        return userSelect.tomselect || null;
    }

    function remoteFor(roleId) {
        try {
            var url = new URL(baseUrl, window.location.href);
            if (roleId) {
                url.searchParams.set('role', roleId);
            } else {
                url.searchParams.delete('role');
            }
            return url.pathname + url.search;
        } catch (e) {
            return baseUrl;
        }
    }

    function selected() {
        var id = userSelect.value;
        if (!id) return null;

        if (known[id]) return known[id];

        var name = '';
        var role = '';
        var tom = ts();
        if (tom && tom.options[id]) {
            name = tom.options[id].text || '';
            // Lookup rows: "sub" is "Role · Division".
            role = String(tom.options[id].sub || '').split(' · ')[0];
        } else {
            var option = userSelect.querySelector('option[value="' + CSS.escape(id) + '"]');
            name = option ? option.textContent : '';
        }

        return { name: name, role: role };
    }

    function updateConfirm() {
        var person = selected();
        if (!person || !person.name) {
            form.setAttribute('data-confirm-text', DEFAULT_TEXT);
            return;
        }
        form.setAttribute('data-confirm-text',
            'You will see and act as ' + person.name + (person.role ? ' (' + person.role + ')' : '') + '.');
    }

    function clearPerson() {
        var tom = ts();
        if (tom) {
            tom.clear(true);
            tom.clearOptions();
            // Tom Select remembers searches it already ran; a new role
            // must search again.
            tom.loadedSearches = {};
        }
        Array.prototype.slice.call(userSelect.options).forEach(function (option) {
            if (option.value !== '') option.remove();
        });
        userSelect.value = '';
        updateConfirm();
    }

    function choose(id, name, role) {
        if (!id) return;
        known[id] = { name: name || '', role: role || '' };

        var tom = ts();
        if (tom) {
            tom.addOption({ id: String(id), text: name || '', sub: role || '' });
            tom.setValue(String(id), true);
        } else {
            var option = userSelect.querySelector('option[value="' + CSS.escape(String(id)) + '"]');
            if (!option) {
                option = document.createElement('option');
                option.value = String(id);
                option.textContent = name || '';
                userSelect.appendChild(option);
            }
            userSelect.value = String(id);
        }
        updateConfirm();
    }

    if (roleSelect) {
        roleSelect.addEventListener('change', function () {
            userSelect.setAttribute('data-remote', remoteFor(roleSelect.value));
            clearPerson();
        });
    }

    userSelect.addEventListener('change', updateConfirm);

    // Opened from a Users row: preselect that person; from the user menu: start empty.
    document.addEventListener('click', function (event) {
        var opener = event.target.closest ? event.target.closest('[data-modal-open="act-as-dialog"]') : null;
        if (!opener) return;

        if (roleSelect) {
            roleSelect.value = '';
            userSelect.setAttribute('data-remote', remoteFor(''));
        }
        clearPerson();

        var id = opener.getAttribute('data-act-as-user');
        if (id) {
            choose(id, opener.getAttribute('data-act-as-name'), opener.getAttribute('data-act-as-role'));
        }
    }, true);

    // No person yet: say so. Checked on the submit button's click (which
    // comes before the submit event that public/js/dialog.js turns into
    // the confirmation); the button sits in the dialog footer (form=…).
    document.addEventListener('click', function (event) {
        var button = event.target instanceof Element ? event.target.closest('button[type="submit"], input[type="submit"]') : null;
        if (!button || button.form !== form) return;

        if (userSelect.value) {
            updateConfirm();
            return;
        }
        event.preventDefault();
        event.stopImmediatePropagation();

        if (window.BroDialog && typeof window.BroDialog.alert === 'function') {
            window.BroDialog.alert({
                title: 'Choose a person',
                text: 'Type part of a name or employee no. in "Person", then pick someone from the list.',
                tone: 'info'
            }).then(function () {
                var tom = ts();
                if (tom) { tom.focus(); } else { userSelect.focus(); }
            });
        } else {
            var tom = ts();
            if (tom) { tom.focus(); } else { userSelect.focus(); }
        }
    }, true);
})();
