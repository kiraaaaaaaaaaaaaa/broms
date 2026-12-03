<?php

namespace App\Http\Controllers;

use App\Models\Division;
use App\Models\Office;
use App\Models\OrganizationalUnit;
use App\Models\Position;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

/**
 * User management: staff accounts of BROMS (users), their place in the
 * organisation (sector/office, division, section, position) and their roles.
 *
 * Used by administrators from Settings > Access > Users. Every route
 * requires the matching user-management.* permission (view, create,
 * update, status) and the "not-impersonating" middleware, so accounts
 * cannot be changed while acting as someone else (routes/web.php). There
 * are no separate pages: the index uses dialogs for add and edit.
 */
class UserManagementController extends Controller
{
    /**
     * User list (GET /user-management, users.index; user-management.view).
     *
     * Reads users with their organisation placement and roles, filtered by
     * ?search, ?division_id, ?role_id (or "none") and ?status, the summary
     * counts, and the active offices, divisions, sections and positions for
     * the dialogs. Returns the users.index view.
     */
    public function index(Request $request)
    {
        $query = User::with([
            'office',
            'division',
            'organizationalUnit',
            'position',
            'roles',
        ]);

        // Name, email or employee no.; "50%" or "a_b" match literally.
        $query->search($request->query('search'));

        if (is_numeric($request->query('division_id'))) {
            $query->where('division_id', (int) $request->query('division_id'));
        }

        // Link contract: ?role_id=none lists accounts without any role.
        $roleId = $request->query('role_id');
        if ($roleId === 'none') {
            $query->doesntHave('roles');
        } elseif (is_numeric($roleId)) {
            $query->whereHas('roles', function ($q) use ($roleId) {
                $q->where('roles.id', (int) $roleId);
            });
        }

        // Link contract: ?status=active|inactive
        if (in_array($request->query('status'), ['active', 'inactive'], true)) {
            $query->where('is_active', $request->query('status') === 'active');
        }

        $users = $query->orderBy('name')
            ->paginate($this->perPage($request))
            ->withQueryString();

        $totalUsers = User::count();
        $activeUsers = User::where('is_active', true)->count();
        $inactiveUsers = User::where('is_active', false)->count();
        $usersWithoutRole = User::doesntHave('roles')->count();

        $roles = Role::orderBy('name')->get();

        $offices = Office::where('is_active', true)
            ->orderBy('name')->get();

        $divisions = Division::where('is_active', true)
            ->orderBy('name')->get();

        $organizationalUnits = OrganizationalUnit::where('is_active', true)
            ->orderBy('name')->get();

        $positions = Position::where('is_active', true)
            ->orderBy('title')->get();

        return view('users.index', compact(
            'users',
            'roles',
            'offices',
            'divisions',
            'organizationalUnits',
            'positions',
            'totalUsers',
            'activeUsers',
            'inactiveUsers',
            'usersWithoutRole'
        ));
    }

    /**
     * Create an account (POST /user-management, users.store;
     * user-management.create).
     *
     * Email and employee no. are unique; at least one role is required. The
     * password is hashed and the account starts active. Writes users and the
     * role pivot, then redirects back to the list with its filters.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:180',
            'email' => 'required|email|max:190|unique:users,email',
            'employee_no' => 'nullable|string|max:80|unique:users,employee_no',
            'password' => 'required|string|min:8|confirmed',

            'office_id' => 'nullable|exists:offices,id',
            'division_id' => 'nullable|exists:divisions,id',
            'organizational_unit_id' => 'nullable|exists:organizational_units,id',
            'position_id' => 'nullable|exists:positions,id',

            'phone' => 'nullable|string|max:40',
            'role_ids' => 'required|array|min:1',
            'role_ids.*' => 'required|exists:roles,id',
        ]);

        $user = User::create([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'employee_no' => $validated['employee_no'] ?? null,
            'password' => Hash::make($validated['password']),
            'office_id' => $validated['office_id'] ?? null,
            'division_id' => $validated['division_id'] ?? null,
            'organizational_unit_id' => $validated['organizational_unit_id'] ?? null,
            'position_id' => $validated['position_id'] ?? null,
            'phone' => $validated['phone'] ?? null,
            'is_active' => true,
        ]);

        $user->roles()->sync($validated['role_ids']);

        return $this->backToList('users.index', keep: [...self::LIST_QUERY, 'division_id', 'role_id'])
            ->with('success', "Account for {$user->name} created.");
    }

    /**
     * Save an account's details and roles (PUT /user-management/{user},
     * users.update; user-management.update).
     *
     * The roles submitted replace the current ones (sync). Writes users and
     * the role pivot, then redirects back to the list with its filters.
     */
    public function update(Request $request, User $user)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:180',
            'email' => [
                'required',
                'email',
                'max:190',
                Rule::unique('users', 'email')->ignore($user->id),
            ],
            'employee_no' => [
                'nullable',
                'string',
                'max:80',
                Rule::unique('users', 'employee_no')->ignore($user->id),
            ],
            'password' => 'nullable|string|min:8|confirmed',

            'office_id' => 'nullable|exists:offices,id',
            'division_id' => 'nullable|exists:divisions,id',
            'organizational_unit_id' => 'nullable|exists:organizational_units,id',
            'position_id' => 'nullable|exists:positions,id',

            'phone' => 'nullable|string|max:40',
            'role_ids' => 'required|array|min:1',
            'role_ids.*' => 'required|exists:roles,id',
        ]);

        $user->fill([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'employee_no' => $validated['employee_no'] ?? null,
            'office_id' => $validated['office_id'] ?? null,
            'division_id' => $validated['division_id'] ?? null,
            'organizational_unit_id' => $validated['organizational_unit_id'] ?? null,
            'position_id' => $validated['position_id'] ?? null,
            'phone' => $validated['phone'] ?? null,
        ]);

        // A blank password field keeps the current password.
        if (! empty($validated['password'])) {
            $user->password = Hash::make($validated['password']);
        }

        $user->save();

        $user->roles()->sync($validated['role_ids']);

        return $this->backToList('users.index', keep: [...self::LIST_QUERY, 'division_id', 'role_id'])
            ->with('success', "{$user->name} saved.");
    }

    /**
     * Activate or deactivate an account (PATCH /user-management/{user}/status,
     * users.toggle-status; user-management.status). A deactivated account
     * can no longer sign in. Writes users.is_active and redirects back.
     */
    public function toggleStatus(User $user)
    {
        // Guard against an administrator locking themselves out.
        if ($user->id === Auth::id()) {
            return back()->with(
                'error',
                'You cannot deactivate your own account.'
            );
        }

        $user->is_active = ! $user->is_active;
        $user->save();

        return back()->with(
            'success',
            $user->is_active
                ? "{$user->name} activated. They can sign in again."
                : "{$user->name} deactivated. They can no longer sign in."
        );
    }
}
