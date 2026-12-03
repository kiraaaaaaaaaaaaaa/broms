@php $bag = $errors->getBag('sector'); @endphp

<x-panel title="Sectors added" :level="2">
    @if($offices->isEmpty())
        <p class="setup-empty">No sectors yet.</p>
    @else
        <ul class="setup-items">
            @foreach($offices as $office)
                <li>{{ $office->name }} @if($office->code)<small>({{ $office->code }})</small>@endif</li>
            @endforeach
        </ul>
    @endif
</x-panel>

<x-panel title="Add a sector" :level="2">
    <form method="POST" action="{{ route('setup.sectors.store') }}" class="system-form" novalidate>
        @csrf
        <div class="field-grid">
            <div class="field">
                <label for="sectorName">Sector name <span class="req" aria-hidden="true">*</span></label>
                <input type="text" id="sectorName" name="name" value="{{ old('name') }}" maxlength="180" required
                       placeholder="For example: Revenue Operations Sector"
                       @if($bag->has('name')) aria-invalid="true" aria-describedby="sectorNameError" @endif>
                @if($bag->has('name'))
                    <p class="field-error" id="sectorNameError"><x-icon concept="error" />{{ $bag->first('name') }}</p>
                @endif
            </div>
            <div class="field">
                <label for="sectorCode">Short code (optional)</label>
                <input type="text" id="sectorCode" name="code" value="{{ old('code') }}" maxlength="50"
                       placeholder="For example: ROS"
                       aria-describedby="sectorCodeHelp{{ $bag->has('code') ? ' sectorCodeError' : '' }}"
                       @if($bag->has('code')) aria-invalid="true" @endif>
                <p class="field-help" id="sectorCodeHelp">A few letters used in lists and reports.</p>
                @if($bag->has('code'))
                    <p class="field-error" id="sectorCodeError"><x-icon concept="error" />{{ $bag->first('code') }}</p>
                @endif
            </div>
        </div>
        <div class="field">
            <label for="sectorDescription">Description (optional)</label>
            <textarea id="sectorDescription" name="description" maxlength="2000" rows="2">{{ old('description') }}</textarea>
        </div>
        <div>
            <button type="submit" class="btn btn--secondary"><x-icon concept="add" /> Add sector</button>
        </div>
    </form>
</x-panel>
