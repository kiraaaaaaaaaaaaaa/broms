<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A unit inside a division (table organizational_units), usually a section
 * (unit_type is free text; the setup wizard creates "Section" units). Units
 * can nest through parent_id. A Supervisor's PAP and task scope is the
 * members of their unit (App\Services\PapScope), and documents can be held
 * by or routed to a unit. Maintained in organization management.
 */
class OrganizationalUnit extends Model
{
    // OrganizationalUnit::query()->search($term): admin list search (escaped LIKE).
    use Concerns\Searchable;

    /** @var array<int, string> columns for scopeSearch() */
    protected array $searchColumns = ['name'];

    protected $table = 'organizational_units';

    protected $fillable = [
        'parent_id',
        'division_id',
        'name',
        'unit_type',
        'description',
        'is_active',
        'created_at',
        'updated_at',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    /** Division this unit belongs to. */
    public function division(): BelongsTo
    {
        return $this->belongsTo(Division::class);
    }

    /** Parent unit, when this unit is nested under another. */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(
            OrganizationalUnit::class,
            'parent_id'
        );
    }

    /** Units nested directly under this one. */
    public function children(): HasMany
    {
        return $this->hasMany(
            OrganizationalUnit::class,
            'parent_id'
        );
    }

    /** Members of this unit (users.organizational_unit_id). */
    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }
}
