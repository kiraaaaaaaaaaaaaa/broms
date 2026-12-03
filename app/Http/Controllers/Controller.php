<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

/**
 * Base class of every BROMS HTTP controller.
 *
 * Holds the list-page helpers shared by all modules: the rows-per-page
 * whitelist (perPage), redirecting back to a list with its filters kept
 * (backToList), and paging an in-memory collection like a query
 * (paginateCollection). Authorization is not done here; each controller
 * checks its own permissions and policies.
 */
abstract class Controller
{
    /** Rows-per-page choices offered under every list table. */
    public const PER_PAGE_OPTIONS = [5, 10, 50];

    /** Rows per page when the request asks for none (or for one not offered). */
    public const DEFAULT_PER_PAGE = 10;

    /** Query keys backToList() keeps unless a controller names others. */
    protected const LIST_QUERY = ['search', 'status', 'per_page', 'page'];

    /**
     * Redirect to a list page after a save, status change or delete, keeping
     * the search, filters, rows per page and page the person had when they
     * came from that list (read from the previous URL; anything else is
     * dropped). $rowRemoved drops the page (the row is gone, so the old page
     * may now be empty); $statusChanged drops it only when a status filter
     * is on (the row may have left the filtered list).
     *
     * @param  array<int, string>  $keep
     */
    protected function backToList(
        string $route,
        mixed $parameters = [],
        array $keep = self::LIST_QUERY,
        bool $rowRemoved = false,
        bool $statusChanged = false,
    ): RedirectResponse {
        $index = route($route, $parameters);
        $previous = url()->previous();
        $query = [];

        // Only reuse the previous URL's query when it was this same list
        // page; from anywhere else, go to the plain list.
        if (str_starts_with($previous, $index.'?')) {
            parse_str((string) parse_url($previous, PHP_URL_QUERY), $query);
            $query = array_intersect_key($query, array_flip($keep));

            if ($rowRemoved || ($statusChanged && filled($query['status'] ?? null))) {
                unset($query['page']);
            }
        }

        return redirect()->to($query === [] ? $index : $index.'?'.Arr::query($query));
    }

    /**
     * Rows per page from the query string ($key, default "per_page").
     * Anything not in PER_PAGE_OPTIONS falls back to DEFAULT_PER_PAGE, so
     * ?per_page=100000 cannot load a whole table.
     */
    protected function perPage(Request $request, string $key = 'per_page'): int
    {
        $value = $request->query($key);

        if (is_string($value) && ctype_digit($value) && in_array((int) $value, self::PER_PAGE_OPTIONS, true)) {
            return (int) $value;
        }

        return self::DEFAULT_PER_PAGE;
    }

    /**
     * Page an in-memory collection the same way as a query: the result has
     * the current URL (query string kept, page name replaced) so links() and
     * <x-pagination> work unchanged.
     *
     * @template TItem
     *
     * @param  Collection<int, TItem>|array<int, TItem>  $items
     * @return LengthAwarePaginator<int, TItem>
     */
    protected function paginateCollection(
        Collection|array $items,
        int $perPage,
        ?Request $request = null,
        string $pageName = 'page',
    ): LengthAwarePaginator {
        $request ??= request();
        $items = $items instanceof Collection ? $items->values() : collect($items)->values();

        $lastPage = max(1, (int) ceil($items->count() / max(1, $perPage)));
        $requested = $request->query($pageName);
        $page = is_string($requested) && ctype_digit($requested) ? (int) $requested : 1;
        // Clamp out-of-range pages (e.g. after rows were removed) to the
        // last page instead of showing an empty one.
        $page = min(max(1, $page), $lastPage);

        return (new LengthAwarePaginator(
            $items->forPage($page, $perPage)->values(),
            $items->count(),
            $perPage,
            $page,
            ['path' => $request->url(), 'pageName' => $pageName],
        ))->appends(Arr::except($request->query(), [$pageName]));
    }
}
