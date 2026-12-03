{{--
    The fields of the Add / Edit office calendar entry dialogs
    (calendar-events/partials/dialogs). $dialog is the dialog id (also the
    id prefix and the _dialog value); old input and errors are shown only
    in the dialog that was submitted. $defaults holds the values of a fresh
    Add form. public/js/calendar-events.js hides the time boxes for all-day
    entries and shows the sector / division picker only when needed.
--}}
@php
    $isSubmitted = old('_dialog') === $dialog;
    $value = fn (string $name) => $isSubmitted ? old($name) : ($defaults[$name] ?? null);
    $allDay = $isSubmitted ? (bool) old('all_day') : (bool) ($defaults['all_day'] ?? true);
    $visibility = $value('visibility') ?: \App\Models\CalendarEvent::VISIBILITY_EVERYONE;
    $fieldError = fn (string $name) => $isSubmitted ? $errors->first($name) : null;
    $colorOptions = $colors;
    $timeFields = [
        'start' => ['Starts', 'start_date', 'start_time', true],
        'end' => ['Ends', 'end_date', 'end_time', false],
    ];
@endphp

@include('organizational-management.partials.field', ['dialog' => $dialog, 'name' => 'title', 'label' => 'Title', 'required' => true, 'value' => $value('title'), 'help' => 'For example: Independence Day, Division meeting, Deadline for budget proposals.', 'attrs' => ['maxlength' => 150, 'autocomplete' => 'off']])

<div class="cal-form__row">
    @include('organizational-management.partials.field', ['dialog' => $dialog, 'name' => 'category', 'label' => 'Kind of entry', 'type' => 'select', 'required' => true, 'value' => $value('category') ?: 'Event', 'options' => $categories, 'attrs' => ['data-native' => true, 'data-cal-category' => true]])
    @include('organizational-management.partials.field', ['dialog' => $dialog, 'name' => 'color', 'label' => 'Colour', 'type' => 'select', 'value' => $value('color'), 'options' => $colorOptions, 'empty' => 'Match the kind of entry', 'help' => 'Holidays are red, meetings blue, deadlines orange, trainings purple, events green.', 'attrs' => ['data-native' => true]])
</div>

{{-- A real checkbox with switch semantics: Space flips it and screen
     readers announce "All day, switch, on". No hidden "0" input: an
     unticked box simply sends nothing. --}}
<div class="field">
    <label class="calendar-task-toggle cal-form__switch" for="{{ $dialog }}-field-all-day">
        <input type="checkbox" id="{{ $dialog }}-field-all-day" name="all_day" value="1" role="switch" data-cal-all-day @checked($allDay)
               aria-describedby="{{ $dialog }}-field-all-day-help">
        <span class="calendar-toggle-slider" aria-hidden="true"></span>
        <span class="calendar-toggle-label">All day</span>
    </label>
    <p class="field-help" id="{{ $dialog }}-field-all-day-help">Switch off to set a start and end time.</p>
</div>

@foreach($timeFields as $key => [$legend, $dateName, $timeName, $dateRequired])
    @php
        $dateId = $dialog . '-field-' . str_replace('_', '-', $dateName);
        $timeId = $dialog . '-field-' . str_replace('_', '-', $timeName);
        $dateError = $fieldError($dateName);
        $timeError = $fieldError($timeName);
    @endphp
    <fieldset class="cal-form__when">
        <legend>{{ $legend }}@if($dateRequired)<span class="req" aria-hidden="true">*</span>@endif</legend>
        <div class="cal-form__row">
            <div class="field">
                <label for="{{ $dateId }}">Date</label>
                <input type="date" id="{{ $dateId }}" name="{{ $dateName }}" value="{{ $value($dateName) }}"
                       @if($dateRequired) required @endif
                       @if($dateError) aria-invalid="true" aria-describedby="{{ $dateId }}-error" @endif
                       @if(! $dateRequired) data-cal-end-date @else data-cal-start-date @endif>
                @if($dateError)
                    <p class="field-error" id="{{ $dateId }}-error"><x-icon concept="error" /> {{ $dateError }}</p>
                @endif
            </div>
            <div class="field" data-cal-timed @if($allDay) hidden @endif>
                <label for="{{ $timeId }}">Time</label>
                <input type="time" id="{{ $timeId }}" name="{{ $timeName }}" value="{{ $value($timeName) }}"
                       @if($timeError) aria-invalid="true" aria-describedby="{{ $timeId }}-error" @endif
                       @if($allDay) disabled @endif>
                @if($timeError)
                    <p class="field-error" id="{{ $timeId }}-error"><x-icon concept="error" /> {{ $timeError }}</p>
                @endif
            </div>
        </div>
        @unless($dateRequired)
            <p class="field-help">Leave the date empty for an entry that ends on the day it starts.</p>
        @endunless
    </fieldset>
@endforeach

@include('organizational-management.partials.field', ['dialog' => $dialog, 'name' => 'location', 'label' => 'Place', 'value' => $value('location'), 'help' => 'Optional. For example: Conference Room A, or Online.', 'attrs' => ['maxlength' => 255, 'autocomplete' => 'off']])

@php $visibilityError = $fieldError('visibility'); @endphp
<fieldset class="cal-form__visibility" @if($visibilityError) aria-describedby="{{ $dialog }}-field-visibility-error" @endif>
    <legend>Who sees it<span class="req" aria-hidden="true">*</span></legend>
    <div class="cal-form__choices">
        @foreach($visibilities as $key => $label)
            <label class="cal-form__choice">
                <input type="radio" name="visibility" value="{{ $key }}" data-cal-visibility @checked($visibility === $key)>
                <span>{{ $label }}</span>
            </label>
        @endforeach
    </div>
    @if($visibilityError)
        <p class="field-error" id="{{ $dialog }}-field-visibility-error"><x-icon concept="error" /> {{ $visibilityError }}</p>
    @endif
</fieldset>

<div data-cal-show="sector" @if($visibility !== 'sector') hidden @endif>
    @include('organizational-management.partials.field', ['dialog' => $dialog, 'name' => 'office_id', 'label' => 'Sector', 'type' => 'select', 'required' => true, 'value' => $value('office_id'), 'options' => $offices, 'empty' => 'Choose a sector', 'help' => 'Only people in this sector see the entry. Type to search.', 'attrs' => ['data-searchable' => true, 'disabled' => $visibility !== 'sector']])
</div>

<div data-cal-show="division" @if($visibility !== 'division') hidden @endif>
    @include('organizational-management.partials.field', ['dialog' => $dialog, 'name' => 'division_id', 'label' => 'Division', 'type' => 'select', 'required' => true, 'value' => $value('division_id'), 'options' => $divisions, 'empty' => 'Choose a division', 'help' => 'Only people in this division see the entry. Type to search.', 'attrs' => ['data-searchable' => true, 'disabled' => $visibility !== 'division']])
</div>

@include('organizational-management.partials.field', ['dialog' => $dialog, 'name' => 'description', 'label' => 'Notes', 'type' => 'textarea', 'value' => $value('description'), 'help' => 'Optional. Anything people should know, such as the agenda or what to bring.', 'attrs' => ['maxlength' => 2000]])
