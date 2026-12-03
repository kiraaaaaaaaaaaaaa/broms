@extends('layouts.app')

@section('title', 'Office calendar entries')
@section('page-title', 'Office calendar entries')

{{-- Field errors are shown inside the dialog that was submitted. --}}
@section('flash_summary', 'off')

@push('styles')
<link rel="stylesheet" href="{{ asset('css/admin-ui.css') }}?v={{ @filemtime(public_path('css/admin-ui.css')) }}">
<link rel="stylesheet" href="{{ asset('css/calendar-events.css') }}?v={{ @filemtime(public_path('css/calendar-events.css')) }}">
@endpush

@section('content')
<div class="admin-page">

    <x-page-header title="Office calendar entries">
        <x-slot:meta>
            <ul class="page-meta">
                <li><strong>{{ number_format($total) }}</strong> {{ \Illuminate\Support\Str::plural('entry', $total) }} in total</li>
            </ul>
        </x-slot:meta>
        <x-slot:actions>
            <a href="{{ route('calendar.index') }}" class="btn btn--secondary"><x-icon concept="calendar" /> Open calendar</a>
            <button type="button" class="btn btn--primary" data-modal-open="add-calendar-event">
                <x-icon concept="add" /> Add calendar entry
            </button>
        </x-slot:actions>
    </x-page-header>

    <x-filter-bar :action="route('calendar-entries.index')" label="Filter calendar entries" id="cal-filter"
                  search="Title" :filtered="$filtered">
        <div class="field">
            <label for="cal-filter-category">Kind</label>
            <select id="cal-filter-category" name="category" data-native>
                <option value="">All kinds</option>
                @foreach($categories as $categoryName)
                    <option value="{{ $categoryName }}" @selected($category === $categoryName)>{{ $categoryName }}</option>
                @endforeach
            </select>
        </div>
        <div class="field">
            <label for="cal-filter-from">From</label>
            <input type="date" id="cal-filter-from" name="from" value="{{ $from }}">
        </div>
        <div class="field">
            <label for="cal-filter-to">To</label>
            <input type="date" id="cal-filter-to" name="to" value="{{ $to }}">
        </div>
    </x-filter-bar>

    @if($entries->isEmpty())
        <x-empty icon="calendar"
                 :title="$filtered ? 'No entries match these filters' : 'No office calendar entries yet'"
                 :body="$filtered ? 'Change the search, kind or dates, or reset the filters.' : 'Add holidays, meetings, deadlines and trainings so everyone sees them on the calendar.'"
                 :action="$filtered ? ['label' => 'Reset filters', 'href' => route('calendar-entries.index', request()->only('per_page'))] : null" />
    @else
        <div class="table-toolbar">
            <x-column-toggle for="calendar-entries" />
        </div>

        <div class="table-wrap">
            <table class="table" data-table-id="calendar-entries" data-col-toggle>
                <caption class="visually-hidden">Office calendar entries</caption>
                <thead>
                    <tr>
                        <th scope="col" data-col="title" data-col-required>Entry</th>
                        <th scope="col" data-col="when">When</th>
                        <th scope="col" data-col="kind">Kind</th>
                        <th scope="col" data-col="visibility">Who sees it</th>
                        <th scope="col" data-col="added-by" data-col-priority="low">Added by</th>
                        <th scope="col" data-col="actions" data-col-label="Actions" data-col-required><span class="visually-hidden">Actions</span></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($entries as $entry)
                        <tr>
                            <th scope="row">
                                <span class="cell-title">{{ $entry->title }}</span>
                                @if($entry->location)
                                    <span class="cell-sub"><x-icon concept="location" /> {{ $entry->location }}</span>
                                @endif
                            </th>
                            <td><time datetime="{{ $entry->starts_at->toDateString() }}">{{ $entry->whenLabel() }}</time></td>
                            <td><span class="cal-tag calendar-event--{{ $entry->colorKey() }}"><span class="calendar-swatch" aria-hidden="true"></span>{{ $entry->category }}</span></td>
                            <td>{{ $entry->visibilityLabel() }}</td>
                            <td>{!! $entry->creator ? e($entry->creator->name) : '<span class="nil">—</span>' !!}</td>
                            <td class="table__actions">
                                <div class="btn-row" role="group" aria-label="Actions for {{ $entry->title }}">
                                    <a href="{{ route('calendar.index', ['view' => 'dayGridMonth', 'date' => $entry->starts_at->copy()->startOfMonth()->toDateString()]) }}" class="btn btn--ghost btn--sm">
                                        <x-icon concept="calendar" /> Show<span class="visually-hidden"> {{ $entry->title }} on the calendar</span>
                                    </a>
                                    <button type="button" class="btn btn--secondary btn--sm"
                                            data-modal-open="edit-calendar-event"
                                            data-action="{{ route('calendar-entries.update', $entry) }}"
                                            data-record="{{ json_encode($entry->formRecord()) }}">
                                        <x-icon concept="edit" /> Edit<span class="visually-hidden"> {{ $entry->title }}</span>
                                    </button>
                                    <x-confirm :action="route('calendar-entries.destroy', $entry)"
                                               method="DELETE"
                                               label="Delete"
                                               icon="delete"
                                               :confirm-label="'Confirm: delete ' . $entry->title"
                                               description="It disappears from the calendar for everyone." />
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        <x-pagination :paginator="$entries" label="calendar entries" />
    @endif
</div>

@include('calendar-events.partials.dialogs', ['from' => 'list'])
@endsection
