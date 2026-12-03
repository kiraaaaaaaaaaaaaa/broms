<?php

namespace App\Http\Controllers;

use App\Models\Program;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Settings > Programs: the reference list of programs that every PAP is
 * filed under (paps.program_id) and that output categories belong to.
 *
 * The list needs programs.view; adding, editing and activating /
 * deactivating need organization-management.update (route groups in
 * routes/web.php). Programs are never deleted here, only deactivated, so
 * existing PAPs keep their program while new PAPs can no longer pick it.
 */
class ProgramManagementController extends Controller
{
    /**
     * GET /programs (programs.index). Paginated program list with output
     * counts, search, an ?status=active|inactive filter and totals for the
     * summary cards.
     *
     * @return \Illuminate\View\View programs.index
     */
    public function index(Request $request)
    {
        $query = Program::query()->withCount('outputs');

        // Name, code or description; "50%" or "a_b" match literally.
        $query->search($request->query('search'));

        // Link contract: ?status=active|inactive
        if (in_array($request->query('status'), ['active', 'inactive'], true)) {
            $query->where('is_active', $request->query('status') === 'active');
        }

        $programs = $query
            ->orderBy('name')
            ->paginate($this->perPage($request))
            ->withQueryString();

        $counts = [
            'total' => Program::count(),
            'active' => Program::where('is_active', true)->count(),
            'inactive' => Program::where('is_active', false)->count(),
        ];

        return view('programs.index', compact(
            'programs',
            'counts'
        ));
    }

    /**
     * POST /programs (programs.store). Adds an active program; the code is
     * optional but must be unique. Redirects back to the list, keeping its
     * filters and page.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'code' => [
                'nullable',
                'string',
                'max:60',
                'unique:programs,code',
            ],
            'name' => [
                'required',
                'string',
                'max:180',
            ],
            'description' => [
                'nullable',
                'string',
            ],
        ]);

        $validated['is_active'] = true;

        $program = Program::create($validated);

        return $this->backToList('programs.index')
            ->with('success', "{$program->name} added.");
    }

    /**
     * PUT /programs/{program} (programs.update). Saves the program's code,
     * name and description; the active flag is changed only by toggleStatus.
     */
    public function update(Request $request, Program $program)
    {
        $validated = $request->validate([
            'code' => [
                'nullable',
                'string',
                'max:60',
                Rule::unique('programs', 'code')->ignore($program->id),
            ],
            'name' => [
                'required',
                'string',
                'max:180',
            ],
            'description' => [
                'nullable',
                'string',
            ],
        ]);

        $program->update($validated);

        return $this->backToList('programs.index')
            ->with('success', "{$program->name} saved.");
    }

    /**
     * POST /programs/{program}/toggle-status (programs.toggle-status).
     * Activates or deactivates the program. Inactive programs are left out
     * of the PAP form's program list. The redirect drops the page number when
     * the list is filtered by status, since the row may have left that list.
     */
    public function toggleStatus(Program $program)
    {
        $program->update([
            'is_active' => ! $program->is_active,
        ]);

        $message = $program->is_active
            ? "{$program->name} activated."
            : "{$program->name} deactivated. It is no longer offered for new PAPs.";

        return $this->backToList('programs.index', statusChanged: true)
            ->with('success', $message);
    }
}
