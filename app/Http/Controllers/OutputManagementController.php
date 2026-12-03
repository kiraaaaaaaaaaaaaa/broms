<?php

namespace App\Http\Controllers;

use App\Models\OutputCategory;
use App\Models\Program;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Outputs (output_categories) of one program, managed from the program's
 * Outputs page (/programs/{program}/outputs). Each PAP must pick an output
 * that belongs to its program (PapController validation), so this list is
 * the reference data behind that choice.
 *
 * Permissions are enforced by route middleware: listing needs programs.view
 * and outputs.view. Adding (outputs.create), editing and activating /
 * deactivating (outputs.update) are all inside the
 * organization-management.update group, so they also need that permission.
 * Outputs are never deleted here, only deactivated.
 */
class OutputManagementController extends Controller
{
    /**
     * List the program's outputs (GET programs.outputs.index) with search,
     * an active/inactive filter and totals for the summary strip. Returns
     * the outputs.index view.
     */
    public function index(Request $request, Program $program)
    {
        $status = in_array($request->query('status'), ['active', 'inactive'], true) ? $request->query('status') : null;

        $outputs = $program->outputs()
            // Code, name or description; "50%" or "a_b" match literally.
            ->search($request->query('search'))
            // Link contract: ?status=active|inactive
            ->when($status !== null, fn ($query) => $query->where('is_active', $status === 'active'))
            ->orderBy('name')
            ->paginate($this->perPage($request))
            ->withQueryString();

        $counts = [
            'total' => $program->outputs()->count(),
            'active' => $program->outputs()->where('is_active', true)->count(),
            'inactive' => $program->outputs()->where('is_active', false)->count(),
        ];

        return view('outputs.index', compact(
            'program',
            'outputs',
            'counts'
        ));
    }

    /**
     * Add an output to the program, active from the start
     * (POST programs.outputs.store). The code, when given, is unique across
     * all programs. Redirects back to the list, keeping its filters.
     */
    public function store(Request $request, Program $program)
    {
        $validated = $request->validate([
            'code' => [
                'nullable',
                'string',
                'max:60',
                Rule::unique('output_categories', 'code'),
            ],
            'name' => ['required', 'string', 'max:180'],
            'description' => ['nullable', 'string'],
        ]);

        $output = $program->outputs()->create([
            ...$validated,
            'is_active' => true,
        ]);

        return $this->backToList('programs.outputs.index', $program)
            ->with('success', "{$output->name} added to {$program->name}.");
    }

    /**
     * Save an output's code, name and description
     * (PUT programs.outputs.update). Redirects back to the list.
     */
    public function update(Request $request, Program $program, OutputCategory $output)
    {
        // The two route bindings are independent; refuse an output that is
        // not under the program in the URL.
        abort_unless((int) $output->program_id === (int) $program->id, 404);

        $validated = $request->validate([
            'code' => [
                'nullable',
                'string',
                'max:60',
                Rule::unique('output_categories', 'code')->ignore($output->id),
            ],
            'name' => ['required', 'string', 'max:180'],
            'description' => ['nullable', 'string'],
        ]);

        $output->update($validated);

        return $this->backToList('programs.outputs.index', $program)
            ->with('success', "{$output->name} saved.");
    }

    /**
     * Flip an output between active and inactive
     * (POST programs.outputs.toggle-status). Redirects back to the list,
     * dropping the page number when a status filter is on, since the row
     * may have left the filtered list.
     */
    public function toggleStatus(Program $program, OutputCategory $output)
    {
        // Same program/output pairing check as update().
        abort_unless((int) $output->program_id === (int) $program->id, 404);

        $output->update([
            'is_active' => ! $output->is_active,
        ]);

        return $this->backToList('programs.outputs.index', $program, statusChanged: true)
            ->with('success', $output->is_active
                ? "{$output->name} activated."
                : "{$output->name} deactivated. It is no longer offered for new PAPs.");
    }
}
