<?php

namespace App\Support;

use Illuminate\Contracts\Database\Query\Builder as BuilderContract;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Grammars\Grammar;

/**
 * Safe LIKE searches: what people type is matched literally, so "50%" or
 * "a_b" do not act as wildcards.
 *
 *   Like::whereAny($query, ['users.name', 'users.email'], $search);
 *   $query->whereRaw('name LIKE ? ESCAPE \'!\'', [Like::contains($search)]);
 *
 * "!" is the escape character: MySQL and SQLite both accept ESCAPE '!',
 * while a backslash literal is read differently by the two.
 *
 * Used by the global search, list filters and lookups (SearchController,
 * LookupController, the Searchable model concern and others) wherever
 * user-typed text goes into a LIKE pattern, and by IdGenerator to match
 * existing codes against an ID template whose literal parts may contain
 * "_" or "%".
 */
final class Like
{
    public const ESCAPE_CHAR = '!';

    /** Longest search term used; longer input is cut (no huge LIKE patterns). */
    public const MAX_LENGTH = 100;

    /** Escape the LIKE wildcards (% and _) and the escape character itself. */
    public static function escape(string $value): string
    {
        return strtr($value, ['!' => '!!', '%' => '!%', '_' => '!_']);
    }

    /** "%term%" with the term escaped. */
    public static function contains(string $value): string
    {
        return '%'.self::escape($value).'%';
    }

    /** "term%" with the term escaped. */
    public static function startsWith(string $value): string
    {
        return self::escape($value).'%';
    }

    /**
     * Trimmed, length-limited search text from request input; '' when there
     * is nothing to search for (null, arrays, blank strings).
     */
    public static function term(mixed $value): string
    {
        if (! is_string($value)) {
            return '';
        }

        return trim(mb_substr(trim($value), 0, self::MAX_LENGTH));
    }

    /**
     * "{column} LIKE ? ESCAPE '!'" with a pattern that is already escaped
     * (from contains() / startsWith()). The column is wrapped by the query
     * grammar; pass column names from code, never from input.
     */
    public static function where(BuilderContract $query, string $column, string $pattern, string $boolean = 'and'): BuilderContract
    {
        $wrapped = self::grammarOf($query)->wrap($column);

        return $query->whereRaw("{$wrapped} LIKE ? ESCAPE '".self::ESCAPE_CHAR."'", [$pattern], $boolean);
    }

    /**
     * One grouped condition: any of the columns contains the term. A blank
     * term adds nothing.
     *
     * @param  array<int, string>  $columns
     */
    public static function whereAny(BuilderContract $query, array $columns, mixed $term, string $boolean = 'and'): BuilderContract
    {
        $term = self::term($term);

        if ($term === '' || $columns === []) {
            return $query;
        }

        $pattern = self::contains($term);

        return $query->where(function ($group) use ($columns, $pattern) {
            foreach (array_values($columns) as $i => $column) {
                self::where($group, $column, $pattern, $i === 0 ? 'and' : 'or');
            }
        }, null, null, $boolean);
    }

    /**
     * The query grammar of the connection behind $query, so column wrapping
     * matches the database driver. Eloquent builders are unwrapped to their
     * base query builder first.
     */
    private static function grammarOf(BuilderContract $query): Grammar
    {
        $base = $query instanceof EloquentBuilder ? $query->getQuery() : $query;

        /** @var QueryBuilder $base */
        return $base->getGrammar();
    }
}
