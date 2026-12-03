{{-- Settings > System settings > Numbering (SystemSettingsController::numberingData).
     One form per kind of record; the preview is worked out in the browser by
     public/js/numbering.js with the same rules as App\Services\IdGenerator. --}}
<div class="system-page numbering-page">

    <p class="system-note" id="numberingNewOnly">
        <x-icon concept="warning" />
        <span><strong>Changes apply to new records only.</strong> Numbers already given to documents, tasks and PAPs stay as they are, and search still finds them.</span>
    </p>

    <x-panel title="Parts you can use" :level="2" variant="muted"
             description="Build a format from these parts and the characters A to Z, 0 to 9 and - / _ . (no spaces).">
        <dl class="numbering-tokens">
            <div><dt><code>{PREFIX}</code></dt><dd>The prefix you type for that kind of record, for example TSK</dd></div>
            <div><dt><code>{YYYY}</code></dt><dd>Year, 4 digits ({{ $numberingValues['YYYY'] }})</dd></div>
            <div><dt><code>{YY}</code></dt><dd>Year, 2 digits ({{ $numberingValues['YY'] }})</dd></div>
            <div><dt><code>{MM}</code></dt><dd>Month, 2 digits ({{ $numberingValues['MM'] }})</dd></div>
            <div><dt><code>{FY}</code></dt><dd>Fiscal year (the active one: {{ $numberingValues['FY'] }})</dd></div>
            <div><dt><code>{DIV}</code></dt><dd>Code of the record's division, up to {{ \App\Services\IdGenerator::DIV_LENGTH }} letters ({{ \App\Services\IdGenerator::DIV_FALLBACK }} when there is none)</dd></div>
            <div><dt><code>{SEQ:4}</code></dt><dd>The running number. The digit after the colon is how many digits it shows (3 to 6): {SEQ:4} gives 0001</dd></div>
        </dl>
    </x-panel>

    @foreach($numbering as $key => $entity)
        @php
            $bag = $errors->getBag('numbering_' . $key);
            // Old input belongs to the form that was sent, not to every form.
            $mine = old('entity') === $key;
            $prefixValue = $mine ? old('prefix') : $entity['settings']['prefix'];
            $templateValue = $mine ? old('template') : $entity['settings']['template'];
            $resetValue = $mine ? old('reset') : $entity['settings']['reset'];
            $id = 'numbering-' . $key;
        @endphp

        <x-panel :title="$entity['label']" :level="2" :id="$id">
            <form method="POST" action="{{ route('system.numbering.update', $key) }}" class="system-form numbering-form" novalidate
                  data-numbering-form
                  data-next-number="{{ $entity['nextNumber'] }}"
                  data-max="{{ $entity['max'] }}"
                  data-saved-prefix="{{ $entity['settings']['prefix'] }}"
                  data-saved-template="{{ $entity['settings']['template'] }}"
                  data-saved-reset="{{ $entity['settings']['reset'] }}"
                  data-default-prefix="{{ $entity['defaults']['prefix'] }}"
                  data-default-template="{{ $entity['defaults']['template'] }}"
                  data-default-reset="{{ $entity['defaults']['reset'] }}"
                  data-confirm
                  data-confirm-title="Change the number format?"
                  data-confirm-text="Only new {{ \Illuminate\Support\Str::lower($entity['label']) }} get numbers in the new format. Numbers already given stay as they are."
                  data-confirm-tone="warning"
                  data-confirm-button="Save format">
                @csrf
                <input type="hidden" name="entity" value="{{ $key }}">

                <div class="field-grid numbering-grid">
                    <div class="field">
                        <label for="{{ $id }}-prefix">Prefix</label>
                        <input type="text" id="{{ $id }}-prefix" name="prefix" class="numbering-mono" value="{{ $prefixValue }}"
                               maxlength="{{ \App\Services\IdGenerator::MAX_PREFIX }}" autocomplete="off" spellcheck="false" autocapitalize="characters"
                               data-numbering-prefix
                               aria-describedby="{{ $id }}-prefix-help @if($bag->has('prefix')) {{ $id }}-prefix-error @endif"
                               @if($bag->has('prefix')) aria-invalid="true" @endif>
                        <p class="field-help" id="{{ $id }}-prefix-help">Short letters at the start, used where the format says {PREFIX}. Default: {{ $entity['defaults']['prefix'] }}.</p>
                        @if($bag->has('prefix'))
                            <p class="field-error" id="{{ $id }}-prefix-error"><x-icon concept="error" /> {{ $bag->first('prefix') }}</p>
                        @endif
                    </div>

                    <div class="field">
                        <label for="{{ $id }}-reset">Start again at 1</label>
                        <select id="{{ $id }}-reset" name="reset" data-native data-numbering-reset
                                @if($bag->has('reset')) aria-invalid="true" aria-describedby="{{ $id }}-reset-error" @endif>
                            @foreach($numberingResets as $value => $resetLabel)
                                <option value="{{ $value }}" @selected($resetValue === $value)>{{ $resetLabel }}</option>
                            @endforeach
                        </select>
                        @if($bag->has('reset'))
                            <p class="field-error" id="{{ $id }}-reset-error"><x-icon concept="error" /> {{ $bag->first('reset') }}</p>
                        @endif
                    </div>

                    <div class="field field--full">
                        <label for="{{ $id }}-template">Number format<span class="req" aria-hidden="true">*</span></label>
                        <input type="text" id="{{ $id }}-template" name="template" class="numbering-mono" value="{{ $templateValue }}" required
                               maxlength="{{ \App\Services\IdGenerator::MAX_TEMPLATE }}" autocomplete="off" spellcheck="false"
                               data-numbering-template
                               aria-describedby="{{ $id }}-template-help {{ $id }}-preview @if($bag->has('template')) {{ $id }}-template-error @endif"
                               @if($bag->has('template')) aria-invalid="true" @endif>
                        <div class="numbering-picker" role="group" aria-label="Add a part to the {{ \Illuminate\Support\Str::lower($entity['label']) }} format" data-numbering-picker hidden>
                            @foreach($numberingTokens as $token => $tokenLabel)
                                <button type="button" class="btn btn--secondary btn--sm" data-token="{{ $token }}"
                                        aria-label="Add {{ $tokenLabel }} ({{ $token }})">{{ $tokenLabel }}</button>
                            @endforeach
                        </div>
                        <p class="field-help" id="{{ $id }}-template-help">Must include the running number {SEQ:4}. Default: <code>{{ $entity['defaults']['template'] }}</code>. At most {{ $entity['max'] }} characters per number.</p>
                        @if($bag->has('template'))
                            <p class="field-error" id="{{ $id }}-template-error"><x-icon concept="error" /> {{ $bag->first('template') }}</p>
                        @endif
                    </div>
                </div>

                <div class="numbering-preview" id="{{ $id }}-preview" aria-live="polite">
                    <span data-numbering-preview-label>Next number will be:</span>
                    <strong class="numbering-mono" data-numbering-preview>{{ $entity['next'] }}</strong>
                    <span class="numbering-preview__problem" data-numbering-problem hidden></span>
                </div>

                <div class="numbering-actions">
                    <button type="submit" class="btn btn--primary"><x-icon concept="save" /> Save format</button>
                    <button type="button" class="btn btn--ghost" data-numbering-default hidden>
                        <x-icon name="rotate-left" /> Fill in the default
                    </button>
                    @unless($entity['isDefault'])
                        <span class="tag">Custom format</span>
                    @endunless
                </div>
            </form>
        </x-panel>
    @endforeach
</div>

<script type="application/json" id="numberingValues">{!! json_encode($numberingValues, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) !!}</script>

@push('scripts')
<script src="{{ asset('js/numbering.js') }}?v={{ @filemtime(public_path('js/numbering.js')) }}" defer></script>
@endpush
