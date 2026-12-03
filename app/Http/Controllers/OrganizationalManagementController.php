<?php

namespace App\Http\Controllers;

use App\Models\Division;
use App\Models\Office;
use App\Models\OrganizationalUnit;
use App\Models\Position;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Organization: Sectors (offices) > Divisions > Sections (organizational
 * units), plus positions. The UI says Sector / Division / Section; the
 * tables keep their original names.
 *
 * The open tab lives in the URL (?tab=sectors|divisions|sections|positions)
 * so a reload, a pagination link or a redirect after saving lands on it.
 *
 * This hierarchy drives scoping across BROMS (PAP divisions, Sector Head
 * and Section visibility, user placement). Permissions come from route
 * middleware: organization-management.view for the page,
 * organization-management.create to add and organization-management.update
 * to edit or activate / deactivate. Records are never deleted here.
 */
class OrganizationalManagementController extends Controller
{
    /** Valid ?tab= values, in display order. */
    public const TABS = ['sectors', 'divisions', 'sections', 'positions'];

    /** Route {type} for organization.status => [tab, UI label]. */
    protected const TYPES = [
        'office' => ['sectors', 'Sector'],
        'division' => ['divisions', 'Division'],
        'unit' => ['sections', 'Section'],
        'position' => ['positions', 'Position'],
    ];

    /** Query keys kept when saving sends the person back to the list. */
    protected const KEPT_QUERY = [
        'search', 'status',
        'offices_per_page', 'divisions_per_page', 'units_per_page', 'positions_per_page',
    ];

    /**
     * The Organizational Management page (GET organization.index): four
     * paginated tables (sectors, divisions, sections, positions) with user
     * and child counts, active-only dropdown options for the add/edit forms,
     * and total / active counts per tab. Returns the
     * organizational-management.index view.
     */
    public function index(Request $request)
    {
        $search = is_string($request->query('search')) ? trim($request->query('search')) : '';
        $status = in_array($request->query('status'), ['active', 'inactive'], true) ? $request->query('status') : 'all';
        $tab = in_array($request->query('tab'), self::TABS, true) ? $request->query('tab') : 'sectors';

        // One search box for all four tables ("50%" or "a_b" match
        // literally); each table has its own page and rows-per-page keys
        // (offices_page / offices_per_page, ...), so paging one leaves the
        // others where they were.
        $offices = Office::withCount(['divisions', 'users'])
            ->search($search)
            ->when($status !== 'all', fn ($query) => $query->where('is_active', $status === 'active'))
            ->orderBy('name')
            ->paginate($this->perPage($request, 'offices_per_page'), ['*'], 'offices_page')
            ->withQueryString()
            ->appends(['tab' => 'sectors']);

        $divisions = Division::with('office')
            ->withCount(['organizationalUnits', 'users'])
            ->search($search)
            ->when($status !== 'all', fn ($query) => $query->where('is_active', $status === 'active'))
            ->orderBy('name')
            ->paginate($this->perPage($request, 'divisions_per_page'), ['*'], 'divisions_page')
            ->withQueryString()
            ->appends(['tab' => 'divisions']);

        $units = OrganizationalUnit::with([
            'division.office',
            'parent',
        ])
            ->withCount(['children', 'users'])
            ->search($search)
            ->when($status !== 'all', fn ($query) => $query->where('is_active', $status === 'active'))
            ->orderBy('name')
            ->paginate($this->perPage($request, 'units_per_page'), ['*'], 'units_page')
            ->withQueryString()
            ->appends(['tab' => 'sections']);

        $positions = Position::withCount('users')
            ->search($search)
            ->when($status !== 'all', fn ($query) => $query->where('is_active', $status === 'active'))
            ->orderBy('title')
            ->paginate($this->perPage($request, 'positions_per_page'), ['*'], 'positions_page')
            ->withQueryString()
            ->appends(['tab' => 'positions']);

        return view('organizational-management.index', [
            'offices' => $offices,
            'divisions' => $divisions,
            'units' => $units,
            'positions' => $positions,
            'officeOptions' => Office::where('is_active', true)
                ->orderBy('name')->get(),
            'divisionOptions' => Division::where('is_active', true)
                ->orderBy('name')->get(),
            'unitOptions' => OrganizationalUnit::where('is_active', true)
                ->orderBy('name')->get(),
            'counts' => [
                'offices' => Office::count(),
                'divisions' => Division::count(),
                'units' => OrganizationalUnit::count(),
                'positions' => Position::count(),
            ],
            'activeCounts' => [
                'offices' => Office::where('is_active', true)->count(),
                'divisions' => Division::where('is_active', true)->count(),
                'units' => OrganizationalUnit::where('is_active', true)->count(),
                'positions' => Position::where('is_active', true)->count(),
            ],
            'search' => $search,
            'status' => $status,
            'tab' => $tab,
        ]);
    }

