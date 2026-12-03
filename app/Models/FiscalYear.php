<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A fiscal year (table fiscal_years) that PAPs are planned under. Maintained
 * by administrators in the reference-data screens. google_drive_folder_id is
 * the year's folder in the central Google Drive, under which PAP and document
 * folders are created.
 */
class FiscalYear extends Model
{
    // FiscalYear::query()->search($term): admin list search (escaped LIKE).
    use Concerns\Searchable;

    /** @var array<int, string> columns for scopeSearch() */
    protected array $searchColumns = ['year', 'status'];

    protected $table = 'fiscal_years';

    protected $fillable = [
        'year',
        'start_date',
        'google_drive_folder_id',
        'end_date',
        'status',
    ];

    protected $casts = [
        'year' => 'integer',
        'start_date' => 'date',
        'end_date' => 'date',
    ];

    /** PAPs planned for this fiscal year. */
    public function paps(): HasMany
    {
        return $this->hasMany(Pap::class, 'fiscal_year_id');
    }
}
