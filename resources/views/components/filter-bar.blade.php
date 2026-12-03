{{--
    <x-filter-bar :action="route('users.index')" label="Filter users"
                  search="Name, email or employee no." :filtered="$filtered">
        <div class="field">
            <label for="user-filter-role">Role</label>
            <select id="user-filter-role" name="role_id">…</select>
        </div>
    </x-filter-bar>

    The search + filters form above a list (GET). Apply submits, Reset goes
    back to the unfiltered list (shown only while something is filtered).
    The rows-per-page choice (and any other key in "keep") stays when
    filters change, as hidden inputs; the page number is dropped, so new
    results start on page 1.

    Props:
      action       string  list URL (required)
      label        string  accessible name of the search landmark (default "Filter the list")
      search       string|null  placeholder; when set, a "Search" box named
                              "search" is rendered first
      searchName   string  name of the search box (default "search")
      searchLabel  string  visible label of the search box (default "Search")
      filtered     bool    something is filtered: show Reset
      resetUrl     string|null  where Reset goes (default action + kept keys)
      keep         array   query keys carried as hidden inputs (default ['per_page'])
      id           string|null  id prefix for the search box (default from label)

    Slot: the other filter fields (.field with label + control).
--}}
@props([
    'action',
    'label' => 'Filter the list',
    'search' => null,
    'searchName' => 'search',
    'searchLabel' => 'Search',
    'filtered' => false,
    'resetUrl' => null,
    'keep' => ['per_page'],
    'id' => null,
])

@php
    $prefix = $id ?: \Illuminate\Support\Str::slug($label);
    $searchValue = request()->query($searchName);
    $searchValue = is_string($searchValue) ? $searchValue : '';
    $kept = collect($keep)
        ->mapWithKeys(fn ($key) => [$key => request()->query($key)])
        ->filter(fn ($value) => is_string($value) && $value !== '');
    // Reset clears the filters but keeps rows per page.
    $resetHref = $resetUrl ?? ($kept->isEmpty()
        ? $action
        : $action . (str_contains($action, '?') ? '&' : '?') . http_build_query($kept->all()));
@endphp

<form method="GET" action="{{ $action }}" {{ $attributes->class(['filter-bar', 'x-filter-bar']) }} role="search" aria-label="{{ $label }}">
    @foreach($kept as $key => $value)
        <input type="hidden" name="{{ $key }}" value="{{ $value }}">
    @endforeach

    @if($search !== null)
        <div class="field filter-bar__search">
            <label for="{{ $prefix }}-search">{{ $searchLabel }}</label>
            <input type="search" id="{{ $prefix }}-search" name="{{ $searchName }}" value="{{ $searchValue }}"
                   placeholder="{{ $search }}" maxlength="100" autocomplete="off" enterkeyhint="search">
        </div>
    @endif

    {{ $slot }}

    <div class="filter-bar__actions">
        <button type="submit" class="btn btn--secondary"><x-icon concept="apply" /> Apply</button>
        @if($filtered)
            <a href="{{ $resetHref }}" class="btn btn--ghost"><x-icon concept="reset" /> Reset</a>
        @endif
    </div>
</form>
