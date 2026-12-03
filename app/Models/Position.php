<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A position title with its salary grade (table positions),
 * assigned to users (users.position_id). Reference data maintained by
 * administrators.
 */
class Position extends Model
{
    // Position::query()->search($term): admin list search (escaped LIKE).
    use Concerns\Searchable;

    /** @var array<int, string> columns for scopeSearch() */
    protected array $searchColumns = ['title', 'salary_grade'];

    protected $table = 'positions';

    protected $fillable = [
        'title',
        'salary_grade',
        'is_active',
        'created_at',
        'updated_at',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    /** Users holding this position. */
    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }
}
