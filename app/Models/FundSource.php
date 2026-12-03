<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Reference list of fund sources (table fund_sources) that PAPs and budget
 * allocations are charged to. Maintained by administrators; is_active hides a
 * source from new selections without breaking existing records.
 */
class FundSource extends Model
{
    // FundSource::query()->search($term): admin list search (escaped LIKE).
    use Concerns\Searchable;

    /** @var array<int, string> columns for scopeSearch() */
    protected array $searchColumns = ['name', 'code', 'description'];

    protected $table = 'fund_sources';

    protected $fillable = [
        'code',
        'name',
        'description',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    /** PAPs funded from this source. */
    public function paps(): HasMany
    {
        return $this->hasMany(Pap::class, 'fund_source_id');
    }

    /** Budget allocations drawn from this source. */
    public function budgetAllocations(): HasMany
    {
        return $this->hasMany(BudgetAllocation::class, 'fund_source_id');
    }
}
