@php
    $bag = $errors->getBag('division');
    $sectionBag = $errors->getBag('section');
@endphp

<x-panel title="Divisions added" :level="2">
    @if($divisions->isEmpty())
        <p class="setup-empty">No divisions yet.</p>
    @else
        <ul class="setup-items">
            @foreach($divisions as $division)
                <li>
                    {{ $division->name }} @if($division->code)<small>({{ $division->code }})</small>@endif
                    <small>· {{ $division->office?->name ?? 'No sector' }} · {{ $division->organizational_units_count }} {{ \Illuminate\Support\Str::plural('section', $division->organizational_units_count) }}</small>
                </li>
            @endforeach
        </ul>
    @endif
</x-panel>

<x-panel title="Add a division" :level="2">
    <form method="POST" action="{{ route('setup.divisions.store') }}" class="system-form" novalidate>
        @csrf
        <div class="field">
            <label for="divisionOffice">Sector <span class="req" aria-hidden="true">*</span></label>
            <select id="divisionOffice" name="office_id" required
                    @if($bag->has('office_id')) aria-invalid="true" aria-describedby="divisionOfficeError" @endif>
                <option value="">Choose a sector</option>
                @foreach($offices as $office)
                    <option value="{{ $office->id }}" @selected((string) old('office_id', $offices->count() === 1 ? $office->id : '') === (string) $office->id)>{{ $office->name }}</option>
                @endforeach
            </select>
            @if($bag->has('office_id'))
                <p class="field-error" id="divisionOfficeError"><x-icon concept="error" />{{ $bag->first('office_id') }}</p>
            @endif
        </div>
        <div class="field-grid">
            <div class="field">
                <label for="divisionName">Division name <span class="req" aria-hidden="true">*</span></label>
                <input type="text" id="divisionName" name="name" value="{{ old('name') }}" maxlength="180" required
                       placeholder="For example: Revenue Operations Division"
                       @if($bag->has('name')) aria-invalid="true" aria-describedby="divisionNameError" @endif>
                @if($bag->has('name'))
                    <p class="field-error" id="divisionNameError"><x-icon concept="error" />{{ $bag->first('name') }}</p>
                @endif
            </div>
            <div class="field">
                <label for="divisionCode">Short code (optional)</label>
                <input type="text" id="divisionCode" name="code" value="{{ old('code') }}" maxlength="50"
                       placeholder="For example: ROD"
                       @if($bag->has('code')) aria-invalid="true" aria-describedby="divisionCodeError" @endif>
                @if($bag->has('code'))
                    <p class="field-error" id="divisionCodeError"><x-icon concept="error" />{{ $bag->first('code') }}</p>
                @endif
            </div>
        </div>
        <div class="field">
            <label for="divisionSections">Sections in this division (optional)</label>
            <textarea id="divisionSections" name="sections" rows="3" maxlength="4000"
                      aria-describedby="divisionSectionsHelp{{ $bag->has('sections') ? ' divisionSectionsError' : '' }}"
                      @if($bag->has('sections')) aria-invalid="true" @endif>{{ old('sections') }}</textarea>
            <p class="field-help" id="divisionSectionsHelp">One section per line, for example “Assessment Section”.</p>
            @if($bag->has('sections'))
                <p class="field-error" id="divisionSectionsError"><x-icon concept="error" />{{ $bag->first('sections') }}</p>
            @endif
        </div>
        <div>
            <button type="submit" class="btn btn--secondary"><x-icon concept="add" /> Add division</button>
        </div>
    </form>
</x-panel>

@if($divisions->isNotEmpty())
    <x-panel title="Add a section to a division" :level="2" description="Optional. Sections can also be added later in Settings › Offices & divisions.">
        <form method="POST" action="{{ route('setup.sections.store') }}" class="system-form" novalidate>
            @csrf
            <div class="field-grid">
                <div class="field">
                    <label for="sectionDivision">Division <span class="req" aria-hidden="true">*</span></label>
                    <select id="sectionDivision" name="section_division_id" required
                            @if($sectionBag->has('section_division_id')) aria-invalid="true" aria-describedby="sectionDivisionError" @endif>
                        <option value="">Choose a division</option>
                        @foreach($divisions as $division)
                            <option value="{{ $division->id }}" @selected((string) old('section_division_id') === (string) $division->id)>{{ $division->name }}</option>
                        @endforeach
                    </select>
                    @if($sectionBag->has('section_division_id'))
                        <p class="field-error" id="sectionDivisionError"><x-icon concept="error" />{{ $sectionBag->first('section_division_id') }}</p>
                    @endif
                </div>
                <div class="field">
                    <label for="sectionName">Section name <span class="req" aria-hidden="true">*</span></label>
                    <input type="text" id="sectionName" name="section_name" value="{{ old('section_name') }}" maxlength="180" required
                           @if($sectionBag->has('section_name')) aria-invalid="true" aria-describedby="sectionNameError" @endif>
                    @if($sectionBag->has('section_name'))
                        <p class="field-error" id="sectionNameError"><x-icon concept="error" />{{ $sectionBag->first('section_name') }}</p>
                    @endif
                </div>
            </div>
            <div>
                <button type="submit" class="btn btn--secondary"><x-icon concept="add" /> Add section</button>
            </div>
        </form>
    </x-panel>
@endif
