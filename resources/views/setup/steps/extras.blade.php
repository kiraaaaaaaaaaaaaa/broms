@php
    $positionBag = $errors->getBag('position');
    $fundBag = $errors->getBag('fundSource');
    $programBag = $errors->getBag('program');
@endphp

<x-panel title="Positions" :level="2" description="Job titles, for example “Revenue Officer II”. Used on user accounts.">
    @if($positions->isNotEmpty())
        <ul class="setup-items">
            @foreach($positions as $position)
                <li>{{ $position->title }} @if($position->salary_grade)<small>({{ $position->salary_grade }})</small>@endif</li>
            @endforeach
        </ul>
    @endif
    <form method="POST" action="{{ route('setup.extras.store', 'positions') }}" class="system-form" novalidate>
        @csrf
        <div class="field-grid">
            <div class="field">
                <label for="positionTitle">Position title <span class="req" aria-hidden="true">*</span></label>
                <input type="text" id="positionTitle" name="title" value="{{ old('title') }}" maxlength="180" required
                       @if($positionBag->has('title')) aria-invalid="true" aria-describedby="positionTitleError" @endif>
                @if($positionBag->has('title'))
                    <p class="field-error" id="positionTitleError"><x-icon concept="error" />{{ $positionBag->first('title') }}</p>
                @endif
            </div>
            <div class="field">
                <label for="positionGrade">Salary grade (optional)</label>
                <input type="text" id="positionGrade" name="salary_grade" value="{{ old('salary_grade') }}" maxlength="30" placeholder="For example: SG 15">
            </div>
        </div>
        <div>
            <button type="submit" class="btn btn--secondary"><x-icon concept="add" /> Add position</button>
        </div>
    </form>
</x-panel>

<x-panel title="Fund sources" :level="2" description="Where PAP budgets come from, for example the General Appropriations Act of the Bangsamoro.">
    @if($fundSources->isNotEmpty())
        <ul class="setup-items">
            @foreach($fundSources as $fundSource)
                <li>{{ $fundSource->name }} @if($fundSource->code)<small>({{ $fundSource->code }})</small>@endif</li>
            @endforeach
        </ul>
    @endif
    <form method="POST" action="{{ route('setup.extras.store', 'fund-sources') }}" class="system-form" novalidate>
        @csrf
        <div class="field-grid">
            <div class="field">
                <label for="fundName">Fund source name <span class="req" aria-hidden="true">*</span></label>
                <input type="text" id="fundName" name="fund_name" value="{{ old('fund_name') }}" maxlength="180" required
                       @if($fundBag->has('fund_name')) aria-invalid="true" aria-describedby="fundNameError" @endif>
                @if($fundBag->has('fund_name'))
                    <p class="field-error" id="fundNameError"><x-icon concept="error" />{{ $fundBag->first('fund_name') }}</p>
                @endif
            </div>
            <div class="field">
                <label for="fundCode">Short code (optional)</label>
                <input type="text" id="fundCode" name="fund_code" value="{{ old('fund_code') }}" maxlength="60" placeholder="For example: GAAB"
                       @if($fundBag->has('fund_code')) aria-invalid="true" aria-describedby="fundCodeError" @endif>
                @if($fundBag->has('fund_code'))
                    <p class="field-error" id="fundCodeError"><x-icon concept="error" />{{ $fundBag->first('fund_code') }}</p>
                @endif
            </div>
        </div>
        <div>
            <button type="submit" class="btn btn--secondary"><x-icon concept="add" /> Add fund source</button>
        </div>
    </form>
</x-panel>

<x-panel title="Programs" :level="2" description="The programs your PAPs belong to.">
    @if($programs->isNotEmpty())
        <ul class="setup-items">
            @foreach($programs as $program)
                <li>{{ $program->name }} @if($program->code)<small>({{ $program->code }})</small>@endif</li>
            @endforeach
        </ul>
    @endif
    <form method="POST" action="{{ route('setup.extras.store', 'programs') }}" class="system-form" novalidate>
        @csrf
        <div class="field-grid">
            <div class="field">
                <label for="programName">Program name <span class="req" aria-hidden="true">*</span></label>
                <input type="text" id="programName" name="program_name" value="{{ old('program_name') }}" maxlength="180" required
                       @if($programBag->has('program_name')) aria-invalid="true" aria-describedby="programNameError" @endif>
                @if($programBag->has('program_name'))
                    <p class="field-error" id="programNameError"><x-icon concept="error" />{{ $programBag->first('program_name') }}</p>
                @endif
            </div>
            <div class="field">
                <label for="programCode">Short code (optional)</label>
                <input type="text" id="programCode" name="program_code" value="{{ old('program_code') }}" maxlength="60"
                       @if($programBag->has('program_code')) aria-invalid="true" aria-describedby="programCodeError" @endif>
                @if($programBag->has('program_code'))
                    <p class="field-error" id="programCodeError"><x-icon concept="error" />{{ $programBag->first('program_code') }}</p>
                @endif
            </div>
        </div>
        <div>
            <button type="submit" class="btn btn--secondary"><x-icon concept="add" /> Add program</button>
        </div>
    </form>
</x-panel>
