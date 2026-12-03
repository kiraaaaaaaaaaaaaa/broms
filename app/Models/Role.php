<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A user role (table roles) that bundles permissions, e.g. Super
 * Administrator, Division Head, Supervisor, Staff (names in App\Support\Roles).
 * Users hold roles through role_user and roles grant permissions through
 * permission_role. Managed in RoleManagementController; system roles
 * (is_system) cannot be deleted there, and roles created on that screen are
 * custom (is_system false).
 */
class Role extends Model
{
    // Role::query()->search($term): admin list search (escaped LIKE).
    use Concerns\Searchable;

    /** @var array<int, string> columns for scopeSearch() */
    protected array $searchColumns = ['name', 'description'];

    protected $table = 'roles';

    protected $fillable = [
        'name',
        'description',
        'is_system',
    ];

    protected $casts = [
        'is_system' => 'boolean',
    ];

    /** Users holding this role; the pivot's created_at says when it was granted. */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'role_user')
            ->withPivot('created_at');
    }

    /** Permissions this role grants. */
    public function permissions(): BelongsToMany
    {
        return $this->belongsToMany(
            Permission::class,
            'permission_role'
        );
    }
}
