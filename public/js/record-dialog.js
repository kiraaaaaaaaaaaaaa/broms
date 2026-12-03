/*
 * record-dialog.js: fills a shared Edit dialog from the row that opened it.
 * Used by the admin and configuration modules together with <x-modal>;
 * loaded by <x-record-dialog-script /> (once per page).
 *
 * Row button:
 *     <button type="button" class="btn btn--sm"
 *             data-modal-open="edit-fund-source"
 *             data-action="{{ route('fund-sources.update', $fundSource) }}"
 *             data-record='@json([...])'>Edit</button>
 *
 * Dialog form: <form data-record-form ...> inside <x-modal id="edit-fund-source">.
 *
 * On click (capture phase, so it runs before <x-modal> focuses the first
 * field) the form action is set from data-action, every named field whose
 * name (without "[]") is a key of data-record is filled, other visible
 * fields are cleared, and validation errors from an earlier submit are
 * removed. An element with [data-record-label] gets record._label (as
 * text, never HTML). Searchable dropdowns (select.js) re-sync afterwards.
 */
(function () {
    if (window.__broRecordDialogBound) return;
    window.__broRecordDialogBound = true;

    var SKIP = ['_token', '_method', '_dialog'];

    function clearErrors(form) {
        form.querySelectorAll('.field-error').forEach(function (el) { el.remove(); });
        form.querySelectorAll('[aria-invalid]').forEach(function (el) {
            el.removeAttribute('aria-invalid');
            var ids = (el.getAttribute('aria-describedby') || '').split(/\s+/).filter(function (id) {
                return id && !/-error$/.test(id);
            });
            if (ids.length) {
                el.setAttribute('aria-describedby', ids.join(' '));
            } else {
                el.removeAttribute('aria-describedby');
            }
        });
    }

    function fill(form, record) {
        Array.prototype.forEach.call(form.elements, function (el) {
            if (!el.name || SKIP.indexOf(el.name) !== -1) return;
            var key = el.name.replace(/\[\]$/, '');
            var has = Object.prototype.hasOwnProperty.call(record, key);
            var value = has ? record[key] : null;

            if (el.type === 'checkbox' || el.type === 'radio') {
                if (Array.isArray(value)) {
                    el.checked = value.map(String).indexOf(el.value) !== -1;
                } else if (has) {
                    el.checked = el.type === 'checkbox' && el.value === '1'
                        ? Boolean(value) && value !== '0'
                        : String(value) === el.value;
                } else {
                    el.checked = false;
                }
                return;
            }

            if (el.type === 'hidden' && !has) return;
            if (el.type === 'file' || el.type === 'submit' || el.type === 'button') return;

            el.value = value === null || value === undefined ? '' : String(value);
        });
    }

    document.addEventListener('click', function (event) {
        var button = event.target.closest('[data-record][data-modal-open]');
        if (!button) return;

        var dialog = document.getElementById(button.getAttribute('data-modal-open'));
        var form = dialog && dialog.querySelector('form[data-record-form]');
        if (!form) return;

        var record;
        try {
            record = JSON.parse(button.getAttribute('data-record') || '{}');
        } catch (error) {
            return;
        }

        if (button.getAttribute('data-action')) {
            form.setAttribute('action', button.getAttribute('data-action'));
        }

        clearErrors(form);
        fill(form, record);

        var label = dialog.querySelector('[data-record-label]');
        if (label && record._label) {
            label.textContent = record._label;
        }
    }, true);
})();
