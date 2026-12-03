@extends('layouts.app')

@php
    $pageTitle = [
        'Incoming' => 'Incoming logbook',
        'Outgoing' => 'Outgoing logbook',
        'Digital' => 'Digital files',
    ][$classification];


    $dateHeading = [
        'Incoming' => 'Date received',
        'Outgoing' => 'Date released',
        'Digital' => 'Document date',
    ][$classification];

    $partyHeading = ['Incoming' => 'From', 'Outgoing' => 'To', 'Digital' => null][$classification];

    $registerLabel = [
        'Incoming' => 'Register incoming document',
        'Outgoing' => 'Register outgoing document',
        'Digital' => 'Register digital file',
    ][$classification];

    $hasFilters = collect($filters)->filter(fn ($v) => $v !== null && $v !== '')->isNotEmpty();
    // Column choices are kept per logbook: each has its own set of columns.
    $tableId = 'documents-' . strtolower($classification);
    // Tabs, summary links and Reset keep the chosen rows per page.
    $keep = request()->has('per_page') ? ['per_page' => $documents->perPage()] : [];
    $resetUrl = route('documents.index', ['classification' => $classification] + $keep);

    $registerErrors = $errors->any() && old('form') === 'register';
    $openRegister = $canRegister && ($registerErrors || request()->boolean('register'));
    $oldClassification = old('classification', $classification);

    // Field error helpers for the register form.
    $invalid = fn (string $field, string $id) => $registerErrors && $errors->has($field)
        ? 'aria-invalid="true" aria-describedby="' . $id . '-error"'
        : '';
@endphp

@section('title', $pageTitle)
@section('page-title', 'Documents')
@section('page-description', 'Paper and digital documents, tracked by control number from registration to release or filing.')

{{-- The register dialog shows every error next to its field. --}}
@if($registerErrors)
    @section('flash_summary', 'off')
@endif

@push('styles')
<link rel="stylesheet" href="{{ asset('css/documents.css') }}?v={{ @filemtime(public_path('css/documents.css')) }}">
@endpush

@push('scripts')
<script src="{{ asset('js/documents.js') }}?v={{ @filemtime(public_path('js/documents.js')) }}" defer></script>
@endpush

