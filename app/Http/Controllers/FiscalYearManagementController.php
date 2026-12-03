<?php

namespace App\Http\Controllers;

use App\Models\FiscalYear;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Settings page for fiscal years (fiscal_years table): list, add, edit,
 * activate and close.
 *
 * A fiscal year is Draft, Active or Closed: years added here start as
 * Draft (the setup wizard creates its year as Active), a Draft or Active
 * year can be closed, and a Closed year can never be reopened. At most one
 * year is Active: activating one closes the previous Active year. The
 * Active year is the default scope of the
 * dashboards, task figures and reports (see
 * WorkflowProgressService::activeFiscalYear() and ReportService).
 *
 * The list needs fiscal-year-management.view; every change needs
 * organization-management.update (route middleware in routes/web.php).
 */
class FiscalYearManagementController extends Controller
{
    /**
     * Fiscal year list, newest year first, with each year's PAP count.
     * Filters: ?search= (year or status, literal match) and
     * ?status=draft|active|closed.
     *
     * Route: GET /fiscal-years (fiscal-years.index). Returns the
     * "fiscal-years.index" view with status counts and the active year.
     */
    public function index(Request $request)
    {
        $query = FiscalYear::query()
            ->withCount('paps')
            ->orderByDesc('year');

        // Year or status; "50%" or "a_b" match literally.
        $query->search($request->query('search'));

        // ?status=draft|active|closed (any case)
        $status = is_string($request->query('status')) ? ucfirst(strtolower($request->query('status'))) : null;

        if (in_array($status, ['Draft', 'Active', 'Closed'], true)) {
            $query->where('status', $status);
        }

        $fiscalYears = $query
            ->paginate($this->perPage($request))
            ->withQueryString();

        $counts = [
            'total' => FiscalYear::count(),
            'draft' => FiscalYear::where('status', 'Draft')->count(),
            'active' => FiscalYear::where('status', 'Active')->count(),
            'closed' => FiscalYear::where('status', 'Closed')->count(),
        ];

        $activeFiscalYear = FiscalYear::where('status', 'Active')->first();

        return view('fiscal-years.index', compact(
            'fiscalYears',
            'counts',
            'activeFiscalYear'
        ));
    }

    /**
     * Rules for a fiscal year. Also used by the setup wizard
     * (SetupWizardController::storeFiscalYear), so the two never drift.
     *
     * @return array<string, array<int, mixed>>
     */
    public static function rules(?FiscalYear $fiscalYear = null): array
    {
        return [
            'year' => [
                'required',
                'integer',
                'min:2000',
                'max:2100',
                Rule::unique('fiscal_years', 'year')->ignore($fiscalYear?->id),
            ],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after:start_date'],
        ];
    }

    /**
     * Add a fiscal year. New years always start as Draft; activation is a
     * separate, deliberate step.
     *
     * Route: POST /fiscal-years (fiscal-years.store). Redirects back to the
     * list, keeping its filters.
     */
    public function store(Request $request)
    {
        $validated = $request->validate(self::rules());

        $fiscalYear = FiscalYear::create([
            ...$validated,
            'status' => 'Draft',
        ]);

        return $this->backToList('fiscal-years.index')
            ->with('success', "FY {$fiscalYear->year} added as a draft. Activate it when the year starts.");
    }

    /**
     * Edit a fiscal year's year and start/end dates. The status is not
     * editable here (see activate() and close()).
     *
     * Route: PUT /fiscal-years/{fiscalYear} (fiscal-years.update). Redirects
     * back to the list.
     */
    public function update(Request $request, FiscalYear $fiscalYear)
    {
        $validated = $request->validate(self::rules($fiscalYear));

        $fiscalYear->update($validated);

        return $this->backToList('fiscal-years.index')
            ->with('success', "FY {$fiscalYear->year} saved.");
    }

    /**
     * Make this year the active fiscal year and close any other Active year,
     * in one transaction with the row locked.
     *
     * Route: PATCH /fiscal-years/{fiscalYear}/activate (fiscal-years.activate).
     * Redirects back to the list; refuses a Closed year.
     *
     * @throws ValidationException when the year was closed after the first check
     */
    public function activate(FiscalYear $fiscalYear)
    {
        // A closed year stays closed; say so instead of a validation error
        // (the page has no status field to attach it to).
        if ($fiscalYear->status === 'Closed') {
            return $this->backToList('fiscal-years.index')
                ->with('error', "FY {$fiscalYear->year} is closed and cannot be activated again.");
        }

        DB::transaction(function () use ($fiscalYear) {
            $fiscalYear = FiscalYear::whereKey($fiscalYear->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Re-check under the lock: someone may have closed it meanwhile.
            if ($fiscalYear->status === 'Closed') {
                throw ValidationException::withMessages([
                    'status' => 'A closed fiscal year cannot be activated.',
                ]);
            }

            // Only one Active year at a time.
            // The previous active year becomes Draft (inactive), not Closed.
            FiscalYear::where('status', 'Active')
                ->where('id', '!=', $fiscalYear->id)
                ->update(['status' => 'Draft']);

            $fiscalYear->update(['status' => 'Active']);
        });

        return $this->backToList('fiscal-years.index', statusChanged: true)
            ->with('success', "FY {$fiscalYear->year} is now the active fiscal year.");
    }

    /**
     * Close a Draft or Active fiscal year. Closing is final: activate()
     * refuses Closed years.
     *
     * Route: PATCH /fiscal-years/{fiscalYear}/close (fiscal-years.close).
     * Redirects back to the list (an info message if already closed).
     */
    public function close(FiscalYear $fiscalYear)
    {
        if ($fiscalYear->status === 'Closed') {
            return $this->backToList('fiscal-years.index')
                ->with('info', "FY {$fiscalYear->year} is already closed.");
        }

        $fiscalYear->update(['status' => 'Closed']);

        return $this->backToList('fiscal-years.index', statusChanged: true)
            ->with('success', "FY {$fiscalYear->year} closed.");
    }

    /**
     * Deactivate the current fiscal year by returning it to Draft.
     */
    public function deactivate(FiscalYear $fiscalYear)
    {
        if ($fiscalYear->status !== 'Active') {
            return $this->backToList('fiscal-years.index')
                ->with('info', "FY {$fiscalYear->year} is not currently active.");
        }

        $fiscalYear->update([
            'status' => 'Draft',
        ]);

        return $this->backToList('fiscal-years.index', statusChanged: true)
            ->with('success', "FY {$fiscalYear->year} has been deactivated.");
    }
}
