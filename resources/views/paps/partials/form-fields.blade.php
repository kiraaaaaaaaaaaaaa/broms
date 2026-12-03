{{--
    PAP fields shared by the Add PAP modal (paps/index) and the edit page.
    Expects: $pap (Pap|null), $fiscalYears, $formDivisions, $fundSources,
             $programs, $outputCategories, $users, $statuses,
             $canSetPapCode (bool); optional $nextPapCode (create).
--}}
@php
    $val = fn (string $field) => old($field, $pap?->{$field} instanceof \Carbon\CarbonInterface ? $pap->{$field}->format('Y-m-d') : $pap?->{$field});
    $prefix = $pap ? 'edit' : 'new';
    $outputOptions = $outputCategories->map(fn ($o) => ['id' => $o->id, 'program_id' => $o->program_id, 'code' => $o->code, 'name' => $o->name])->values();
@endphp

<div class="field-grid pm-form-fields">

    {{-- PAP code: assigned by BROMS on save (Settings > Numbering). Only
         administrators (PapController::canSetPapCode) may type or change it;
         the server ignores a pap_code sent by anyone else. --}}
    @if($pap && ($canSetPapCode ?? false))
        <div class="field">
            <label for="{{ $prefix }}-pap_code">PAP code<span class="req" aria-hidden="true">*</span></label>
            <input type="text" id="{{ $prefix }}-pap_code" name="pap_code" class="pm-mono" value="{{ $val('pap_code') }}" required maxlength="100"
                   aria-describedby="{{ $prefix }}-pap_code-help @error('pap_code') {{ $prefix }}-pap_code-error @enderror"
                   @error('pap_code') aria-invalid="true" @enderror>
            <p class="field-help" id="{{ $prefix }}-pap_code-help">Only administrators can change the code. It must not be used by another PAP.</p>
            @error('pap_code')<p class="field-error" id="{{ $prefix }}-pap_code-error"><x-icon concept="error" /> {{ $message }}</p>@enderror
        </div>
    @elseif($pap)
        <div class="field">
            <span class="field__label" id="{{ $prefix }}-pap_code-label">PAP code</span>
            <p class="pm-code-static"><span class="pm-mono">{{ $pap->pap_code }}</span></p>
            <p class="field-help">Set by BROMS. Only an administrator can change it.</p>
        </div>
    @else
        <div class="field pm-code-field" data-pap-code>
            <span class="field__label" id="{{ $prefix }}-pap_code-label">PAP code</span>
            <p class="pm-code-static" id="{{ $prefix }}-pap_code-auto">
                Assigned automatically when you save
                @if(filled($nextPapCode ?? null))
                    (next: <span class="pm-mono">{{ $nextPapCode }}</span>)
                @else
                    (built from the division and fiscal year you choose below)
                @endif
            </p>

            @if($canSetPapCode ?? false)
                <label class="pm-code-override" for="{{ $prefix }}-override_pap_code">
                    <input type="checkbox" id="{{ $prefix }}-override_pap_code" name="override_pap_code" value="1"
                           aria-controls="{{ $prefix }}-pap_code-wrap" data-pap-code-toggle
                           @checked(old('override_pap_code'))>
                    <span>Override automatic code</span>
                </label>

                <div class="pm-code-manual" id="{{ $prefix }}-pap_code-wrap" data-pap-code-manual>
                    <label for="{{ $prefix }}-pap_code">Your PAP code</label>
                    <input type="text" id="{{ $prefix }}-pap_code" name="pap_code" class="pm-mono" value="{{ old('pap_code') }}" maxlength="100"
                           aria-describedby="{{ $prefix }}-pap_code-help @error('pap_code') {{ $prefix }}-pap_code-error @enderror"
                           @error('pap_code') aria-invalid="true" @enderror>
                    <p class="field-help" id="{{ $prefix }}-pap_code-help">Used only when the box above is ticked. It must not be used by another PAP; the automatic numbering skips it.</p>
                    @error('pap_code')<p class="field-error" id="{{ $prefix }}-pap_code-error"><x-icon concept="error" /> {{ $message }}</p>@enderror
                </div>
            @endif
        </div>
    @endif

    <div class="field">
        <label for="{{ $prefix }}-name">Name<span class="req" aria-hidden="true">*</span></label>
        <input type="text" id="{{ $prefix }}-name" name="name" value="{{ $val('name') }}" required maxlength="255"
               @error('name') aria-invalid="true" aria-describedby="{{ $prefix }}-name-error" @enderror>
        @error('name')<p class="field-error" id="{{ $prefix }}-name-error"><x-icon concept="error" /> {{ $message }}</p>@enderror
    </div>

    <div class="field">
        <label for="{{ $prefix }}-fiscal_year_id">Fiscal year<span class="req" aria-hidden="true">*</span></label>
        <select id="{{ $prefix }}-fiscal_year_id" name="fiscal_year_id" @error('fiscal_year_id') aria-invalid="true" aria-describedby="{{ $prefix }}-fiscal_year_id-error" @enderror required>
            <option value="">Select fiscal year</option>
            @foreach($fiscalYears as $year)
                <option value="{{ $year->id }}" @selected((string) $val('fiscal_year_id') === (string) $year->id)>FY {{ $year->year }}</option>
            @endforeach
        </select>
        @error('fiscal_year_id')<p class="field-error" id="{{ $prefix }}-fiscal_year_id-error"><x-icon concept="error" /> {{ $message }}</p>@enderror
    </div>

    <div class="field">
        <label for="{{ $prefix }}-division_id">Division<span class="req" aria-hidden="true">*</span></label>
        <select id="{{ $prefix }}-division_id" name="division_id" data-searchable @error('division_id') aria-invalid="true" aria-describedby="{{ $prefix }}-division_id-error" @enderror required>
            <option value="">Select division</option>
            @foreach($formDivisions as $division)
                <option value="{{ $division->id }}" @selected((string) $val('division_id') === (string) $division->id)>{{ $division->name }}</option>
            @endforeach
        </select>
        @error('division_id')<p class="field-error" id="{{ $prefix }}-division_id-error"><x-icon concept="error" /> {{ $message }}</p>@enderror
    </div>

    <div class="field">
        <label for="{{ $prefix }}-fund_source_id">Fund source<span class="req" aria-hidden="true">*</span></label>
        <select id="{{ $prefix }}-fund_source_id" name="fund_source_id" data-searchable @error('fund_source_id') aria-invalid="true" aria-describedby="{{ $prefix }}-fund_source_id-error" @enderror required>
            <option value="">Select fund source</option>
            @foreach($fundSources as $fund)
                <option value="{{ $fund->id }}" @selected((string) $val('fund_source_id') === (string) $fund->id)>{{ $fund->code ? $fund->code . ': ' : '' }}{{ $fund->name }}</option>
            @endforeach
        </select>
        @error('fund_source_id')<p class="field-error" id="{{ $prefix }}-fund_source_id-error"><x-icon concept="error" /> {{ $message }}</p>@enderror
    </div>

    <div class="field">
        <label for="{{ $prefix }}-program_id">Program<span class="req" aria-hidden="true">*</span></label>
        <select id="{{ $prefix }}-program_id" name="program_id" @error('program_id') aria-invalid="true" aria-describedby="{{ $prefix }}-program_id-error" @enderror required data-searchable data-pap-program>
            <option value="">Select program</option>
            @foreach($programs as $program)
                <option value="{{ $program->id }}" @selected((string) $val('program_id') === (string) $program->id)>{{ $program->name }}</option>
            @endforeach
        </select>
        @error('program_id')<p class="field-error" id="{{ $prefix }}-program_id-error"><x-icon concept="error" /> {{ $message }}</p>@enderror
    </div>

    <div class="field">
        <label for="{{ $prefix }}-output_category_id">Output supported<span class="req" aria-hidden="true">*</span></label>
        <select id="{{ $prefix }}-output_category_id" name="output_category_id" @error('output_category_id') aria-invalid="true" aria-describedby="{{ $prefix }}-output_category_id-error" @enderror required data-searchable data-pap-output data-selected="{{ $val('output_category_id') }}">
            <option value="">Select a program first</option>
        </select>
        @error('output_category_id')<p class="field-error" id="{{ $prefix }}-output_category_id-error"><x-icon concept="error" /> {{ $message }}</p>@enderror
    </div>

    <div class="field">
        <label for="{{ $prefix }}-focal_user_id">Focal person</label>
        <select id="{{ $prefix }}-focal_user_id" name="focal_user_id" data-searchable @error('focal_user_id') aria-invalid="true" aria-describedby="{{ $prefix }}-focal_user_id-error" @enderror>
            <option value="">No focal person yet</option>
            @foreach($users as $person)
                <option value="{{ $person->id }}" @selected((string) $val('focal_user_id') === (string) $person->id)>{{ $person->name }}</option>
            @endforeach
        </select>
        @error('focal_user_id')<p class="field-error" id="{{ $prefix }}-focal_user_id-error"><x-icon concept="error" /> {{ $message }}</p>@enderror
    </div>


    <div class="field">
        <label for="{{ $prefix }}-start_date">Start date</label>
        <input type="date" id="{{ $prefix }}-start_date" name="start_date" @error('start_date') aria-invalid="true" aria-describedby="{{ $prefix }}-start_date-error" @enderror value="{{ $val('start_date') }}">
        @error('start_date')<p class="field-error" id="{{ $prefix }}-start_date-error"><x-icon concept="error" /> {{ $message }}</p>@enderror
    </div>

    <div class="field">
        <label for="{{ $prefix }}-end_date">End date</label>
        <input type="date" id="{{ $prefix }}-end_date" name="end_date" @error('end_date') aria-invalid="true" aria-describedby="{{ $prefix }}-end_date-error" @enderror value="{{ $val('end_date') }}">
        @error('end_date')<p class="field-error" id="{{ $prefix }}-end_date-error"><x-icon concept="error" /> {{ $message }}</p>@enderror
    </div>

    <div class="field field--full">
        <label for="{{ $prefix }}-description">Description</label>
        <textarea id="{{ $prefix }}-description" name="description" @error('description') aria-invalid="true" aria-describedby="{{ $prefix }}-description-error" @enderror rows="3">{{ $val('description') }}</textarea>
        @error('description')<p class="field-error" id="{{ $prefix }}-description-error"><x-icon concept="error" /> {{ $message }}</p>@enderror
    </div>