    /**
     * Back to the list on the given tab, keeping the search and status the
     * person had (when they came from this page).
     */
    protected function toTab(string $tab, string $message): RedirectResponse
    {
        $query = [];
        $previous = url()->previous();
        $index = route('organization.index');

        // Only KEPT_QUERY keys carry over from the previous URL; page numbers
        // and anything else in it are dropped.
        if (str_starts_with($previous, $index)) {
            parse_str((string) parse_url($previous, PHP_URL_QUERY), $query);
            $query = array_intersect_key($query, array_flip(self::KEPT_QUERY));
        }

        return redirect()
            ->route('organization.index', array_merge($query, ['tab' => $tab]))
            ->with('success', $message);
    }

    /* =====================================================
       SECTORS (offices)
    ===================================================== */

    /**
     * Rules for a sector (office). Also used by the setup wizard
     * (SetupWizardController::storeSector), so the two never drift.
     *
     * @return array<string, array<int, mixed>>
     */
    public static function officeRules(?Office $office = null): array
    {
        return [
            'name' => ['required', 'string', 'max:180'],
            'code' => ['nullable', 'string', 'max:50', Rule::unique('offices', 'code')->ignore($office?->id)],
            'description' => ['nullable', 'string'],
        ];
    }

    /**
     * Add a sector (POST organization.offices.store; organization-management.create).
     * Returns to the Sectors tab.
     */
    public function storeOffice(Request $request)
    {
        $validated = $request->validate(self::officeRules());

        $office = Office::create($validated);

        return $this->toTab('sectors', "Sector {$office->name} added.");
    }

    /**
     * Save a sector's name, code and description
     * (PUT organization.offices.update; organization-management.update).
     * Returns to the Sectors tab.
     */
    public function updateOffice(Request $request, Office $office)
    {
        $validated = $request->validate(self::officeRules($office));

        $office->update($validated);

        return $this->toTab('sectors', "Sector {$office->name} saved.");
    }

    /* =====================================================
       DIVISIONS
    ===================================================== */

    /**
     * Rules for a division. Also used by the setup wizard
     * (SetupWizardController::storeDivision, where the sector is required).
     *
     * @return array<string, array<int, mixed>>
     */
    public static function divisionRules(?Division $division = null): array
    {
        return [
            'office_id' => ['nullable', 'exists:offices,id'],
            'name' => ['required', 'string', 'max:180'],
            'code' => ['nullable', 'string', 'max:50', Rule::unique('divisions', 'code')->ignore($division?->id)],
            'description' => ['nullable', 'string'],
        ];
    }

    /**
     * Add a division, optionally under a sector
     * (POST organization.divisions.store; organization-management.create).
     * Returns to the Divisions tab.
     */
    public function storeDivision(Request $request)
    {
        $validated = $request->validate(self::divisionRules());

        $division = Division::create($validated);

        return $this->toTab('divisions', "Division {$division->name} added.");
    }

    /**
     * Save a division, including moving it to another sector
     * (PUT organization.divisions.update; organization-management.update).
     * Returns to the Divisions tab.
     */
    public function updateDivision(Request $request, Division $division)
    {
        $validated = $request->validate(self::divisionRules($division));

        $division->update($validated);

        return $this->toTab('divisions', "Division {$division->name} saved.");
    }

    /* =====================================================
       SECTIONS (organizational units)
    ===================================================== */

