@php
    $bag = $errors->getBag('fiscalYear');
    $year = (int) now()->format('Y');
    $active = $fiscalYears->firstWhere('status', 'Active');
@endphp

@if($fiscalYears->isNotEmpty())
    <x-panel title="Fiscal years" :level="2">
        <ul class="setup-items">
            @foreach($fiscalYears as $fiscalYear)
                <li>
                    FY {{ $fiscalYear->year }} <small>· {{ $fiscalYear->status }}</small>
                    @if($fiscalYear->status === 'Draft')
                        {{-- Making it active closes the active year for good:
                             ask first, as Settings › Fiscal years does. --}}
                        <form method="POST" action="{{ route('setup.fiscal-year.activate', $fiscalYear) }}" class="setup-inline-form"
                              data-confirm
                              data-confirm-tone="{{ $active ? 'warning' : 'question' }}"
                              data-confirm-title="Make FY {{ $fiscalYear->year }} the active fiscal year?"
                              data-confirm-text="{{ $active
                                  ? 'FY ' . $active->year . ' will be closed. A closed fiscal year cannot be made active again. Only one fiscal year is active at a time.'
                                  : 'New PAPs will be filed under FY ' . $fiscalYear->year . '.' }}"
                              data-confirm-button="Make active">
                            @csrf
                            @method('PATCH')
                            <button type="submit" class="btn btn--ghost btn--sm">Make active<span class="visually-hidden"> FY {{ $fiscalYear->year }}</span></button>
                        </form>
                    @endif
                </li>
            @endforeach
        </ul>
    </x-panel>
@endif

@unless($active)
    <x-panel title="Add the fiscal year" :level="2" description="It becomes the active fiscal year right away.">
        <form method="POST" action="{{ route('setup.fiscal-year.store') }}" class="system-form" novalidate>
            @csrf
            <div class="field-grid">
                <div class="field">
                    <label for="fyYear">Year <span class="req" aria-hidden="true">*</span></label>
                    <input type="number" id="fyYear" name="year" value="{{ old('year', $year) }}" min="2000" max="2100" required inputmode="numeric"
                           @if($bag->has('year')) aria-invalid="true" aria-describedby="fyYearError" @endif>
                    @if($bag->has('year'))
                        <p class="field-error" id="fyYearError"><x-icon concept="error" />{{ $bag->first('year') }}</p>
                    @endif
                </div>
                <div class="field">
                    <label for="fyStart">Starts on <span class="req" aria-hidden="true">*</span></label>
                    <input type="date" id="fyStart" name="start_date" value="{{ old('start_date', $year . '-01-01') }}" required
                           @if($bag->has('start_date')) aria-invalid="true" aria-describedby="fyStartError" @endif>
                    @if($bag->has('start_date'))
                        <p class="field-error" id="fyStartError"><x-icon concept="error" />{{ $bag->first('start_date') }}</p>
                    @endif
                </div>
                <div class="field">
                    <label for="fyEnd">Ends on <span class="req" aria-hidden="true">*</span></label>
                    <input type="date" id="fyEnd" name="end_date" value="{{ old('end_date', $year . '-12-31') }}" required
                           @if($bag->has('end_date')) aria-invalid="true" aria-describedby="fyEndError" @endif>
                    @if($bag->has('end_date'))
                        <p class="field-error" id="fyEndError"><x-icon concept="error" />{{ $bag->first('end_date') }}</p>
                    @endif
                </div>
            </div>
            <div>
                <button type="submit" class="btn btn--secondary"><x-icon concept="activate" /> Add and make active</button>
            </div>
        </form>
    </x-panel>
@else
    <p class="system-note system-note--info">
        <x-icon concept="info" />
        <span>FY {{ $active->year }} is the active fiscal year ({{ $active->start_date?->display() }} – {{ $active->end_date?->display() }}). You can add next year later in Settings › Fiscal years.</span>
    </p>
@endunless
