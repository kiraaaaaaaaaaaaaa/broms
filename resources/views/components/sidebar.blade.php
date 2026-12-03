{{--
    Sidebar navigation. The entries, their order and who sees them are
    defined in App\Support\Navigation; App\View\Composers\ShellComposer
    passes the resolved $navSections. A visible link never leads to a 403.
    Old names of renamed entries are kept in the link's title (tooltip).
    The brand texts come from config('bro360.brand').
--}}
@php($brand = config('bro360.brand'))
<aside class="sidebar" id="appSidebar" aria-label="Main navigation">

    <div class="brand-area">
        <img src="{{ asset('images/mfbm.png') }}" alt="" width="40" height="40">

        <span class="brand-divider" aria-hidden="true"></span>

        {{-- Wordmark: the short name over the full name, as plain text so the
             full name stays readable (it wraps to two lines on phones). --}}
        <div class="brand-wordmark">
            <span class="brand-wordmark__main">{{ $brand['short'] }}</span>
            <span class="brand-wordmark__sub">{{ $brand['name'] }}</span>
        </div>

        <button type="button" class="sidebar-close" id="sidebarClose" aria-label="Close navigation">
            <x-icon concept="close" />
        </button>
    </div>

    <nav class="sidebar-scroll" aria-label="Primary">

        @foreach($navSections as $navSection)
        <div class="nav-section nav-section--{{ $navSection['key'] }}" @if($navSection['id']) role="group" aria-labelledby="{{ $navSection['id'] }}" @endif>
            @if($navSection['heading'])
            <div class="nav-heading" id="{{ $navSection['id'] }}">{{ $navSection['heading'] }}</div>
            @endif

            @foreach($navSection['items'] as $navItem)
                @include('partials.nav-link', ['navItem' => $navItem])
            @endforeach

            @foreach($navSection['groups'] as $navGroup)
            <div class="nav-subsection" role="group" aria-labelledby="{{ $navGroup['id'] }}">
                <div class="nav-subheading" id="{{ $navGroup['id'] }}">{{ $navGroup['heading'] }}</div>

                @foreach($navGroup['items'] as $navItem)
                    @include('partials.nav-link', ['navItem' => $navItem])
                @endforeach
            </div>
            @endforeach
        </div>
        @endforeach

    </nav>

    <div class="sidebar-footer">
        <strong>{{ $brand['short'] }}</strong> {{ $brand['name'] }}
        <br>
        Version {{ config('bro360.version') }}
    </div>

</aside>