    /**
     * Add a section, optionally under a division and a parent section
     * (POST organization.units.store; organization-management.create).
     * When both a division and a parent are chosen, a parent that belongs
     * to another division is refused (see parentOutsideDivision()). Returns
     * to the Sections tab, or back to the form with an error.
     */
    public function storeUnit(Request $request)
    {
        $validated = $request->validate([
            'division_id' => ['nullable', 'exists:divisions,id'],
            'parent_id' => ['nullable', 'exists:organizational_units,id'],
            'name' => ['required', 'string', 'max:180'],
            'unit_type' => ['nullable', 'string', 'max:80'],
            'description' => ['nullable', 'string'],
        ]);

        if ($this->parentOutsideDivision($validated)) {
            return back()
                ->withErrors([
                    'parent_id' => 'The parent section must belong to the selected division.',
                ])
                ->withInput();
        }

        $unit = OrganizationalUnit::create($validated);

        return $this->toTab('sections', "Section {$unit->name} added.");
    }

    /**
     * Save a section (PUT organization.units.update;
     * organization-management.update). A section cannot be its own parent,
     * and when both a division and a parent are chosen, a parent in another
     * division is refused (see parentOutsideDivision()). Only direct
     * self-parenting is blocked; deeper cycles are not checked here.
     */
    public function updateUnit(Request $request, OrganizationalUnit $unit)
    {
        $validated = $request->validate([
            'division_id' => ['nullable', 'exists:divisions,id'],
            'parent_id' => [
                'nullable',
                'exists:organizational_units,id',
                Rule::notIn([$unit->id]),
            ],
            'name' => ['required', 'string', 'max:180'],
            'unit_type' => ['nullable', 'string', 'max:80'],
            'description' => ['nullable', 'string'],
        ], [
            'parent_id.not_in' => 'A section cannot be its own parent.',
        ]);

        if ($this->parentOutsideDivision($validated)) {
            return back()
                ->withErrors([
                    'parent_id' => 'The parent section must belong to the selected division.',
                ])
                ->withInput();
        }

        $unit->update($validated);

        return $this->toTab('sections', "Section {$unit->name} saved.");
    }

    /**
     * True when the chosen parent section belongs to a different division
     * than the one chosen for the section. A parent with no division, or a
     * form with no parent or no division, passes.
     *
     * @param  array<string, mixed>  $validated  validated section fields
     */
    protected function parentOutsideDivision(array $validated): bool
    {
        if (empty($validated['parent_id']) || empty($validated['division_id'])) {
            return false;
        }

        $parent = OrganizationalUnit::findOrFail($validated['parent_id']);

        return $parent->division_id && (int) $parent->division_id !== (int) $validated['division_id'];
    }

    /* =====================================================
       POSITIONS
    ===================================================== */

    /**
     * Add a position title with an optional salary grade
     * (POST organization.positions.store; organization-management.create).
     * Returns to the Positions tab.
     */
    public function storePosition(Request $request)
    {
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:180'],
            'salary_grade' => ['nullable', 'string', 'max:30'],
        ]);

        $position = Position::create($validated);

        return $this->toTab('positions', "Position {$position->title} added.");
    }

    /**
     * Save a position (PUT organization.positions.update;
     * organization-management.update). Returns to the Positions tab.
     */
    public function updatePosition(Request $request, Position $position)
    {
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:180'],
            'salary_grade' => ['nullable', 'string', 'max:30'],
        ]);

        $position->update($validated);

        return $this->toTab('positions', "Position {$position->title} saved.");
    }

    /* =====================================================
       ACTIVATE / DEACTIVATE
    ===================================================== */

    /**
     * Activate or deactivate a sector, division, section or position
     * (PATCH organization.status; organization-management.update). {type} is
     * office|division|unit|position; any other value is a 404. Returns to
     * the matching tab.
     */
    public function toggleStatus(Request $request, string $type, int $id)
    {
        // Whitelist of route {type} values, so no other model can be toggled.
        $models = [
            'office' => Office::class,
            'division' => Division::class,
            'unit' => OrganizationalUnit::class,
            'position' => Position::class,
        ];

        abort_unless(isset($models[$type]), 404);

        $record = $models[$type]::findOrFail($id);

        $record->update([
            'is_active' => ! $record->is_active,
        ]);

        [$tab, $label] = self::TYPES[$type];
        // Positions have a title instead of a name.
        $name = $record->name ?? $record->title;

        return $this->toTab(
            $tab,
            "{$label} {$name} ".($record->is_active ? 'activated.' : 'deactivated.')
        );
    }
}
