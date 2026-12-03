{{--
    Shared report filters.
    Expects: $filters, $fiscalYears, $offices, $divisions, $sections,
             $statusOptions, $dateRangeNote, $action, optional $type.
--}}
@php
    $fyValue = $filters['fiscal_year_id'] ?? '';
@endphp
<form method="GET" action="{{ $action }}" class="rpt-filters" aria-label="Report filters">
    <div class="field rpt-field">
        <label for="rpt-fy">Fiscal year</label>
        <select name="fiscal_year_id" id="rpt-fy" data-searchable>
            @foreach($fiscalYears as $fy)
                <option value="{{ $fy->id }}" @selected((string) $fyValue === (string) $fy->id)>
                    FY {{ $fy->year }}{{ $fy->status === 'Active' ? ' (Active)' : '' }}
                </option>
            @endforeach
            <option value="all" @selected($fyValue === 'all')>All fiscal years</option>
        </select>
    </div>

    @if($offices->count() > 1)
        <div class="field rpt-field">
            <label for="rpt-office">Sector</label>
            <select name="office_id" id="rpt-office" data-searchable>
                <option value="">All sectors</option>
                @foreach($offices as $office)
                    <option value="{{ $office->id }}" @selected($filters['office_id'] === $office->id)>{{ $office->name }}</option>
                @endforeach
            </select>
        </div>
    @endif

    @if($divisions->count() > 1)
        <div class="field rpt-field">
            <label for="rpt-division">Division</label>
            <select name="division_id" id="rpt-division" data-searchable>
                <option value="">All divisions</option>
                @foreach($divisions as $division)
                    <option value="{{ $division->id }}" @selected($filters['division_id'] === $division->id)>{{ $division->name }}</option>
                @endforeach
            </select>
        </div>
    @endif

    @if($sections->count() > 1)
        <div class="field rpt-field">
            <label for="rpt-section">Section</label>
            <select name="organizational_unit_id" id="rpt-section" data-searchable>
                <option value="">All sections</option>
                @foreach($sections as $section)
                    <option value="{{ $section->id }}" @selected($filters['organizational_unit_id'] === $section->id)>{{ $section->name }}</option>
                @endforeach
            </select>
        </div>
    @endif

    <div class="field rpt-field">
        <label for="rpt-from">From</label>
        <input type="date" name="date_from" id="rpt-from" value="{{ $filters['date_from']?->format('Y-m-d') }}" aria-describedby="rpt-date-note">
    </div>

    <div class="field rpt-field">
        <label for="rpt-to">To</label>
        <input type="date" name="date_to" id="rpt-to" value="{{ $filters['date_to']?->format('Y-m-d') }}" aria-describedby="rpt-date-note">
    </div>

    @if(!empty($statusOptions))
        <div class="field rpt-field">
            <label for="rpt-status">Status</label>
            <select name="status" id="rpt-status">
                <option value="">Any status</option>
                @foreach($statusOptions as $option)
                    <option value="{{ $option }}" @selected($filters['status'] === $option)>{{ $option }}</option>
                @endforeach
            </select>
        </div>
    @endif

    @if(($type ?? null) === 'task-completion')
        <div class="field rpt-field">
            <label for="rpt-group">Group by</label>
            <select name="group_by" id="rpt-group">
                @foreach(\App\Services\ReportService::GROUPINGS as $key => $label)
                    <option value="{{ $key }}" @selected($filters['group_by'] === $key)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
    @endif

    <div class="rpt-field rpt-field--actions btn-row">
        <button type="submit" class="btn btn--primary"><x-icon concept="apply" /> Apply</button>
        <a href="{{ $action }}" class="btn btn--ghost"><x-icon concept="reset" /> Reset</a>
    </div>

    @if($dateRangeNote)
        <p class="rpt-filters__note" id="rpt-date-note">Date range: {{ $dateRangeNote }}</p>
    @endif
</form>
