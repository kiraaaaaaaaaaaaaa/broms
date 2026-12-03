{{--
    Add and Edit office calendar entry dialogs, shared by the Calendar page
    and Settings > Setup > Office calendar. Only rendered for people with
    calendar.manage.

    @include('calendar-events.partials.dialogs', [
        'from' => 'calendar' | 'list',   // where a save returns to
        ...CalendarEventController::formOptions(),
    ])

    Any element with data-modal-open="add-calendar-event" opens a fresh Add
    form; row / popover buttons with data-modal-open="edit-calendar-event",
    data-action and data-record fill the Edit form (record-dialog.js).
    public/js/calendar-events.js runs the all-day switch and the "Who sees
    it" pickers.
--}}
@php
    $editing = old('_dialog') === 'edit-calendar-event' && old('calendar_event_id');
    $editAction = $editing
        ? route('calendar-entries.update', (int) old('calendar_event_id'))
        : route('calendar-entries.index');
    $addDefaults = [
        'start_date' => today()->toDateString(),
        'all_day' => true,
        'category' => 'Event',
        'visibility' => \App\Models\CalendarEvent::VISIBILITY_EVERYONE,
    ];
    $dialogs = [
        'add-calendar-event' => ['Add calendar entry', route('calendar-entries.store'), null, 'Save entry'],
        'edit-calendar-event' => ['Edit calendar entry', $editAction, 'PUT', 'Save changes'],
    ];
@endphp

@foreach($dialogs as $dialogId => [$dialogTitle, $dialogAction, $dialogMethod, $submitLabel])
    <x-modal :id="$dialogId" :title="$dialogTitle"
             description="Holidays, meetings, deadlines and other dates for the office calendar."
             :open="$dialogMethod ? (bool) $editing : old('_dialog') === $dialogId">
        <form method="POST" action="{{ $dialogAction }}" id="{{ $dialogId }}-form" class="dialog-form cal-form"
              data-cal-form @if($dialogMethod) data-record-form @endif>
            @csrf
            @if($dialogMethod)
                @method('PUT')
                <input type="hidden" name="calendar_event_id" value="{{ old('calendar_event_id') }}">
            @endif
            <input type="hidden" name="_dialog" value="{{ $dialogId }}">
            <input type="hidden" name="_from" value="{{ $from }}">
            @if($dialogMethod)
                <p class="cal-form__editing">Editing <strong data-record-label>{{ $editing ? old('title') : '' }}</strong></p>
            @endif

            @include('calendar-events.partials.form', [
                'dialog' => $dialogId,
                'defaults' => $dialogMethod ? [] : $addDefaults,
            ])
        </form>
        <x-slot:footer>
            <button type="button" class="btn btn--secondary" data-modal-close>Cancel</button>
            <button type="submit" class="btn btn--primary" form="{{ $dialogId }}-form"><x-icon concept="save" /> {{ $submitLabel }}</button>
        </x-slot:footer>
    </x-modal>
@endforeach

<x-record-dialog-script />
@once
<script src="{{ asset('js/calendar-events.js') }}?v={{ @filemtime(public_path('js/calendar-events.js')) }}" defer></script>
@endonce
