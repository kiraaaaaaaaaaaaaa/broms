<?php

namespace App\Http\Controllers;

use App\Models\Division;
use App\Models\FiscalYear;
use App\Models\FundSource;
use App\Models\Office;
use App\Models\OrganizationalUnit;
use App\Models\Position;
use App\Models\Program;
use App\Models\SystemSetting;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * First-time setup after "Switch to Production" (permission system.manage,
 * routes in routes/system.php). EnsureSystemReady sends administrators here
 * until it is finished. Records are created with the same models and the
 * same rules as Settings > Offices & divisions / Fiscal years / Programs /
 * Fund sources, so everything can be edited there later.
 *
 * Routes are blocked while impersonating (not-impersonating). Every action
 * first checks alreadyDone(): once SystemSetting::SETUP_COMPLETED_AT is set
 * (or the system is not in Production mode) the wizard only redirects to
 * Settings. Actions for a later step also check lockedRedirect(), so the
 * required steps are done in order.
 */
class SetupWizardController extends Controller
{
    /**
     * The steps in order. "required" steps must be complete before later
     * steps open. "numbering" only shows the control-number formats
     * (Settings > System settings > Numbering).
     *
     * @var array<string, array{label: string, title: string, intro: string, required: bool}>
     */
    public const STEPS = [
        'sectors' => [
            'label' => 'Sectors',
            'title' => 'Add your sectors',
            'intro' => 'Sectors are the big parts of the office, for example "Revenue Operations Sector". Add at least one. You can add more later in Settings › Offices & divisions.',
            'required' => true,
        ],
        'divisions' => [
            'label' => 'Divisions',
            'title' => 'Add your divisions',
            'intro' => 'Each division belongs to a sector. Add at least one. Sections inside a division are optional.',
            'required' => true,
        ],
        'fiscal-year' => [
            'label' => 'Fiscal year',
            'title' => 'Set the active fiscal year',
            'intro' => 'PAPs, budgets and reports are filed under the active fiscal year. Usually this is the current year.',
            'required' => true,
        ],
        'numbering' => [
            'label' => 'Numbering',
            'title' => 'Optional: how control numbers look',
            'intro' => 'BROMS gives every document, task and PAP its own control number. These are the formats it will use. Most offices keep them; you can change them any time in Settings.',
            'required' => false,
        ],
        'extras' => [
            'label' => 'Optional extras',
            'title' => 'Optional: positions, fund sources and programs',
            'intro' => 'You can add these now or later in Settings. Skip this step if you are not sure.',
            'required' => false,
        ],
        'done' => [
            'label' => 'Done',
            'title' => 'You are ready to start',
            'intro' => 'Check the summary below, then open BROMS. Next, add user accounts in Settings › Users.',
            'required' => false,
        ],
    ];

    /**
     * GET /setup (setup.index): the first step that still needs something.
     * When every required step is complete it opens the optional extras step.
     */
    public function index(): RedirectResponse
    {
        if ($done = $this->alreadyDone()) {
            return $done;
        }

        // Keep messages meant for the wizard page (e.g. "BROMS is now in
        // Production mode") through this extra redirect.
        session()->reflash();

        return redirect()->route('setup.step', $this->firstIncomplete() ?? 'extras');
    }

    /**
     * GET /setup/{step} (setup.step). Renders one wizard step with the step
     * list, previous / next links, which steps are complete, and the step's
     * own data (stepData). A step after an unfinished required step
     * redirects to that step instead.
     *
     * @return View|RedirectResponse setup.step
     */
    public function show(string $step): View|RedirectResponse
    {
        if ($done = $this->alreadyDone()) {
            return $done;
        }

        if ($locked = $this->lockedRedirect($step)) {
            return $locked;
        }

        $keys = array_keys(self::STEPS);
        $position = array_search($step, $keys, true);

        return view('setup.step', [
            'step' => $step,
            'steps' => self::STEPS,
            'meta' => self::STEPS[$step],
            'number' => $position + 1,
            'total' => count($keys),
            'previous' => $keys[$position - 1] ?? null,
            'next' => $keys[$position + 1] ?? null,
            'complete' => array_map(fn (string $key): bool => $this->isComplete($key), array_combine($keys, $keys)),
            'firstIncomplete' => $this->firstIncomplete(),
            ...$this->stepData($step),
        ]);
    }

