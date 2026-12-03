{{--
    My Work tab strip: My list / Assigned to me / Waiting for my review.
    Included by my-work/index, dashboards/staff (Staff's My Work page),
    tasks/mytasks and tasks/myreviews with $current = list | tasks | reviews.

    Tabs come from App\Support\Navigation::myWorkTabs() ($navigation is
    shared by ShellComposer): a tab shows only when the user has that kind
    of work, so a user with nothing to review never sees an empty tab. The
    strip is hidden when only one tab is left.

    These are links between pages, not an ARIA tablist: each tab is its own
    address and works without JavaScript. public/js/my-work.js only handles
    [data-mw-tab] inside the workspace region, never this strip.
--}}
@php
    $myWorkTabs = isset($navigation) ? $navigation->myWorkTabs($current ?? null) : [];
    $myWorkTabIcons = ['list' => 'my-work', 'tasks' => 'my-tasks', 'reviews' => 'my-reviews'];
@endphp

@if(count($myWorkTabs) > 1)
    @once
        @push('styles')
            <link rel="stylesheet" href="{{ asset('css/my-work-tabs.css') }}?v={{ @filemtime(public_path('css/my-work-tabs.css')) }}">
        @endpush
    @endonce

    <nav class="mw-hub-tabs" aria-label="My Work" data-my-work-tabs
         data-tour-step
         data-tour-title="Your work, in tabs"
         data-tour-text="Switch between your own to-do list, tasks assigned to you and reviews waiting for you. A number on a tab means something needs you.">
        <ul>
            @foreach($myWorkTabs as $tab)
            <li>
                <a href="{{ $tab['url'] }}"
                   @class(['mw-hub-tab', 'is-current' => $tab['current']])
                   @if($tab['current']) aria-current="page" @endif
                   title="{{ $tab['title'] }}">
                    <x-icon :concept="$myWorkTabIcons[$tab['key']] ?? 'my-work'" />
                    <span>{{ $tab['label'] }}</span>
                    @if($tab['badge'])
                    <span class="count-badge count-badge--{{ $tab['badge']['tone'] }}">{{ $tab['badge']['text'] }}<span class="visually-hidden"> {{ $tab['badge']['label'] }}</span></span>
                    @endif
                </a>
            </li>
            @endforeach
        </ul>
    </nav>
@endif
