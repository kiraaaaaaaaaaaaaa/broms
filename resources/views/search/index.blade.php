@extends('layouts.app')

@php
    $groupMeta = [
        'tasks' => ['label' => 'Tasks', 'icon' => 'tasks'],
        'documents' => ['label' => 'Documents', 'icon' => 'documents'],
        'paps' => ['label' => 'PAPs', 'icon' => 'paps'],
        'activities' => ['label' => 'Activities', 'icon' => 'activities'],
        'users' => ['label' => 'Users', 'icon' => 'users'],
    ];
@endphp

@section('title', $q !== '' ? 'Search: ' . $q : 'Search')
@section('page-title', 'Search')

@section('content')
<div class="search-page">

    <x-page-header
        :title="$total > 0 ? 'Results for “' . $q . '”' : 'Search BROMS'"
        :description="$total > 0 ? $total . ' ' . \Illuminate\Support\Str::plural('match', $total) . ' you can open. Each group shows up to ' . \App\Http\Controllers\SearchController::LIMIT . '.' : null" />

    <form method="GET" action="{{ route('search.index') }}" class="search-page__form" role="search" aria-label="Search again">
        <div class="field">
            <label for="searchPageQuery" class="field__label">Search for</label>
            <div class="search-page__row">
                <input type="search"
                       id="searchPageQuery"
                       name="q"
                       value="{{ $q }}"
                       class="input"
                       maxlength="{{ \App\Http\Controllers\SearchController::MAX_LENGTH }}"
                       autocomplete="off"
                       aria-describedby="searchPageHelp"
                       @if($q === '' || $tooShort) autofocus @endif>
                <button type="submit" class="btn btn--primary">
                    <x-icon concept="search" />
                    <span>Search</span>
                </button>
            </div>
            <p class="field-help" id="searchPageHelp">
                A full control number opens the record: {{ \App\Services\IdGenerator::example(\App\Services\IdGenerator::TASK) }} for a task, {{ \App\Services\IdGenerator::example(\App\Services\IdGenerator::INCOMING) }} for a document, or a PAP code.
                Otherwise, enter at least {{ \App\Http\Controllers\SearchController::MIN_LENGTH }} characters of a title, subject, PAP name or code.
            </p>
        </div>
    </form>

    @if($q === '')
        <x-empty icon="search"
                 title="Enter something to search for"
                 body="Search by control number, PAP code, or words from a title or subject." />
    @elseif($tooShort)
        <x-empty icon="search"
                 title="Enter at least {{ \App\Http\Controllers\SearchController::MIN_LENGTH }} characters"
                 body="One character matches too much to be useful." />
    @elseif($total === 0)
        <x-empty icon="search"
                 title="No matches for “{{ $q }}”"
                 body="Check the spelling, try fewer words, or enter the full control number. Only records you can open are searched." />
    @else
        @if(count($groups) > 1)
        <nav class="search-page__jump" aria-label="Result groups">
            <ul>
                @foreach($groups as $key => $group)
                <li>
                    <a href="#search-{{ $key }}">
                        <x-icon :concept="$groupMeta[$key]['icon']" />
                        <span>{{ $groupMeta[$key]['label'] }}</span>
                        <span class="count-badge">{{ $group['total'] }}</span>
                    </a>
                </li>
                @endforeach
            </ul>
        </nav>
        @endif

        <div class="search-page__groups">
        @foreach($groups as $key => $group)
            <x-panel :id="'search-' . $key"
                     :title="$groupMeta[$key]['label']"
                     :description="$group['total'] > $group['items']->count()
                        ? 'Showing ' . $group['items']->count() . ' of ' . $group['total'] . '.'
                        : $group['total'] . ' ' . \Illuminate\Support\Str::plural('match', $group['total']) . '.'"
                     class="search-group">

                <ul class="search-results">
                @switch($key)
                    @case('tasks')
                        @foreach($group['items'] as $task)
                        <li class="search-result">
                            <div class="search-result__main">
                                <a href="{{ route('tasks.show', $task) }}" class="search-result__title">{{ $task->title }}</a>
                                <div class="search-result__meta">
                                    <x-control-no :value="$task->controlNumber()" label="task control number" />
                                    <span>{{ $task->pap?->controlNumber() ?? ($task->isGeneral() ? 'General task' : '—') }}</span>
                                    <span>{{ $task->assignee?->name ?? 'Unassigned' }}</span>
                                    <span>Due {{ $task->due_date?->display() ?? '—' }}</span>
                                </div>
                            </div>
                            <x-status :status="$task->status?->name" />
                        </li>
                        @endforeach
                        @break

                    @case('documents')
                        @foreach($group['items'] as $document)
                        <li class="search-result">
                            <div class="search-result__main">
                                <a href="{{ route('documents.show', $document) }}" class="search-result__title">{{ $document->displaySubject() ?: '—' }}</a>
                                <div class="search-result__meta">
                                    <x-control-no :value="$document->controlNumber()" />
                                    <span>{{ $document->classification ?? '—' }}</span>
                                    @if($document->document_number)
                                    <span>Ref. {{ $document->document_number }}</span>
                                    @endif
                                    <span>{{ $document->logbookDate()?->display() ?? '—' }}</span>
                                </div>
                            </div>
                            <x-status :status="$document->status()" />
                        </li>
                        @endforeach
                        @break

                    @case('paps')
                        @foreach($group['items'] as $pap)
                        <li class="search-result">
                            <div class="search-result__main">
                                <a href="{{ route('paps.show', $pap) }}" class="search-result__title">{{ $pap->name }}</a>
                                <div class="search-result__meta">
                                    <x-control-no :value="$pap->controlNumber()" label="PAP code" />
                                    <span>{{ $pap->division?->name ?? '—' }}</span>
                                </div>
                            </div>
                            @if($pap->status?->name)
                            <x-status :status="$pap->status->name" />
                            @endif
                        </li>
                        @endforeach
                        @break

                    @case('activities')
                        @foreach($group['items'] as $activity)
                        @php [$pillStatus, $pillLabel] = \App\Models\PapActivity::monitoringPill($activity->monitoringStatus()); @endphp
                        <li class="search-result">
                            <div class="search-result__main">
                                <a href="{{ route('activities.show', $activity) }}" class="search-result__title">{{ $activity->title }}</a>
                                <div class="search-result__meta">
                                    <span>{{ $activity->pap?->controlNumber() ?? '—' }}</span>
                                    <span>
                                        {{ $activity->start_date?->display() ?? '—' }}
                                        @if($activity->end_date && ! $activity->end_date->equalTo($activity->start_date))
                                            to {{ $activity->end_date->display() }}
                                        @endif
                                    </span>
                                    @if($activity->location)
                                    <span>{{ $activity->location }}</span>
                                    @endif
                                </div>
                            </div>
                            <x-status :status="$pillStatus" :label="$pillLabel" />
                        </li>
                        @endforeach
                        @break

                    @case('users')
                        @foreach($group['items'] as $person)
                        <li class="search-result">
                            <div class="search-result__main">
                                <a href="{{ route('users.index', ['search' => $person->email]) }}" class="search-result__title">{{ $person->name }}</a>
                                <div class="search-result__meta">
                                    <span>{{ $person->email }}</span>
                                    <span>{{ $person->roles->pluck('name')->implode(', ') ?: 'No role assigned' }}</span>
                                    <span>{{ $person->organizationalUnit?->name ?? $person->division?->name ?? $person->office?->name ?? '—' }}</span>
                                </div>
                            </div>
                            <x-status kind="state" :status="$person->is_active ?? true" />
                        </li>
                        @endforeach
                        @break
                @endswitch
                </ul>

                <x-slot:footer>
                    <div class="search-group__links">
                        @foreach($group['links'] as $link)
                            <a href="{{ $link['href'] }}">{{ $link['label'] }} <x-icon concept="next" /></a>
                        @endforeach
                    </div>
                </x-slot:footer>
            </x-panel>
        @endforeach
        </div>
    @endif

</div>
@endsection
