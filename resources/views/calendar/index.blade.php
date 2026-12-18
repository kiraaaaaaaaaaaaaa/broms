@extends('layouts.app')

@section('title', 'Calendar')
@section('page-title', 'Calendar')

{{-- Field errors are shown inside the entry dialog that was submitted. --}}
@if($canManageEntries)
    @section('flash_summary', 'off')
@endif

@push('styles')
<link rel="stylesheet" href="{{ asset('css/calendar-events.css') }}?v={{ @filemtime(public_path('css/calendar-events.css')) }}">
@if($canManageEntries)
<link rel="stylesheet" href="{{ asset('css/admin-ui.css') }}?v={{ @filemtime(public_path('css/admin-ui.css')) }}">
@endif
@endpush

@section('content')

<div class="page-container calendar-page">

    <x-page-header title="Activities and tasks by date">
        <x-slot:meta>
            <ul class="page-meta">
                <li>Showing <strong>{{ $scopeLabel }}</strong></li>
            </ul>
        </x-slot:meta>
        @if($showsActivities || $canManageEntries)
            <x-slot:actions>
                @if($showsActivities)
                    <a href="{{ route('activities.index') }}" class="btn btn--secondary"><x-icon concept="activities" /> Activity list</a>
                @endif
                @if($canManageEntries)
                    <a href="{{ route('calendar-entries.index') }}" class="btn btn--secondary"><x-icon concept="calendar" /> Office calendar entries</a>
                    <button type="button" class="btn btn--primary" data-modal-open="add-calendar-event">
                        <x-icon concept="add" /> Add calendar entry
                    </button>
                @endif
            </x-slot:actions>
        @endif
    </x-page-header>

    {{-- LEGEND AND FILTERS: each switch shows its colour, so the switches
         are the legend. Real checkboxes with switch semantics: Tab reaches
         them, Space flips them, and screen readers announce "Show tasks,
         switch, on". Choices are remembered in this browser. --}}
    <div class="calendar-toolbar-options">
        <fieldset class="calendar-filters">
            <legend class="calendar-filters__legend">Show on the calendar</legend>
            <div class="calendar-filters__items">

            @if($showsActivities)
                <label class="calendar-task-toggle">
                    <input type="checkbox" id="toggle-activities" role="switch" checked data-calendar-filter="activities">
                    <span class="calendar-toggle-slider" aria-hidden="true"></span>
                    <span class="calendar-legend-color activity-color" aria-hidden="true"></span>
                    <span class="calendar-toggle-label">Show activities</span>
                </label>
            @endif

            <label class="calendar-task-toggle">
                <input type="checkbox" id="toggle-tasks" role="switch" checked data-calendar-filter="tasks">
                <span class="calendar-toggle-slider" aria-hidden="true"></span>
                <span class="calendar-legend-color task-color" aria-hidden="true"></span>
                <span class="calendar-toggle-label">Show tasks</span>
            </label>

            <label class="calendar-task-toggle">
                <input type="checkbox" id="toggle-office" role="switch" checked data-calendar-filter="office"
                       aria-describedby="calendar-office-legend">
                <span class="calendar-toggle-slider" aria-hidden="true"></span>
                <span class="calendar-legend-color calendar-swatch calendar-event--blue" aria-hidden="true"></span>
                <span class="calendar-toggle-label">Show office events</span>
            </label>

             <label class="calendar-task-toggle">
                <input type="checkbox" id="filter-holidays" role="switch" checked data-calendar-filter="holidays"
                       aria-describedby="calendar-holiday-legend">
                <span class="calendar-toggle-slider" aria-hidden="true"></span>
                <span class="calendar-legend-color calendar-swatch calendar-event--red" aria-hidden="true"></span>
                <span class="calendar-toggle-label">Show holidays</span>
            </label>

            
            </div>
        </fieldset>

        <p class="calendar-palette" id="calendar-office-legend">
            <span class="visually-hidden">Office event colours:</span>
            @foreach(\App\Models\CalendarEvent::CATEGORY_COLORS as $categoryName => $colorKey)
                <span class="calendar-palette__item"><span class="calendar-swatch calendar-event--{{ $colorKey }}" aria-hidden="true"></span>{{ $categoryName }}</span>
            @endforeach
        </p>
    </div>

    {{-- Shown when /calendar/events fails; replaces the old alert(). --}}
    <div class="calendar-load-error" id="calendar-load-error" role="alert" hidden>
        <span>The calendar could not load its entries. Check your connection, then try again.</span>
        <button type="button" id="calendar-retry" class="btn btn--secondary btn--sm"><x-icon concept="refresh" /> Try again</button>
    </div>

    @if($canManageEntries)
        <p class="calendar-manage-hint">
            <x-icon concept="info" />
            Click a date to add an office entry on that day. Drag an office entry to move it, or drag its edge to change how long it lasts.
        </p>
    @endif

    {{-- CALENDAR --}}
    <section class="calendar-content-card" aria-label="Activity, task and office event calendar">
        <div id="bro360-calendar"></div>
    </section>

</div>

{{-- Office entry details: filled by calendar-events.js from the clicked
     event (text only), opened by <x-modal> (the event element carries
     data-modal-open). --}}
<x-modal id="calendar-event-details" title="Office calendar entry" size="sm">
    <div class="cal-details">
        <p class="cal-details__title"><span class="calendar-swatch" data-detail-swatch aria-hidden="true"></span><strong data-detail="title"></strong></p>
        <dl class="cal-details__list">
            <div data-detail-row><dt>When</dt><dd data-detail="when"></dd></div>
            <div data-detail-row><dt>Kind</dt><dd data-detail="category"></dd></div>
            <div data-detail-row><dt>Place</dt><dd data-detail="location"></dd></div>
            <div data-detail-row><dt>Who sees it</dt><dd data-detail="visibility"></dd></div>
            <div data-detail-row><dt>Notes</dt><dd data-detail="description" class="cal-details__notes"></dd></div>
        </dl>
    </div>
    <x-slot:footer>
        @if($canManageEntries)
            <div class="btn-row cal-details__manage" data-detail-manage hidden>
                <x-confirm :action="route('calendar-entries.index')" method="DELETE"
                           label="Delete" icon="delete" size="md"
                           confirm-label="Delete this calendar entry?"
                           description="It disappears from the calendar for everyone."
                           data-detail-delete>
                    <input type="hidden" name="_from" value="calendar">
                </x-confirm>
                <button type="button" class="btn btn--secondary" data-modal-open="edit-calendar-event" data-detail-edit
                        data-action="" data-record="{}">
                    <x-icon concept="edit" /> Edit
                </button>
            </div>
        @endif
        <button type="button" class="btn btn--primary" data-modal-close>Close</button>
    </x-slot:footer>
</x-modal>

@if($canManageEntries)
    @include('calendar-events.partials.dialogs', [
        'from' => 'calendar',
    ])
@endif

@endsection

@push('scripts')
{{-- FullCalendar 6 (npm devDependency, self-hosted: the office LAN may be
     offline). Version 6 injects its own styles, so there is no stylesheet. --}}
<script src="{{ asset('vendor/fullcalendar/index.global.min.js') }}?v={{ @filemtime(public_path('vendor/fullcalendar/index.global.min.js')) }}"></script>
@unless($canManageEntries)
<script src="{{ asset('js/calendar-events.js') }}?v={{ @filemtime(public_path('js/calendar-events.js')) }}"></script>
@endunless

<script>
// One FullCalendar instance. The "Show …" switches ask the server to
// include or leave out activities, tasks and office events (activities=,
// tasks=, office= 1/0) and are remembered per browser. The view and date
// live in the URL (?view=&date=), so Back, refresh and shared links reopen
// the same month or week. People who manage the calendar can click a date
// to add an office entry and drag / resize office entries; the server
// checks calendar.manage on every change.
document.addEventListener('DOMContentLoaded', function () {
    var calendarElement = document.getElementById('bro360-calendar');
    var card = calendarElement.closest('.calendar-content-card');
    var errorRow = document.getElementById('calendar-load-error');
    var retry = document.getElementById('calendar-retry');
    var canManage = @json($canManageEntries);
    var csrfMeta = document.querySelector('meta[name="csrf-token"]');
    var filters = Array.prototype.slice.call(document.querySelectorAll('[data-calendar-filter]'));
    var storageKeys = {
        tasks: 'bro360.calendar.showTasks',
        activities: 'bro360.calendar.showActivities',
        office: 'bro360.calendar.showOffice',
        holidays: 'bro360.calendar.showHolidays'
    };

    filters.forEach(function (input) {
        try {
            if (window.localStorage.getItem(storageKeys[input.getAttribute('data-calendar-filter')]) === '0') {
                input.checked = false;
            }
        } catch (e) { /* storage blocked: keep the default */ }
    });

    function isoDate(d) {
        var m = String(d.getMonth() + 1).padStart(2, '0');
        var day = String(d.getDate()).padStart(2, '0');
        return d.getFullYear() + '-' + m + '-' + day;
    }

    function hhmm(d) {
        return String(d.getHours()).padStart(2, '0') + ':' + String(d.getMinutes()).padStart(2, '0');
    }

    function toast(message, tone) {
        if (window.BroDialog && typeof window.BroDialog.toast === 'function') {
            window.BroDialog.toast(message, tone);
        }
    }

    function firstError(data) {
        if (data && data.errors) {
            var keys = Object.keys(data.errors);
            if (keys.length && data.errors[keys[0]].length) return data.errors[keys[0]][0];
        }
        return (data && data.message) || 'The entry could not be moved. Reload the page and try again.';
    }

    // Tooltip and screen-reader label of an entry ("Office event (Holiday):
    // Independence Day, 20 Nov 2026 (all day)").
    function eventLabel(event) {
        var props = event.extendedProps;
        var extra = props.pap || props.category;
        var label = props.type + (extra ? ' (' + extra + ')' : '') + ': ' + event.title;
        if (props.kind === 'office' && props.when) {
            label += ', ' + props.when;
        }
        return label;
    }

    // eventDidMount runs only once per element, so after a move the label
    // is refreshed here on every element showing that entry.
    function relabel(event) {
        if (!event.id) return;
        var label = eventLabel(event);
        var selector = '[data-event-id="' + (window.CSS && CSS.escape ? CSS.escape(event.id) : String(event.id).replace(/"/g, '\\"')) + '"]';
        Array.prototype.forEach.call(calendarElement.querySelectorAll(selector), function (element) {
            element.setAttribute('title', label);
            element.setAttribute('aria-label', label);
        });
    }

    // Drag or resize of an office entry (managers only; others cannot drag).
    function reschedule(info) {
        var manage = info.event.extendedProps.manage;
        if (!manage || !manage.reschedule) {
            info.revert();
            return;
        }

        fetch(manage.reschedule, {
            method: 'PATCH',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': csrfMeta ? csrfMeta.content : ''
            },
            body: JSON.stringify({
                start: info.event.startStr,
                end: info.event.endStr || null,
                all_day: info.event.allDay
            })
        }).then(function (response) {
            return response.json().catch(function () { return {}; }).then(function (data) {
                if (!response.ok) throw new Error(firstError(data));
                return data;
            });
        }).then(function (data) {
            if (data.event && data.event.extendedProps) {
                info.event.setExtendedProp('when', data.event.extendedProps.when);
                info.event.setExtendedProp('manage', data.event.extendedProps.manage);
            }
            relabel(info.event);
            toast(data.message || 'Entry moved.', 'success');
        }).catch(function (error) {
            info.revert();
            relabel(info.event);
            toast(error.message || 'The entry could not be moved. Reload the page and try again.', 'error');
        });
    }

    var initialDate = @json($initialDate);
    var eventsUrl = @json(route('calendar.events'));

    var calendar = new FullCalendar.Calendar(calendarElement, {
        initialView: @json($initialView),
        initialDate: initialDate || undefined,
        headerToolbar: {
            left: 'prev,next today',
            center: 'title',
            right: 'dayGridMonth,timeGridWeek,listMonth'
        },
        buttonText: { listMonth: 'list' },
        height: 'auto',
        eventDisplay: 'block',
        dayMaxEvents: true,
        navLinks: true,
        nowIndicator: true,
        // Only office entries the viewer manages are draggable (the feed
        // sets editable per event); activities and tasks never move here.
        editable: false,

        // Own fetch (not FullCalendar's url source) so the request is marked
        // as XMLHttpRequest: the server then does not remember the JSON feed
        // as the "previous page" that a save would send the browser back to.
        events: function (fetchInfo, success, failure) {
            var params = new URLSearchParams();
            params.set('start', fetchInfo.startStr);
            params.set('end', fetchInfo.endStr);
            filters.forEach(function (input) {
                params.set(input.getAttribute('data-calendar-filter'), input.checked ? '1' : '0');
            });

            fetch(eventsUrl + (eventsUrl.indexOf('?') === -1 ? '?' : '&') + params.toString(), {
                method: 'GET',
                credentials: 'same-origin',
                headers: {
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest'
                }
            }).then(function (response) {
                if (!response.ok) throw new Error('HTTP ' + response.status);
                return response.json();
            }).then(function (data) {
                errorRow.hidden = true;
                success(data);
            }).catch(function (error) {
                errorRow.hidden = false;
                failure(error);
            });
        },

        // Keep ?view=&date= in step with what is on screen. replaceState: the
        // prev/next buttons do not pile up history entries.
        datesSet: function (info) {
            try {
                var url = new URL(window.location.href);
                // Month views report the first visible day; keep the 1st of
                // the month so the link names the month shown.
                var anchor = info.view.currentStart;
                url.searchParams.set('view', info.view.type);
                url.searchParams.set('date', isoDate(anchor));
                if (url.href !== window.location.href) {
                    window.history.replaceState(null, '', url.href);
                }
            } catch (e) { /* old browser: the URL just stays as it was */ }
        },

        loading: function (isLoading) {
            card.setAttribute('aria-busy', isLoading ? 'true' : 'false');
        },

        dateClick: canManage ? function (info) {
            if (!window.BroCalendarEntries) return;
            var timed = !info.allDay;
            var end = timed ? new Date(info.date.getTime() + 60 * 60 * 1000) : null;
            window.BroCalendarEntries.openAdd({
                startDate: isoDate(info.date),
                endDate: end ? isoDate(end) : '',
                startTime: timed ? hhmm(info.date) : '',
                endTime: end ? hhmm(end) : '',
                allDay: !timed
            });
        } : undefined,

        eventDrop: reschedule,
        eventResize: reschedule,

        eventClick: function (info) {
            if (info.event.extendedProps.kind !== 'office') return;
            // No page of its own: the modal script opens the details dialog
            // (data-modal-open on the element) after this fills it.
            info.jsEvent.preventDefault();
            if (window.BroCalendarEntries) {
                window.BroCalendarEntries.fillDetails(info.event);
            }
        },

        eventDidMount: function (info) {
            var props = info.event.extendedProps;
            var label = eventLabel(info.event);
            info.el.setAttribute('title', label);
            info.el.setAttribute('aria-label', label);
            if (info.event.id) info.el.setAttribute('data-event-id', info.event.id);

            if (props.kind === 'office') {
                info.el.setAttribute('data-modal-open', 'calendar-event-details');
                info.el.setAttribute('aria-haspopup', 'dialog');
                if (!info.el.hasAttribute('href')) {
                    info.el.setAttribute('role', 'button');
                    info.el.setAttribute('tabindex', '0');
                    info.el.addEventListener('keydown', function (event) {
                        if (event.key === 'Enter' || event.key === ' ') {
                            event.preventDefault();
                            info.el.click();
                        }
                    });
                }
            }
        }
    });

    calendar.render();

    filters.forEach(function (input) {
        input.addEventListener('change', function () {
            try {
                window.localStorage.setItem(storageKeys[input.getAttribute('data-calendar-filter')], input.checked ? '1' : '0');
            } catch (e) { /* ignore */ }
            calendar.refetchEvents();
        });
    });

    retry.addEventListener('click', function () {
        errorRow.hidden = true;
        calendar.refetchEvents();
    });
});
</script>
@endpush
