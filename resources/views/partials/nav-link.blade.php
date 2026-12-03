{{-- One sidebar link. $navItem: a resolved item from App\Support\Navigation::sections(). --}}
<a href="{{ $navItem['url'] }}" class="nav-link {{ $navItem['active'] ? 'active' : '' }}" @if($navItem['current']) aria-current="{{ $navItem['current'] }}" @endif @if($navItem['title']) title="{{ $navItem['title'] }}" @endif @if($navItem['tour']) data-tour="{{ $navItem['tour'] }}" @endif>
    <span class="nav-icon"><x-icon :concept="$navItem['icon']" /></span>
    <span class="nav-text">{{ $navItem['label'] }}</span>
    @if($navItem['badge'])
    <span class="count-badge count-badge--{{ $navItem['badge']['tone'] }} nav-badge">{{ $navItem['badge']['text'] }}<span class="visually-hidden"> {{ $navItem['badge']['label'] }}</span></span>
    @endif
</a>
