<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An output category under a Program (table output_categories), used to
 * classify PAPs (paps.output_category_id). Reference data maintained by
 * administrators; only active categories are offered on the PAP form.
 */
class OutputCategory extends Model
{
    // OutputCategory::query()->search($term): admin list search (escaped LIKE).
    use Concerns\Searchable;

    /** @var array<int, string> columns for scopeSearch() */
    protected array $searchColumns = ['code', 'name', 'description'];

    protected $table = 'output_categories';

    public $timestamps = false;

    protected $fillable = [
        'program_id',
        'code',
        'name',
        'description',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    /** The program this output category belongs to. */
    public function program(): BelongsTo
    {
        return $this->belongsTo(Program::class, 'program_id');
    }
}
