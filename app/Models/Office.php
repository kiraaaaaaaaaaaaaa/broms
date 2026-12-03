<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Top level of the BROMS organization chart (table offices), shown to users
 * as a "sector". Offices contain divisions; a Sector Head's PAP scope is the
 * divisions of their office (App\Services\PapScope). Maintained by
 * administrators in organization management.
 */
class Office extends Model
{
    // Office::query()->search($term): admin list search (escaped LIKE).
    use Concerns\Searchable;

    /** @var array<int, string> columns for scopeSearch() */
    protected array $searchColumns = ['name', 'code'];

    protected $table = 'offices';

    protected $fillable = [
        'name',
        'code',
        'description',
        'is_active',
        'created_at',
        'updated_at',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    /** Divisions under this office (sector). */
    public function divisions(): HasMany
    {
        return $this->hasMany(Division::class);
    }

    /** Users whose home office is this one (users.office_id). */
    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }
}
