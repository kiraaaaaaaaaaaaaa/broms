{{--
    "12 fund sources · 10 active · 2 inactive" under a page header. Each
    count links to the list filtered by ?status= (link contract).

    @include('organizational-management.partials.status-meta', [
        'url'    => route('fund-sources.index'),
        'noun'   => 'fund source',          // singular; pluralised by count
        'counts' => ['total' => 12, 'active' => 10, 'inactive' => 2],
        'extra'  => [['label' => 'without a role', 'count' => 1, 'href' => '...']],   // optional
    ])
--}}
@php
    $current = request('status');
    $join = str_contains($url, '?') ? '&' : '?';
@endphp
<ul class="page-meta">
    <li>
        <a href="{{ $url }}" @if(!filled($current)) aria-current="true" @endif><strong>{{ number_format($counts['total']) }}</strong> {{ \Illuminate\Support\Str::plural($noun, $counts['total']) }}</a>
    </li>
    <li>
        <a href="{{ $url . $join . 'status=active' }}" @if($current === 'active') aria-current="true" @endif><strong>{{ number_format($counts['active']) }}</strong> active</a>
    </li>
    <li>
        <a href="{{ $url . $join . 'status=inactive' }}" @if($current === 'inactive') aria-current="true" @endif><strong>{{ number_format($counts['inactive']) }}</strong> inactive</a>
    </li>
    @foreach($extra ?? [] as $item)
        <li>
            <a href="{{ $item['href'] }}" @if(!empty($item['current'])) aria-current="true" @endif><strong>{{ number_format($item['count']) }}</strong> {{ $item['label'] }}</a>
        </li>
    @endforeach
</ul>
