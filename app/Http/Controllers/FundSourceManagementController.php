<?php

namespace App\Http\Controllers;

use App\Models\FundSource;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Settings page for fund sources (fund_sources table), the funding
 * reference chosen on PAPs and their budget lines: list, add, edit,
 * activate/deactivate.
 *
 * Fund sources are never deleted here; deactivating one only removes it
 * from the choices offered on PAP forms (PapController lists active ones).
 *
 * The list needs fund-sources.view; every change needs
 * organization-management.update (route middleware in routes/web.php).
 */
class FundSourceManagementController extends Controller
{
    /**
     * Fund source list, newest first. Filters: ?search= (name, code or
     * description, literal match) and ?status=active|inactive.
     *
     * Route: GET /fund-sources (fund-sources.index). Returns the
     * "fund-sources.index" view with total/active/inactive counts.
     */
    public function index(Request $request)
    {
        $query = FundSource::query()->latest();

        // Name, code or description; "50%" or "a_b" match literally.
        $query->search($request->query('search'));

        // Link contract: ?status=active|inactive
        if (in_array($request->query('status'), ['active', 'inactive'], true)) {
            $query->where('is_active', $request->query('status') === 'active');
        }

        $fundSources = $query->paginate($this->perPage($request))->withQueryString();

        $counts = [
            'total' => FundSource::count(),
            'active' => FundSource::where('is_active', true)->count(),
            'inactive' => FundSource::where('is_active', false)->count(),
        ];

        return view('fund-sources.index', compact(
            'fundSources',
            'counts'
        ));
    }

    /**
     * Add a fund source (active from the start). The code is optional but
     * unique when given.
     *
     * Route: POST /fund-sources (fund-sources.store). Redirects back to the
     * list, keeping its filters.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'code' => [
                'nullable',
                'string',
                'max:60',
                'unique:fund_sources,code',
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

        $fundSource = FundSource::create([
            'code' => $validated['code'] ?? null,
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'is_active' => true,
        ]);

        return $this->backToList('fund-sources.index')
            ->with('success', "{$fundSource->name} added.");
    }

    /**
     * Edit a fund source's code, name and description (status is changed
     * with toggleStatus()).
     *
     * Route: PUT /fund-sources/{fundSource} (fund-sources.update). Redirects
     * back to the list.
     */
    public function update(Request $request, FundSource $fundSource)
    {
        $validated = $request->validate([
            'code' => [
                'nullable',
                'string',
                'max:60',
                Rule::unique('fund_sources', 'code')->ignore($fundSource->id),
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

        $fundSource->update($validated);

        return $this->backToList('fund-sources.index')
            ->with('success', "{$fundSource->name} saved.");
    }

    /**
     * Switch a fund source between active and inactive. Records that
     * already use the source are not changed.
     *
     * Route: POST /fund-sources/{fundSource}/toggle-status
     * (fund-sources.toggle-status). Redirects back to the list (dropping
     * the page number when a status filter is on).
     */
    public function toggleStatus(FundSource $fundSource)
    {
        $fundSource->update([
            'is_active' => ! $fundSource->is_active,
        ]);

        $message = $fundSource->is_active
            ? "{$fundSource->name} activated."
            : "{$fundSource->name} deactivated. It is no longer offered for new PAPs.";

        return $this->backToList('fund-sources.index', statusChanged: true)
            ->with('success', $message);
    }
}