@section('content')
<div class="doc-page">

    <x-page-header :title="$pageTitle">
        <x-slot:meta>
            <ul class="page-meta doc-summary">
                <li>
                    <a href="{{ route('documents.index', ['classification' => $classification, 'status' => 'open'] + $keep) }}">
                        <strong>{{ $counts['open'] }}</strong> open
                    </a>
                </li>
                <li>
                    <a href="{{ route('documents.index', ['classification' => $classification, 'status' => 'overdue'] + $keep) }}"
                       class="{{ $counts['overdue'] > 0 ? 'doc-summary-overdue' : '' }}">
                        <strong>{{ $counts['overdue'] }}</strong> overdue
                    </a>
                </li>
                <li class="doc-summary-note">Overdue: routed or received with no action for more than {{ \App\Models\Document::OVERDUE_DAYS }} days.</li>
            </ul>
        </x-slot:meta>

        @if($canRegister)
        <x-slot:actions>
            <button type="button" class="btn btn--primary" data-modal-open="registerDialog">
                <x-icon concept="add" /> {{ $registerLabel }}
            </button>
        </x-slot:actions>
        @endif
    </x-page-header>

    <nav class="doc-logbook-tabs" aria-label="Logbooks">
        @foreach(['Incoming' => ['Incoming', 'incoming'], 'Outgoing' => ['Outgoing', 'outgoing'], 'Digital' => ['Digital files', 'digital']] as $value => [$label, $icon])
            <a href="{{ route('documents.index', ['classification' => $value] + $keep) }}"
               class="doc-logbook-tab {{ $classification === $value ? 'is-active' : '' }}"
               @if($classification === $value) aria-current="page" @endif><x-icon :concept="$icon" /> {{ $label }}</a>
        @endforeach
    </nav>

    {{-- FILTERS --}}
    <x-filter-bar :action="route('documents.index')" label="Filter the logbook" id="doc-filter"
                  :search="'Control no., reference no., subject, ' . ($classification === 'Outgoing' ? 'addressee' : 'sender')"
                  :filtered="$hasFilters" :keep="['classification', 'per_page']">
        <div class="field">
            <label for="doc-filter-status">Status</label>
            <select id="doc-filter-status" name="status">
                <option value="">Any status</option>
                <option value="open" @selected(($filters['status'] ?? '') === 'open')>Open (not released or filed)</option>
                <option value="overdue" @selected(($filters['status'] ?? '') === 'overdue')>Overdue</option>
                @foreach(\App\Models\Document::STATUSES as $status)
                    <option value="{{ $status }}" @selected(($filters['status'] ?? '') === $status)>{{ $status }}</option>
                @endforeach
            </select>
        </div>

        <div class="field">
            <label for="doc-filter-category">Category</label>
            <select id="doc-filter-category" name="category_id" data-searchable>
                <option value="">All categories</option>
                @foreach($categories as $category)
                    <option value="{{ $category->id }}" @selected((string) ($filters['category_id'] ?? '') === (string) $category->id)>{{ $category->name }}</option>
                @endforeach
            </select>
        </div>

        <fieldset class="field doc-daterange">
            <legend>{{ $dateHeading }}</legend>
            <div class="doc-daterange-inputs">
                <label for="doc-filter-from" class="visually-hidden">{{ $dateHeading }} from</label>
                <input type="date" id="doc-filter-from" name="date_from" value="{{ $filters['date_from'] ?? '' }}">
                <span aria-hidden="true">to</span>
                <label for="doc-filter-to" class="visually-hidden">{{ $dateHeading }} to</label>
                <input type="date" id="doc-filter-to" name="date_to" value="{{ $filters['date_to'] ?? '' }}">
            </div>
        </fieldset>
    </x-filter-bar>

    {{-- LOGBOOK --}}
    <section class="doc-logbook-section" aria-labelledby="logbookTitle">
        <div class="doc-logbook-head">
            <h2 id="logbookTitle" class="doc-logbook-title">Entries</h2>
            <p class="doc-logbook-meta">
                {{ $documents->total() }} {{ \Illuminate\Support\Str::plural('entry', $documents->total()) }}{{ $hasFilters ? ' match the filters' : '' }}
            </p>
            @if($documents->isNotEmpty())
                <x-column-toggle :for="$tableId" class="doc-logbook-tools" />
            @endif
        </div>

        @if($documents->isEmpty())
            @if($hasFilters)
                <x-empty icon="filter"
                         title="No {{ strtolower($classification) }} entries match these filters"
                         body="Change the search or filters, or reset them to see the whole logbook."
                         :action="['label' => 'Reset filters', 'href' => $resetUrl]" />
            @elseif($canRegister)
                <x-empty icon="documents"
                         title="The {{ strtolower($pageTitle) }} is empty"
                         body="Entries you register, and documents routed to your unit, appear here with a control number and their current holder.">
                    <x-slot:action>
                        <button type="button" class="btn btn--secondary btn--sm" data-modal-open="registerDialog">
                            <x-icon concept="add" /> {{ $registerLabel }}
                        </button>
                    </x-slot:action>
                </x-empty>
            @else
                <x-empty icon="documents"
                         title="The {{ strtolower($pageTitle) }} is empty"
                         body="Documents routed to your unit appear here with a control number and their current holder." />
            @endif
        @else
        <div class="table-wrap">
            <table class="table doc-logbook" data-table-id="{{ $tableId }}" data-col-toggle>
                <caption class="visually-hidden">{{ $pageTitle }}</caption>
                <thead>
                    <tr>
                        <th scope="col" data-col="control_no" data-col-required>Control no.</th>
                        <th scope="col" data-col="date">{{ $dateHeading }}</th>
                        <th scope="col" data-col="subject" data-col-required>Subject</th>
                        @if($partyHeading)<th scope="col" data-col="party">{{ $partyHeading }}</th>@endif
                        <th scope="col" data-col="category" data-col-priority="low">Category</th>
                        <th scope="col" data-col="status">Status</th>
                        <th scope="col" data-col="holder" data-col-label="With (current holder)">With</th>
                        <th scope="col" class="num" data-col="days" data-col-label="Days in office" data-col-priority="low"><abbr title="Days in office">Days</abbr></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($documents as $document)
                    @php
                        $overdue = $document->isOverdue();
                        $date = $document->logbookDate();
                        $party = $classification === 'Outgoing' ? $document->recipient : $document->sender;
                    @endphp
                    <tr class="doc-row {{ $overdue ? 'is-overdue' : '' }}">
                        <td>
                            <x-control-no :value="$document->controlNumber()" class="doc-control-no" />
                        </td>
                        <td class="doc-nowrap">
                            @if($date)<time datetime="{{ $date->toDateString() }}">{{ $date->display() }}</time>@else<span class="nil">—</span>@endif
                        </td>
                        <td class="doc-subject-cell">
                            <a href="{{ route('documents.show', $document) }}" class="doc-subject">{{ $document->displaySubject() }}</a>
                            @if($document->document_number)
                                <span class="doc-ref">Ref. {{ $document->document_number }}</span>
                            @endif
                        </td>
                        @if($partyHeading)
                        <td class="doc-party">@if(filled($party)){{ $party }}@else<span class="nil">—</span>@endif</td>
                        @endif
                        <td>{{ $document->category->name ?? 'Uncategorized' }}</td>
                        <td class="doc-status-cell">
                            <x-status :status="$document->status()" class="{{ $document->statusToneClass() }}" />
                            @if($overdue)
                                <span class="doc-overdue-flag" title="No action for {{ $document->daysSinceLastAction() }} days">Overdue {{ $document->daysSinceLastAction() }}d</span>
                            @endif
                        </td>
                        <td class="doc-holder">
                            <span>{{ $document->holderLabel() }}</span>
                            @if($document->holderContext())
                                <span class="doc-holder-context">{{ $document->holderContext() }}</span>
                            @endif
                        </td>
                        <td class="num">{{ $document->daysInOffice() }}</td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        <x-pagination :paginator="$documents" label="entries" />
        @endif
    </section>
