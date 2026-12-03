<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Support\Roles;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Route;
use NotificationChannels\WebPush\HasPushSubscriptions;

/**
 * A BROMS account (table users): an employee placed in the organization
 * chart (office / sector, division, organizational unit, position) who holds
 * one or more roles.
 *
 * Access is role based: permissions come only through roles
 * (hasPermissionTo()), administrators pass every gate except the "Act as"
 * ones through AppServiceProvider's Gate::before (isAdmin()), and the role
 * also picks the dashboard and home page (dashboardVariant(), homeRoute()).
 * Organizational
 * scope (what PAPs and tasks a user sees) is applied by App\Services\PapScope
 * from the user's office / division / unit. Receives database and web-push
 * notifications (Notifiable, HasPushSubscriptions).
 */
#[Fillable(['name', 'email', 'password', 'employee_no', 'office_id', 'division_id', 'organizational_unit_id', 'position_id', 'phone', 'is_active'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasPushSubscriptions, Notifiable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'tour_completed_at' => 'datetime',
        ];
    }

    // User::query()->search($term): users list and lookups (escaped LIKE).
    use Concerns\Searchable;

    /** @var array<int, string> columns for scopeSearch() */
    protected array $searchColumns = ['name', 'email', 'employee_no'];

    /** Home office (sector); anchors the Sector Head scope. */
    public function office()
    {
        return $this->belongsTo(Office::class);
    }

    /** Home division; anchors the Division Head scope. */
    public function division()
    {
        return $this->belongsTo(Division::class);
    }

    /** Organizational unit (section); anchors the Supervisor scope. */
    public function organizationalUnit()
    {
        return $this->belongsTo(
            OrganizationalUnit::class,
            'organizational_unit_id'
        );
    }

    /** Position title and salary grade. */
    public function position()
    {
        return $this->belongsTo(Position::class);
    }

    /**
     * Roles held (pivot role_user). After changing them on an instance that
     * was already checked, call flushAccessCache().
     */
    public function roles()
    {
        return $this->belongsToMany(Role::class, 'role_user');
    }

    /**
     * Role and permission names, loaded once per model instance (the signed-in
     * user is one instance for the whole request), so the sidebar's gate checks
     * do not each run two queries. Call flushAccessCache() after changing roles
     * on an instance that has already been checked.
     */
    protected ?array $accessRoleNames = null;

    protected ?array $accessPermissionNames = null;

    /**
     * Names of the roles the user holds, cached on this instance.
     *
     * @return array<int, string>
     */
    public function roleNames(): array
    {
        return $this->accessRoleNames ??= $this->roles()->pluck('name')->all();
    }

    /**
     * True when the user holds at least one of the given role names.
     *
     * @param  array<int, string>  $names
     */
    public function hasAnyRoleName(array $names): bool
    {
        return array_intersect($names, $this->roleNames()) !== [];
    }

    /**
     * True when any of the user's roles grants the named permission (e.g.
     * "documents.view"). Used by policies and gates; administrators are let
     * through earlier by Gate::before, not here. The permission set is
     * loaded once per instance as a name-keyed map for O(1) lookups.
     */
    public function hasPermissionTo(string $permission): bool
    {
        $this->accessPermissionNames ??= $this->roles()
            ->with('permissions')
            ->get()
            ->flatMap(fn ($role) => $role->permissions->pluck('name'))
            ->unique()
            ->flip()
            ->all();

        return isset($this->accessPermissionNames[$permission]);
    }

    /**
     * Super or System Administrator (Roles::ADMIN). Administrators pass every
     * gate except the "Act as" ones (AppServiceProvider Gate::before).
     */
    public function isAdmin(): bool
    {
        return $this->hasAnyRoleName(Roles::ADMIN);
    }

    /**
     * The most senior role the user holds (Roles::RANK), or their first role
     * when none of the ranked roles applies; null without any role.
     */
    public function primaryRole(): ?string
    {
        $names = $this->roleNames();

        foreach (Roles::RANK as $name) {
            if (in_array($name, $names, true)) {
                return $name;
            }
        }

        return $names[0] ?? null;
    }

    /**
     * Which dashboard the user gets (Roles::DASHBOARD_*). For users holding
     * several roles the first match wins: administrator, Sector Head, Division
     * Head, Supervisor, Reviewer (only when not also Staff), Staff. Users with
     * none of these roles get the personal (Staff) dashboard.
     */
    public function dashboardVariant(): string
    {
        return match (true) {
            $this->isAdmin() => Roles::DASHBOARD_OFFICE,
            $this->hasAnyRoleName([Roles::SECTOR_HEAD]) => Roles::DASHBOARD_SECTOR,
            $this->hasAnyRoleName([Roles::DIVISION_HEAD]) => Roles::DASHBOARD_DIVISION,
            $this->hasAnyRoleName([Roles::SUPERVISOR]) => Roles::DASHBOARD_SUPERVISOR,
            $this->hasAnyRoleName([Roles::REVIEWER]) && ! $this->hasAnyRoleName([Roles::STAFF]) => Roles::DASHBOARD_REVIEWER,
            default => Roles::DASHBOARD_STAFF,
        };
    }

    /** True when the dashboard is the personal My Work page. */
    public function isStaffHome(): bool
    {
        return $this->dashboardVariant() === Roles::DASHBOARD_STAFF;
    }

    /** Route name of the user's home page: My Work for staff, else the dashboard. */
    public function homeRoute(): string
    {
        return $this->isStaffHome() && Route::has('my-work.index') ? 'my-work.index' : 'dashboard';
    }

    /** Forget the cached role and permission names so the next check reloads them. */
    public function flushAccessCache(): static
    {
        $this->accessRoleNames = null;
        $this->accessPermissionNames = null;

        return $this;
    }

    /**
     * The user's own Google Drive connection, if any. Not used for file
     * storage, which goes through the central GoogleDriveSetting account.
     */
    public function googleDriveConnection()
    {
        return $this->hasOne(
            GoogleDriveConnection::class,
            'user_id'
        );
    }
}
