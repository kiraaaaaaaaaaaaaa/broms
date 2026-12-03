{{--
    <x-pagination :paginator="$users" label="users" />
    <x-pagination :paginator="$offices" per-page-key="offices_per_page" label="sectors" :extra="['tab' => 'offices']" />

    The footer under every paginated list table: "Showing 1–10 of 34 users",
    a "Rows per page" choice (5 / 10 / 50, Controller::PER_PAGE_OPTIONS) and
    the pager (pagination/pager). Changing rows per page reloads the list
    from page 1 and keeps every other filter in the address: the current
    query string is carried in hidden inputs (minus this list's page and
    rows-per-page keys). public/js/table-tools.js submits on change and hides
    the Apply button; without JavaScript, Apply submits.

    The controller reads the choice with $this->perPage($request, $perPageKey)
    and calls ->withQueryString() so pager links keep it.

    Props:
      paginator   LengthAwarePaginator (required)
      perPageKey  string  query key for rows per page (default "per_page");
                          use one key per table when a page has several
      label       string  plural noun for the count (default "rows")
      extra       array   hidden inputs to add or override, ['tab' => 'x'];
                          a null value drops that key
      options     array   rows-per-page choices (default PER_PAGE_OPTIONS)

    Renders nothing when the list is empty.
--}}
@props([
    'paginator',
    'perPageKey' => 'per_page',
    'label' => 'rows',
    'extra' => [],
    'options' => \App\Http\Controllers\Controller::PER_PAGE_OPTIONS,
])

@php
    $isLengthAware = $paginator instanceof \Illuminate\Contracts\Pagination\LengthAwarePaginator;
    $total = $isLengthAware ? (int) $paginator->total() : null;
    $hasRows = $paginator->count() > 0;
    $perPage = (int) $paginator->perPage();
    $options = collect($options)->map(fn ($n) => (int) $n)
        ->push($perPage)->filter(fn ($n) => $n > 0)->unique()->sort()->values();

    // Hidden inputs: the current query minus this list's page and per-page
    // keys (a new page size starts at page 1), then the overrides.
    $query = \Illuminate\Support\Arr::except(request()->query(), [$paginator->getPageName(), $perPageKey]);
    foreach ($extra as $key => $value) {
        if ($value === null) {
            unset($query[$key]);
        } else {
            $query[$key] = $value;
        }
    }

    $hidden = [];
    $flatten = function (array $values, ?string $prefix) use (&$flatten, &$hidden) {
        foreach ($values as $key => $value) {
            $name = $prefix === null ? (string) $key : $prefix . '[' . $key . ']';
            if (is_array($value)) {
                $flatten($value, $name);
            } elseif (is_scalar($value)) {
                $hidden[] = ['name' => $name, 'value' => is_bool($value) ? (int) $value : $value];
            }
        }
    };
    $flatten($query, null);

    $selectId = 'per-page-' . \Illuminate\Support\Str::slug($perPageKey);
    $noun = trim((string) $label) !== '' ? ' ' . $label : '';
@endphp

@if($hasRows)
<div {{ $attributes->class(['table-footer', 'table-pagination']) }}>
    <p class="table-pagination__count">
        @if($isLengthAware)
            Showing {{ number_format($paginator->firstItem()) }}–{{ number_format($paginator->lastItem()) }} of {{ number_format($total) }}{{ $noun }}
        @else
            Showing {{ number_format($paginator->firstItem()) }}–{{ number_format($paginator->lastItem()) }}{{ $noun }}
        @endif
    </p>

    <form method="GET" action="{{ $paginator->path() }}" class="table-pagination__size" data-per-page-form>
        @foreach($hidden as $input)
            <input type="hidden" name="{{ $input['name'] }}" value="{{ $input['value'] }}">
        @endforeach
        <label for="{{ $selectId }}">Rows per page</label>
        <select id="{{ $selectId }}" name="{{ $perPageKey }}" class="table-pagination__select" data-per-page data-native>
            @foreach($options as $option)
                <option value="{{ $option }}" @selected($option === $perPage)>{{ $option }}</option>
            @endforeach
        </select>
        <button type="submit" class="btn btn--secondary btn--sm" data-per-page-apply>Apply</button>
    </form>

    {{ $paginator->links() }}
</div>
@endif
