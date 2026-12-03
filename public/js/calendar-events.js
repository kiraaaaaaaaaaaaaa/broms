/*
 * calendar-events.js: office calendar entries (plan Step 18). Loaded by
 * calendar-events/partials/dialogs (Add / Edit dialogs, managers only) and
 * by the Calendar page (details dialog, everyone).
 *
 * Add / Edit form (<form data-cal-form>):
 *   [data-cal-all-day]      the All day switch: hides and disables the
 *                           time boxes ([data-cal-timed]) when on;
 *   [data-cal-visibility]   Who sees it radios: shows and enables only the
 *                           matching picker ([data-cal-show="sector"|"division"]);
 *   [data-cal-start-date]   the end date may not be before it (min).
 *   Re-synced after record-dialog.js fills the Edit form.
 *
 * window.BroCalendarEntries
 *   .openAdd({ startDate, endDate, startTime, endTime, allDay })
 *       fresh Add form for a clicked date, opened through the page's
 *       "Add calendar entry" button (focus returns there);
 *   .fillDetails(event)
 *       fills #calendar-event-details from a FullCalendar event of kind
 *       "office" (the event element carries data-modal-open, so <x-modal>
 *       opens the dialog and returns focus to the event afterwards).
 *
 * Everything is written with textContent / setAttribute, never as HTML.
 */
(function () {
    'use strict';

    if (window.BroCalendarEntries) return;

    function setDisabled(control, disabled) {
        control.disabled = disabled;
        if (control.tomselect) {
            if (disabled) {
                control.tomselect.disable();
            } else {
                control.tomselect.enable();
            }
        }
    }

    function sync(form) {
        if (!form) return;

        var allDay = form.querySelector('[data-cal-all-day]');
        var isAllDay = !allDay || allDay.checked;
        form.querySelectorAll('[data-cal-timed]').forEach(function (box) {
            box.hidden = isAllDay;
            box.querySelectorAll('input').forEach(function (input) { setDisabled(input, isAllDay); });
        });

        var chosen = form.querySelector('[data-cal-visibility]:checked');
        var visibility = chosen ? chosen.value : 'everyone';
        form.querySelectorAll('[data-cal-show]').forEach(function (box) {
            var show = box.getAttribute('data-cal-show') === visibility;
            box.hidden = !show;
            box.querySelectorAll('select, input').forEach(function (control) { setDisabled(control, !show); });
        });

        var start = form.querySelector('[data-cal-start-date]');
        var end = form.querySelector('[data-cal-end-date]');
        if (start && end) {
            if (start.value) {
                end.setAttribute('min', start.value);
            } else {
                end.removeAttribute('min');
            }
        }

        if (window.BroSelect && typeof window.BroSelect.sync === 'function') {
            window.BroSelect.sync(form);
        }
    }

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

    function setField(form, name, value) {
        var field = form.elements.namedItem(name);
        if (field && 'value' in field) field.value = value || '';
    }

    document.addEventListener('change', function (event) {
        var form = event.target.closest && event.target.closest('form[data-cal-form]');
        if (!form) return;
        if (event.target.matches('[data-cal-all-day], [data-cal-visibility], [data-cal-start-date]')) {
            sync(form);
        }
    });

    // After record-dialog.js (capture phase) has filled the Edit form.
    document.addEventListener('click', function (event) {
        var opener = event.target.closest('[data-modal-open]');
        if (!opener) return;
        var dialog = document.getElementById(opener.getAttribute('data-modal-open'));
        var form = dialog && dialog.querySelector('form[data-cal-form]');
        if (form) {
            sync(form);
            window.setTimeout(function () { sync(form); }, 0);
        }
    });

    function init() {
        document.querySelectorAll('form[data-cal-form]').forEach(sync);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }

    /* ---------------- Add from a clicked date ---------------- */

    function openAdd(values) {
        var opener = document.querySelector('[data-modal-open="add-calendar-event"]');
        var dialog = document.getElementById('add-calendar-event');
        var form = dialog && dialog.querySelector('form[data-cal-form]');
        if (!opener || !form) return;

        values = values || {};
        form.reset();
        clearErrors(form);
        setField(form, 'start_date', values.startDate);
        setField(form, 'end_date', values.endDate && values.endDate !== values.startDate ? values.endDate : '');
        setField(form, 'start_time', values.startTime);
        setField(form, 'end_time', values.endTime);

        var allDay = form.querySelector('[data-cal-all-day]');
        if (allDay) allDay.checked = values.allDay !== false;
        sync(form);

        opener.click();
    }

    /* ---------------- Details dialog ---------------- */

    function fillDetails(event) {
        var dialog = document.getElementById('calendar-event-details');
        if (!dialog || !event) return;

        var props = event.extendedProps || {};
        var values = {
            title: event.title,
            when: props.when,
            category: props.category,
            location: props.location,
            visibility: props.visibility,
            description: props.description
        };

        Object.keys(values).forEach(function (key) {
            var target = dialog.querySelector('[data-detail="' + key + '"]');
            if (!target) return;
            target.textContent = values[key] || '';
            var row = target.closest('[data-detail-row]');
            if (row) row.hidden = !values[key];
        });

        var swatch = dialog.querySelector('[data-detail-swatch]');
        if (swatch) {
            swatch.className = 'calendar-swatch calendar-event--' + (props.color || 'gray');
        }

        var manage = props.manage || null;
        var actions = dialog.querySelector('[data-detail-manage]');
        if (actions) {
            actions.hidden = !manage;
        }
        if (!manage) return;

        var edit = dialog.querySelector('[data-detail-edit]');
        if (edit) {
            edit.setAttribute('data-action', manage.update);
            edit.setAttribute('data-record', JSON.stringify(manage.record || {}));
        }

        var remove = dialog.querySelector('[data-detail-delete]');
        if (remove) {
            remove.setAttribute('action', manage.destroy);
            remove.setAttribute('data-confirm-title', 'Delete ' + event.title + '?');
        }
    }

    window.BroCalendarEntries = {
        openAdd: openAdd,
        fillDetails: fillDetails,
        sync: sync
    };
})();
