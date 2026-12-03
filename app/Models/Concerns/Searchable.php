<?php

namespace App\Models\Concerns;

use App\Support\Like;
use Illuminate\Database\Eloquent\Builder;

/**
 * Safe text search for list pages:
 *
 *   class FundSource extends Model
 *   {
 *       use Searchable;
 *
 *       protected array $searchColumns = ['code', 'name'];
 *   }
 *
 *   FundSource::query()->search($request->query('search'))->paginate(...);
 *
 * Any of the columns may contain the term (LIKE, wildcards escaped through
 * App\Support\Like). Columns are qualified with the model's table. A blank
 * or non-string term leaves the query unchanged.
 */
trait Searchable
{
    /**
     * Query scope: rows where any search column contains $term, as one
     * grouped condition so it combines safely with other where() clauses.
     *
     * @param  array<int, string>|null  $columns  overrides $searchColumns
     */
    public function scopeSearch(Builder $query, mixed $term, ?array $columns = null): Builder
    {
        $columns ??= $this->searchColumns();

        Like::whereAny(
            $query,
            array_map(fn (string $column) => $this->qualifyColumn($column), $columns),
            $term,
        );

        return $query;
    }

    /**
     * The model's $searchColumns, or just "name" when it declares none.
     *
     * @return array<int, string>
     */
    public function searchColumns(): array
    {
        return property_exists($this, 'searchColumns') ? $this->searchColumns : ['name'];
    }
}
