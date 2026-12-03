<?php

namespace App\Models;


use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A named permission such as "documents.view" or "calendar.manage" (table
 * permissions), granted to roles through permission_role. Users get
 * permissions only through their roles (User::hasPermissionTo()); policies
 * and route middleware check them by name. `module` groups permissions on
 * the role management screen. Rows are added by seeders and migrations.
 */
class Permission extends Model
{
    protected $table = 'permissions';

    protected $fillable = [
        'name',
        'module',
        'description',
    ];

    /** Roles that grant this permission (pivot permission_role). */
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'permission_role');
    }
}