    /* ------------------------------------------------------------------
     | Step 1: sectors
     * ------------------------------------------------------------------ */

    /**
     * POST /setup/sectors (setup.sectors.store). Adds an active sector (an
     * offices row). Errors use the "sector" bag. Sectors are the first step,
     * so no lock check is needed.
     */
    public function storeSector(Request $request): RedirectResponse
    {
        if ($done = $this->alreadyDone()) {
            return $done;
        }

        // Same rules as Settings › Offices & divisions.
        $validated = $request->validateWithBag('sector', OrganizationalManagementController::officeRules());

        $office = Office::create($validated + ['is_active' => true]);

        return redirect()->route('setup.step', 'sectors')->with('success', "Sector {$office->name} added.");
    }

    /* ------------------------------------------------------------------
     | Step 2: divisions and sections
     * ------------------------------------------------------------------ */

    /**
     * POST /setup/divisions (setup.divisions.store). Adds an active division
     * under a sector and, optionally, its sections (one per line in the
     * "sections" textarea; blanks and duplicates ignored, at most 30, each up
     * to 180 characters) as organizational_units of type Section, in one
     * transaction. Errors use the "division" bag.
     */
    public function storeDivision(Request $request): RedirectResponse
    {
        if ($done = $this->alreadyDone()) {
            return $done;
        }

        if ($locked = $this->lockedRedirect('divisions')) {
            return $locked;
        }

        // Same rules as Settings › Offices & divisions, except that the
        // sector is required here, and sections can be added in one go.
        $validated = $request->validateWithBag('division', [
            ...OrganizationalManagementController::divisionRules(),
            'office_id' => ['required', 'integer', 'exists:offices,id'],
            'sections' => ['nullable', 'string', 'max:4000'],
        ], [
            'office_id.required' => 'Choose the sector this division belongs to.',
        ]);

        $sections = collect(preg_split('/\r\n|\r|\n/', (string) ($validated['sections'] ?? '')))
            ->map(fn ($line) => trim($line))
            ->filter()
            ->unique()
            ->values();

        if ($sections->contains(fn ($name) => mb_strlen($name) > 180)) {
            return back()->withErrors(['sections' => 'Each section name can be at most 180 characters.'], 'division')->withInput();
        }

        if ($sections->count() > 30) {
            return back()->withErrors(['sections' => 'Add at most 30 sections at a time.'], 'division')->withInput();
        }

        $division = DB::transaction(function () use ($validated, $sections) {
            $division = Division::create([
                'office_id' => $validated['office_id'],
                'name' => $validated['name'],
                'code' => $validated['code'] ?? null,
                'is_active' => true,
            ]);

            foreach ($sections as $name) {
                OrganizationalUnit::create([
                    'division_id' => $division->id,
                    'name' => $name,
                    'unit_type' => 'Section',
                    'is_active' => true,
                ]);
            }

            return $division;
        });

        $message = "Division {$division->name} added"
            .($sections->isNotEmpty() ? ' with '.$sections->count().' '.Str::plural('section', $sections->count()) : '').'.';

        return redirect()->route('setup.step', 'divisions')->with('success', $message);
    }

    /**
     * POST /setup/sections (setup.sections.store). Adds one active section
     * to an existing division. Field names are prefixed (section_*) because
     * this form shares the page with the division form. Errors use the
     * "section" bag.
     */
    public function storeSection(Request $request): RedirectResponse
    {
        if ($done = $this->alreadyDone()) {
            return $done;
        }

        if ($locked = $this->lockedRedirect('divisions')) {
            return $locked;
        }

        $validated = $request->validateWithBag('section', [
            'section_division_id' => ['required', 'integer', 'exists:divisions,id'],
            'section_name' => ['required', 'string', 'max:180'],
        ], [
            'section_division_id.required' => 'Choose the division this section belongs to.',
            'section_name.required' => 'Enter the section name.',
        ]);

        $unit = OrganizationalUnit::create([
            'division_id' => $validated['section_division_id'],
            'name' => $validated['section_name'],
            'unit_type' => 'Section',
            'is_active' => true,
        ]);

        return redirect()->route('setup.step', 'divisions')->with('success', "Section {$unit->name} added.");
    }

    /* ------------------------------------------------------------------
     | Step 3: fiscal year
     * ------------------------------------------------------------------ */

