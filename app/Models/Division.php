<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A division of a sector (office) in the BRO organisation chart: Sector
 * (Office) > Division > Section (OrganizationalUnit).
 *
 * Table: divisions. Users, documents, calendar entries and workflow
 * reviewers can be placed in or targeted at a division; inactive divisions
 * are hidden from pickers. Managed under Settings > Offices & divisions.
 */
class Division extends Model
{
    // Division::query()->search($term): admin list search (escaped LIKE).
    use Concerns\Searchable;

    /** @var array<int, string> columns for scopeSearch() */
    protected array $searchColumns = ['name', 'code'];

    protected $table = 'divisions';

    protected $fillable = [
        'office_id',
        'name',
        'code',
        'description',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    /** The sector (office) this division belongs to. */
    public function office(): BelongsTo
    {
        return $this->belongsTo(Office::class);
    }

    /** Sections inside this division. */
    public function organizationalUnits(): HasMany
    {
        return $this->hasMany(OrganizationalUnit::class);
    }

    /** People placed in this division (users.division_id). */
    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }
}
