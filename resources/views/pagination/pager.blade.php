{{--
    The app's one pager (docs/DESIGN-SYSTEM.md, Tables). It is the default
    view for every paginator (AppServiceProvider: Paginator::defaultView), so
    a plain {{ $items->links() }} renders it. Replaces Laravel's Tailwind
    paginator, which this app does not style. Styles: public/css/table-tools.css.

    It prints no "Showing x–y of z" count; the table footer does that.
--}}
@if($paginator->hasPages())
    <nav class="pager" aria-label="Pagination">
        <ul>
            <li>
                @if($paginator->onFirstPage())
                    <span class="btn btn--secondary btn--sm" aria-disabled="true"><x-icon concept="previous" /> Previous</span>
                @else
                    <a class="btn btn--secondary btn--sm" href="{{ $paginator->previousPageUrl() }}" rel="prev"><x-icon concept="previous" /> Previous</a>
                @endif
            </li>

            @foreach($elements as $element)
                @if(is_string($element))
                    <li><span class="pager__gap" aria-hidden="true">…</span></li>
                @endif

                @if(is_array($element))
                    @foreach($element as $page => $url)
                        <li>
                            @if($page == $paginator->currentPage())
                                <span class="btn btn--secondary btn--sm" aria-current="page"><span class="visually-hidden">Page </span>{{ $page }}</span>
                            @else
                                <a class="btn btn--secondary btn--sm" href="{{ $url }}"><span class="visually-hidden">Page </span>{{ $page }}</a>
                            @endif
                        </li>
                    @endforeach
                @endif
            @endforeach

            <li>
                @if($paginator->hasMorePages())
                    <a class="btn btn--secondary btn--sm" href="{{ $paginator->nextPageUrl() }}" rel="next">Next <x-icon concept="next" /></a>
                @else
                    <span class="btn btn--secondary btn--sm" aria-disabled="true">Next <x-icon concept="next" /></span>
                @endif
            </li>
        </ul>
    </nav>
@endif