</div>

<script>
    (function () {
        // Output categories depend on the program. Runs once per form.
        const scope = document.currentScript.previousElementSibling;
        const programSelect = scope.querySelector('[data-pap-program]');
        const outputSelect = scope.querySelector('[data-pap-output]');
        const allOutputs = {!! json_encode($outputOptions, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) !!};

        function fill(programId, selectedId) {
            outputSelect.innerHTML = '';
            const placeholder = document.createElement('option');
            placeholder.value = '';

            const matches = allOutputs.filter(o => String(o.program_id) === String(programId));
            placeholder.textContent = !programId ? 'Select a program first'
                : (matches.length ? 'Select output category' : 'No output categories for this program');
            outputSelect.appendChild(placeholder);

            matches.forEach(o => {
                const option = document.createElement('option');
                option.value = o.id;
                option.textContent = o.code ? o.code + ': ' + o.name : o.name;
                option.selected = String(o.id) === String(selectedId);
                outputSelect.appendChild(option);
            });
        }

        programSelect.addEventListener('change', () => fill(programSelect.value, ''));
        fill(programSelect.value, outputSelect.dataset.selected);

        // The PAP code override box (administrators only): the code field shows
        // only while the box is ticked. Without JS both stay visible and the
        // server reads the code only when the box is ticked.
        const codeToggle = scope.querySelector('[data-pap-code-toggle]');
        const codeManual = scope.querySelector('[data-pap-code-manual]');

        if (codeToggle && codeManual) {
            const codeInput = codeManual.querySelector('input');
            const sync = (focus) => {
                codeManual.hidden = !codeToggle.checked;
                codeInput.required = codeToggle.checked;
                codeToggle.setAttribute('aria-expanded', codeToggle.checked ? 'true' : 'false');
                if (focus && codeToggle.checked) codeInput.focus();
            };
            codeToggle.addEventListener('change', () => sync(true));
            sync(false);
        }
    })();
</script>
