{{--
    Activity fields shared by activities/create and activities/edit.
    Expects: $paps (manageable PAPs), $users, $scopeLabel, $papScopeHint,
             $activity (PapActivity|null), $selectedPapId (create: the
             ?pap_id= context).
--}}
@php
    $activity = $activity ?? null;
    $value = fn (string $field, $default = null) => old($field, $activity
        ? ($activity->{$field} instanceof \Carbon\CarbonInterface ? $activity->{$field}->format('Y-m-d') : $activity->{$field})
        : $default);
    $describedBy = function (string $field, ?string $help = null) use ($errors) {
        $ids = array_filter([$help, $errors->has($field) ? 'activity-' . $field . '-error' : null]);

        return $ids ? 'aria-describedby="' . e(implode(' ', $ids)) . '"' : '';
    };
    $quarterValue = ltrim((string) $value('quarter'), 'Qq');
    $quarters = ['1' => 'Q1, January to March', '2' => 'Q2, April to June', '3' => 'Q3, July to September', '4' => 'Q4, October to December'];
@endphp

<x-panel title="Activity details" :level="2">
    <div class="field-grid">
        <div class="field">
            <label for="activity-pap_id">PAP<span class="req" aria-hidden="true">*</span></label>
            <select name="pap_id" id="activity-pap_id" required data-searchable
                    @error('pap_id') aria-invalid="true" @enderror
                    {!! $describedBy('pap_id', 'activity-pap_id-help') !!}>
                <option value="">Choose a PAP</option>
                @foreach($paps as $pap)
                    <option value="{{ $pap->id }}" @selected((string) $value('pap_id', $selectedPapId ?? null) === (string) $pap->id)>
                        {{ $pap->pap_code }}: {{ $pap->name }}
                    </option>
                @endforeach
            </select>
            <p class="field-help" id="activity-pap_id-help">
                @if($paps->isEmpty())
                    No PAPs are registered for {{ $scopeLabel }} yet. Add the PAP first, then its activities.
                @elseif($papScopeHint)
                    {{ $papScopeHint }}
                @else
                    The activity counts toward this PAP's physical accomplishment.
                @endif
            </p>
            @error('pap_id')<p class="field-error" id="activity-pap_id-error"><x-icon concept="error" /> {{ $message }}</p>@enderror
        </div>

        <div class="field">
            <label for="activity-title">Title<span class="req" aria-hidden="true">*</span></label>
            <input type="text" name="title" id="activity-title" value="{{ $value('title') }}" maxlength="255" required
                   placeholder="e.g. Tax caravan, Cotabato City"
                   @error('title') aria-invalid="true" @enderror {!! $describedBy('title') !!}>
            @error('title')<p class="field-error" id="activity-title-error"><x-icon concept="error" /> {{ $message }}</p>@enderror
        </div>

        <div class="field field--full">
            <label for="activity-description">Description</label>
            <textarea name="description" id="activity-description" rows="4"
                      @error('description') aria-invalid="true" @enderror {!! $describedBy('description') !!}>{{ $value('description') }}</textarea>
            @error('description')<p class="field-error" id="activity-description-error"><x-icon concept="error" /> {{ $message }}</p>@enderror
        </div>

        <div class="field field--full">
            <label for="activity-location">Location</label>
            <input type="text" name="location" id="activity-location" value="{{ $value('location') }}" maxlength="255"
                   placeholder="Venue, municipality or city"
                   @error('location') aria-invalid="true" @enderror {!! $describedBy('location') !!}>
            @error('location')<p class="field-error" id="activity-location-error"><x-icon concept="error" /> {{ $message }}</p>@enderror
        </div>
    </div>
</x-panel>

<x-panel title="Schedule and assignment" :level="2">
    <div class="field-grid">
        <div class="field">
            <label for="activity-start_date">Start date</label>
            <input type="date" name="start_date" id="activity-start_date" value="{{ $value('start_date') }}"
                   @error('start_date') aria-invalid="true" @enderror {!! $describedBy('start_date') !!}>
            @error('start_date')<p class="field-error" id="activity-start_date-error"><x-icon concept="error" /> {{ $message }}</p>@enderror
        </div>

        <div class="field">
            <label for="activity-end_date">End date</label>
            <input type="date" name="end_date" id="activity-end_date" value="{{ $value('end_date') }}"
                   @error('end_date') aria-invalid="true" @enderror {!! $describedBy('end_date') !!}>
            @error('end_date')<p class="field-error" id="activity-end_date-error"><x-icon concept="error" /> {{ $message }}</p>@enderror
        </div>

        <div class="field">
            <label for="activity-quarter">Quarter</label>
            <select name="quarter" id="activity-quarter"
                    @error('quarter') aria-invalid="true" @enderror {!! $describedBy('quarter') !!}>
                <option value="">Not set</option>
                @foreach($quarters as $q => $label)
                    <option value="{{ $q }}" @selected($quarterValue === (string) $q)>{{ $label }}</option>
                @endforeach
            </select>
            @error('quarter')<p class="field-error" id="activity-quarter-error"><x-icon concept="error" /> {{ $message }}</p>@enderror
        </div>

        <div class="field">
            <label for="activity-focal_user_id">Focal person</label>
            <select name="focal_user_id" id="activity-focal_user_id" data-searchable
                    @error('focal_user_id') aria-invalid="true" @enderror {!! $describedBy('focal_user_id') !!}>
                <option value="">Unassigned</option>
                @foreach($users as $person)
                    <option value="{{ $person->id }}" @selected((string) $value('focal_user_id') === (string) $person->id)>{{ $person->name }}</option>
                @endforeach
            </select>
            @error('focal_user_id')<p class="field-error" id="activity-focal_user_id-error"><x-icon concept="error" /> {{ $message }}</p>@enderror
        </div>

        <div class="field">
            <label for="activity-status">Status<span class="req" aria-hidden="true">*</span></label>
            <select name="status" id="activity-status" required
                    @error('status') aria-invalid="true" @enderror {!! $describedBy('status', 'activity-status-help') !!}>
                @foreach(\App\Http\Controllers\ActivityController::RECORDED_STATUSES as $statusOption)
                    <option value="{{ $statusOption }}" @selected($value('status', 'Planned') === $statusOption)>{{ $statusOption }}</option>
                @endforeach
            </select>
            <p class="field-help" id="activity-status-help">Lists and reports show Upcoming, Ongoing or Delayed from the dates and tasks. Set Completed, Cancelled or Deferred here.</p>
            @error('status')<p class="field-error" id="activity-status-error"><x-icon concept="error" /> {{ $message }}</p>@enderror
        </div>
    </div>
</x-panel>