    /**
     * POST /setup/fiscal-year (setup.fiscal-year.store). Adds a fiscal year
     * and makes it the only Active one: any previously active year is set to
     * Closed in the same transaction. Errors use the "fiscalYear" bag.
     */
    public function storeFiscalYear(Request $request): RedirectResponse
    {
        if ($done = $this->alreadyDone()) {
            return $done;
        }

        if ($locked = $this->lockedRedirect('fiscal-year')) {
            return $locked;
        }

        // Same rules as Settings › Fiscal years; the new year becomes the
        // active one (as FiscalYearManagementController::activate).
        $validated = $request->validateWithBag('fiscalYear', FiscalYearManagementController::rules(), [
            'year.unique' => 'This fiscal year already exists. Make it active below instead.',
            'end_date.after' => 'The end date must be after the start date.',
        ]);

        $fiscalYear = DB::transaction(function () use ($validated) {
            FiscalYear::where('status', 'Active')->update(['status' => 'Closed']);

            return FiscalYear::create($validated + ['status' => 'Active']);
        });

        return redirect()->route('setup.step', 'fiscal-year')->with('success', "FY {$fiscalYear->year} added and set as the active fiscal year.");
    }

    /**
     * PATCH /setup/fiscal-year/{fiscalYear}/activate
     * (setup.fiscal-year.activate). Makes an existing, not closed fiscal year
     * the active one and closes the previously active year. A Closed year
     * cannot be reopened.
     */
    public function activateFiscalYear(FiscalYear $fiscalYear): RedirectResponse
    {
        if ($done = $this->alreadyDone()) {
            return $done;
        }

        if ($locked = $this->lockedRedirect('fiscal-year')) {
            return $locked;
        }

        if ($fiscalYear->status === 'Closed') {
            return redirect()->route('setup.step', 'fiscal-year')->with('error', "FY {$fiscalYear->year} is closed and cannot be activated again.");
        }

        DB::transaction(function () use ($fiscalYear) {
            FiscalYear::where('status', 'Active')->where('id', '!=', $fiscalYear->id)->update(['status' => 'Closed']);
            $fiscalYear->update(['status' => 'Active']);
        });

        return redirect()->route('setup.step', 'fiscal-year')->with('success', "FY {$fiscalYear->year} is now the active fiscal year.");
    }

    /* ------------------------------------------------------------------
     | Step 4: optional extras
     * ------------------------------------------------------------------ */

    /**
     * POST /setup/extras/{type} (setup.extras.store). Adds an active
     * position, fund source or program from the optional extras step.
     *
     * @param  string  $type  'positions', 'fund-sources' or 'programs' (route-constrained; anything else 404s)
     */
    public function storeExtra(Request $request, string $type): RedirectResponse
    {
        if ($done = $this->alreadyDone()) {
            return $done;
        }

        if ($locked = $this->lockedRedirect('extras')) {
            return $locked;
        }

        // Same rules as the Positions / Fund sources / Programs screens. The
        // three forms share one page, so their fields have distinct names.
        switch ($type) {
            case 'positions':
                $validated = $request->validateWithBag('position', [
                    'title' => ['required', 'string', 'max:180'],
                    'salary_grade' => ['nullable', 'string', 'max:30'],
                ], ['title.required' => 'Enter the position title.']);
                $record = Position::create($validated + ['is_active' => true]);
                $message = "Position {$record->title} added.";
                break;

            case 'fund-sources':
                $validated = $request->validateWithBag('fundSource', [
                    'fund_code' => ['nullable', 'string', 'max:60', 'unique:fund_sources,code'],
                    'fund_name' => ['required', 'string', 'max:180'],
                ], ['fund_name.required' => 'Enter the fund source name.']);
                $record = FundSource::create([
                    'code' => $validated['fund_code'] ?? null,
                    'name' => $validated['fund_name'],
                    'is_active' => true,
                ]);
                $message = "Fund source {$record->name} added.";
                break;

            case 'programs':
                $validated = $request->validateWithBag('program', [
                    'program_code' => ['nullable', 'string', 'max:60', 'unique:programs,code'],
                    'program_name' => ['required', 'string', 'max:180'],
                ], ['program_name.required' => 'Enter the program name.']);
                $record = Program::create([
                    'code' => $validated['program_code'] ?? null,
                    'name' => $validated['program_name'],
                    'is_active' => true,
                ]);
                $message = "Program {$record->name} added.";
                break;

            default:
                abort(404);
        }

        return redirect()->route('setup.step', 'extras')->with('success', $message);
    }

