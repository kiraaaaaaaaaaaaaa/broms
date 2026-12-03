<?php

namespace App\Http\Controllers;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Settings > Roles: create, edit and delete roles and choose the
 * permissions each role grants (permission_role pivot via
 * Role::permissions). Permissions drive route `can:` middleware and most
 * Gate checks. Some access is decided by role NAME instead: the
 * administrator bypass (Gate::before in AppServiceProvider, Roles::ADMIN)
 * and PapScope::level() ('Sector Head', 'Division Head', 'Supervisor'), so
 * renaming a system role changes access for everyone who holds it.
 *
 * Routes in routes/web.php need role-management.view / .create / .update /
 * .delete and are blocked while impersonating (not-impersonating), so an
 * administrator acting as someone else cannot change roles. System roles
 * (is_system) can be edited but never deleted.
 */
class RoleManagementController extends Controller
{
    /**
     * GET /role-management (roles.index). Paginated roles with their user
     * counts and permissions, the full permission list grouped by module for
     * the role form, and system / custom totals.
     *
     * @return \Illuminate\View\View roles.index
     */
    public function index(Request $request)
    {
        $query = Role::withCount('users')
            ->with('permissions')
            ->orderBy('name');

        // Name or description; "50%" or "a_b" match literally.
        $query->search($request->query('search'));

        $roles = $query->paginate($this->perPage($request))->withQueryString();

        $permissions = Permission::orderBy('module')
            ->orderBy('name')
            ->get()
            ->groupBy('module');

        $counts = [
            'total' => Role::count(),
            'system' => Role::where('is_system', true)->count(),
            'custom' => Role::where('is_system', false)->count(),
        ];

        return view('roles.index', compact(
            'roles',
            'permissions',
            'counts'
        ));
    }

    /**
     * POST /role-management (roles.store). Creates a custom role
     * (is_system false) with the chosen permissions, in one transaction.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:100',
                'unique:roles,name',
            ],
            'description' => ['nullable', 'string'],
            'permission_ids' => ['nullable', 'array'],
            'permission_ids.*' => [
                'integer',
                'exists:permissions,id',
            ],
        ]);

        $role = DB::transaction(function () use ($validated) {
            $role = Role::create([
                'name' => $validated['name'],
                'description' => $validated['description'] ?? null,
                'is_system' => false,
            ]);

            $role->permissions()->sync(
                $validated['permission_ids'] ?? []
            );

            return $role;
        });

        return $this->backToList('roles.index')
            ->with('success', "Role {$role->name} created.");
    }

    /**
     * PUT /role-management/{role} (roles.update). Saves the role's name and
     * description and replaces its permission set with the submitted one (an
     * empty selection removes every permission), in one transaction. Applies
     * to system roles too; renaming a system role breaks the name-based
     * checks (Roles::ADMIN bypass, PapScope levels) for its holders.
     */
    public function update(Request $request, Role $role)
    {
        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:100',
                Rule::unique('roles', 'name')->ignore($role->id),
            ],
            'description' => ['nullable', 'string'],
            'permission_ids' => ['nullable', 'array'],
            'permission_ids.*' => [
                'integer',
                'exists:permissions,id',
            ],
        ]);

        DB::transaction(function () use ($validated, $role) {
            $role->update([
                'name' => $validated['name'],
                'description' => $validated['description'] ?? null,
            ]);

            $role->permissions()->sync(
                $validated['permission_ids'] ?? []
            );
        });

        return $this->backToList('roles.index')
            ->with('success', "Role {$role->name} saved.");
    }

    /**
     * DELETE /role-management/{role} (roles.destroy). Deletes a custom role
     * and its permission links. Refused for system roles and for roles that
     * still have users, so nobody silently loses access.
     */
    public function destroy(Role $role)
    {
        if ($role->is_system) {
            return $this->backToList('roles.index')->with(
                'error',
                "{$role->name} is a system role and cannot be deleted."
            );
        }

        if ($role->users()->exists()) {
            return $this->backToList('roles.index')->with(
                'error',
                "{$role->name} still has users. Move them to another role first."
            );
        }

        $name = $role->name;

        $role->permissions()->detach();
        $role->delete();

        return $this->backToList('roles.index', rowRemoved: true)
            ->with('success', "Role {$name} deleted.");
    }
}