</div>

{{-- REGISTER DIALOG --}}
@if($canRegister)
<x-modal id="registerDialog" title="Register a document" size="lg" :open="$openRegister"
         description="A control number is assigned when you save. Print the routing slip and attach it to the paper copy.">
    <form method="POST" action="{{ route('documents.store') }}" enctype="multipart/form-data" id="registerForm" novalidate>
        @csrf
        <input type="hidden" name="form" value="register">

        @if($registerErrors)
        <p class="field-error doc-form-alert" role="alert">
            <x-icon concept="error" /> Nothing was saved. Check the highlighted fields.
        </p>
        @endif

        <div class="doc-form-grid">
            <div class="field">
                <label for="r-classification">Logbook<span class="req" aria-hidden="true">*</span></label>
                <select id="r-classification" name="classification" required data-classification-select>
                    @foreach(['Incoming' => 'Incoming', 'Outgoing' => 'Outgoing', 'Digital' => 'Digital file'] as $value => $label)
                        <option value="{{ $value }}" @selected($oldClassification === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>

            <div class="field">
                <label for="r-category">Category<span class="req" aria-hidden="true">*</span></label>
                <select id="r-category" name="category_id" required {!! $invalid('category_id', 'r-category') !!}>
                    <option value="">Choose a category</option>
                    @foreach($categories as $category)
                        <option value="{{ $category->id }}" @selected((string) old('category_id') === (string) $category->id)>{{ $category->name }}</option>
                    @endforeach
                </select>
                @if($registerErrors)@error('category_id')<p class="field-error" id="r-category-error">{{ $message }}</p>@enderror @endif
            </div>

            <div class="field doc-field--full">
                <label for="r-subject">Subject<span class="req" aria-hidden="true">*</span></label>
                <input type="text" id="r-subject" name="subject" value="{{ old('subject') }}" maxlength="500" required
                       placeholder="e.g. Request for certified list of delinquent RPT accounts, CY 2025"
                       {!! $invalid('subject', 'r-subject') !!}>
                @if($registerErrors)@error('subject')<p class="field-error" id="r-subject-error">{{ $message }}</p>@enderror @endif
            </div>

            <div class="field doc-field--full" data-show-for="Incoming">
                <label for="r-sender">From<span class="req" aria-hidden="true">*</span></label>
                <input type="text" id="r-sender" name="sender" value="{{ old('sender') }}" maxlength="255"
                       placeholder="Office, agency or taxpayer, e.g. City Treasurer, Cotabato City"
                       {!! $invalid('sender', 'r-sender') !!}>
                @if($registerErrors)@error('sender')<p class="field-error" id="r-sender-error">{{ $message }}</p>@enderror @endif
            </div>

            <div class="field doc-field--full" data-show-for="Outgoing">
                <label for="r-recipient">To<span class="req" aria-hidden="true">*</span></label>
                <input type="text" id="r-recipient" name="recipient" value="{{ old('recipient') }}" maxlength="255"
                       placeholder="Addressee, e.g. Municipal Assessors, Lanao del Sur"
                       {!! $invalid('recipient', 'r-recipient') !!}>
                @if($registerErrors)@error('recipient')<p class="field-error" id="r-recipient-error">{{ $message }}</p>@enderror @endif
            </div>

            <div class="field">
                <label for="r-number">Reference no. <span class="doc-optional">optional</span></label>
                <input type="text" id="r-number" name="document_number" value="{{ old('document_number') }}" maxlength="150"
                       placeholder="Number printed on the document"
                       {!! $invalid('document_number', 'r-number') !!}>
                @if($registerErrors)@error('document_number')<p class="field-error" id="r-number-error">{{ $message }}</p>@enderror @endif
            </div>

            <div class="field">
                <label for="r-date">Date of document <span class="doc-optional">optional</span></label>
                <input type="date" id="r-date" name="document_date" value="{{ old('document_date') }}"
                       {!! $invalid('document_date', 'r-date') !!}>
                @if($registerErrors)@error('document_date')<p class="field-error" id="r-date-error">{{ $message }}</p>@enderror @endif
            </div>

            <div class="field" data-show-for="Incoming">
                <label for="r-received">Date received</label>
                <input type="date" id="r-received" name="date_received" value="{{ old('date_received', now()->toDateString()) }}" max="{{ now()->toDateString() }}"
                       aria-describedby="r-received-help{{ $registerErrors && $errors->has('date_received') ? ' r-received-error' : '' }}"
                       @if($registerErrors && $errors->has('date_received')) aria-invalid="true" @endif>
                <p class="field-help" id="r-received-help">Leave as today unless it arrived earlier.</p>
                @if($registerErrors)@error('date_received')<p class="field-error" id="r-received-error">{{ $message }}</p>@enderror @endif
            </div>

            <div class="field doc-field--full">
                <label for="r-file">Scanned copy <span class="doc-optional">optional</span></label>
                <input type="file" id="r-file" name="scanned_copy" accept=".pdf,.jpg,.jpeg,.png"
                       aria-describedby="r-file-help{{ $registerErrors && $errors->has('scanned_copy') ? ' r-file-error' : '' }}"
                       @if($registerErrors && $errors->has('scanned_copy')) aria-invalid="true" @endif>
                <p class="field-help" id="r-file-help">
                    PDF, JPG or PNG, up to 20 MB. You can attach it later as a new version.
                    @unless($driveConnected)
                        Google Drive is not connected, so the file will be kept on the BROMS server.
                    @endunless
                </p>
                @if($registerErrors)@error('scanned_copy')<p class="field-error" id="r-file-error">{{ $message }}</p>@enderror @endif
            </div>
        </div>
    </form>

    <x-slot:footer>
        <button type="button" class="btn btn--secondary" data-modal-close>Cancel</button>
        <button type="submit" class="btn btn--primary" form="registerForm">Register and assign control no.</button>
    </x-slot:footer>
</x-modal>
@endif
@endsection
