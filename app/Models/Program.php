<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A program that PAPs are classified under (table programs, paps.program_id),
 * with its output categories. Reference data maintained by administrators;
 * only active programs are offered on the PAP form.
 */
class Program extends Model
{
    // Program::query()->search($term): admin list search (escaped LIKE).
    use Concerns\Searchable;

    /** @var array<int, string> columns for scopeSearch() */
    protected array $searchColumns = ['name', 'code', 'description'];

    protected $table = 'programs';

    protected $fillable = [
        'code',
        'name',
        'description',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    /** Output categories defined under this program. */
    public function outputs(): HasMany
    {
        return $this->hasMany(OutputCategory::class, 'program_id');
    }
}