    /* ------------------------------------------------------------------
     | Step 5: finish
     * ------------------------------------------------------------------ */

    /**
     * POST /setup/finish (setup.finish). Once every required step is
     * complete, stores SETUP_COMPLETED_AT in system settings (which ends the
     * EnsureSystemReady redirects) and opens the dashboard with the quick
     * tour (?tour=1).
     */
    public function finish(): RedirectResponse
    {
        if ($done = $this->alreadyDone()) {
            return $done;
        }

        if (($missing = $this->firstIncomplete()) !== null) {
            return redirect()->route('setup.step', $missing)
                ->with('error', 'Finish this step first: '.self::STEPS[$missing]['title'].'.');
        }

        SystemSetting::set(SystemSetting::SETUP_COMPLETED_AT, now()->toIso8601String());

        return redirect()
            ->route('dashboard', ['tour' => 1])
            ->with('success', 'Setup complete. Welcome to BROMS! Next, add user accounts in Settings › Users.');
    }

    /* ------------------------------------------------------------------
     | Internals
     * ------------------------------------------------------------------ */

    /**
     * Outside Production setup there is nothing to do here.
     * Returns a redirect to Settings > System when setup is not needed (not
     * in Production mode, or already finished), or null to carry on.
     */
    private function alreadyDone(): ?RedirectResponse
    {
        if (SystemSetting::needsSetup()) {
            return null;
        }

        return redirect()->route('system.index')->with('info', 'Setup is already complete. Change the organization in Settings.');
    }

    /**
     * Whether a step's requirement is met, read from the database: at least
     * one sector, at least one division, an Active fiscal year. The optional
     * steps always count as complete; "done" never does.
     */
    private function isComplete(string $step): bool
    {
        return match ($step) {
            'sectors' => Office::query()->exists(),
            'divisions' => Division::query()->exists(),
            'fiscal-year' => FiscalYear::where('status', 'Active')->exists(),
            'numbering', 'extras' => true,
            default => false,
        };
    }

    /** The first required step that is not complete yet. */
    private function firstIncomplete(): ?string
    {
        foreach (self::STEPS as $key => $meta) {
            if ($meta['required'] && ! $this->isComplete($key)) {
                return $key;
            }
        }

        return null;
    }

    /**
     * Steps after an unfinished required step stay closed.
     * Returns a redirect to the first unfinished required step, or null when
     * $step is open. An unknown step aborts with 404.
     */
    private function lockedRedirect(string $step): ?RedirectResponse
    {
        if (! isset(self::STEPS[$step])) {
            abort(404);
        }

        $missing = $this->firstIncomplete();
        $keys = array_keys(self::STEPS);

        if ($missing !== null && array_search($step, $keys, true) > array_search($missing, $keys, true)) {
            return redirect()->route('setup.step', $missing)
                ->with('info', 'Finish this step first: '.self::STEPS[$missing]['title'].'.');
        }

        return null;
    }

    /**
     * View data specific to one step: the records entered so far, the
     * numbering formats (SystemSettingsController::numberingData) or, on the
     * last step, record counts and the active fiscal year for the summary.
     *
     * @return array<string, mixed>
     */
    private function stepData(string $step): array
    {
        return match ($step) {
            'sectors' => [
                'offices' => Office::orderBy('name')->get(),
            ],
            'divisions' => [
                'offices' => Office::orderBy('name')->get(),
                'divisions' => Division::with(['office:id,name'])->withCount('organizationalUnits')->orderBy('name')->get(),
            ],
            'fiscal-year' => [
                'fiscalYears' => FiscalYear::orderByDesc('year')->get(),
            ],
            'numbering' => SystemSettingsController::numberingData(),
            'extras' => [
                'positions' => Position::orderBy('title')->get(),
                'fundSources' => FundSource::orderBy('name')->get(),
                'programs' => Program::orderBy('name')->get(),
            ],
            'done' => [
                'summary' => [
                    'Sectors' => Office::count(),
                    'Divisions' => Division::count(),
                    'Sections' => OrganizationalUnit::count(),
                    'Positions' => Position::count(),
                    'Fund sources' => FundSource::count(),
                    'Programs' => Program::count(),
                ],
                'activeFiscalYear' => FiscalYear::where('status', 'Active')->first(),
            ],
            default => [],
        };
    }
}
