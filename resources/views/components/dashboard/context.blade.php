@props(['context'])

{{-- One-line context strip: "FY 2026 · <scope> · <date>" and the one thing needing action. --}}
<section class="dash-context" aria-label="Dashboard context">
    <p class="dash-context-meta">
        @if(!empty($context['fiscal_year']))
            <span class="dash-context-fy">{{ $context['fiscal_year'] }}</span>
            <span class="dash-context-sep" aria-hidden="true">·</span>
        @endif
        <span>{{ $context['scope'] }}</span>
        <span class="dash-context-sep" aria-hidden="true">·</span>
        <time datetime="{{ $context['date']->toDateString() }}">{{ $context['date']->format('l') }}, {{ $context['date']->display() }}</time>
    </p>

    @if(!empty($context['action']))
        <a href="{{ $context['action']['href'] }}" class="dash-context-action">
            {{ $context['action']['text'] }}
            <x-icon concept="next" />
        </a>
    @else
        <p class="dash-context-clear">Nothing is waiting for you</p>
    @endif
</section>
