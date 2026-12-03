@extends('layouts.app')

@php
    $status = $document->status();
    $overdue = $document->isOverdue();
    $isIncoming = $document->classification === 'Incoming';
    $isOutgoing = $document->classification === 'Outgoing';
    $logbookName = ['Incoming' => 'Incoming logbook', 'Outgoing' => 'Outgoing logbook', 'Digital' => 'Digital files'][$document->classification] ?? 'Documents';
    $controlNo = $document->controlNumber();
    $latest = $document->versions->first();
    $previewable = ['application/pdf', 'image/jpeg', 'image/png'];
    $hops = $document->routings->sortBy('sequence')->values();
    $actions = $canAct ? $document->allowedActions() : [];
    $hopIsFirst = $currentHop && (int) $currentHop->sequence === 1;
    if ($hopIsFirst) {
        $actions = array_values(array_diff($actions, ['return']));
    }
    $fmt = fn ($dt) => $dt ? $dt->display() : '—';
    $fmtTime = fn ($dt) => $dt ? $dt->displayTime() : '—';

    // Which action form an error belongs to (they share field names).
    $formWithErrors = old('form');
    $err = fn (string $form, string $field) => $formWithErrors === $form && $errors->has($field);
@endphp

@section('title', $controlNo . ' · Document')
@section('page-title', 'Documents')
@section('page-description', 'Where this document is, who has handled it, and its file versions.')

{{-- Every action form shows its errors next to its fields. --}}
@section('flash_summary', 'off')

@push('styles')
<link rel="stylesheet" href="{{ asset('css/documents.css') }}?v={{ @filemtime(public_path('css/documents.css')) }}">
@endpush

@push('scripts')
<script src="{{ asset('js/documents.js') }}?v={{ @filemtime(public_path('js/documents.js')) }}" defer></script>
@endpush

@section('content')
<div class="doc-page doc-detail">

    <x-page-header
        :title="$document->displaySubject()"
        :breadcrumbs="[
            [$logbookName, route('documents.index', ['classification' => $document->classification])],
            [$controlNo],
        ]">
        <x-slot:meta>
            <div class="doc-head-id">
                <x-control-no :value="$controlNo" label="control number" class="doc-control-no doc-control-no--lg" />
                <x-status :status="$status" class="x-status--lg {{ $document->statusToneClass() }}" />
                @if($overdue)
                    <span class="doc-overdue-flag" title="No action since {{ $fmtTime($document->status_changed_at) }}">
                        <x-icon concept="overdue" /> Overdue · {{ $document->daysSinceLastAction() }} days without action
                    </span>
                @endif
            </div>
        </x-slot:meta>

        <x-slot:actions>
            <a href="{{ route('documents.slip', $document) }}" class="btn btn--secondary" target="_blank" rel="noopener">
                <x-icon concept="print" /> Print routing slip<span class="visually-hidden"> (opens in a new tab)</span>
            </a>
            @if($latest && in_array($latest->effectiveMimeType(), $previewable, true))
            <a href="{{ route('documents.preview', $document) }}" class="btn btn--secondary" target="_blank" rel="noopener">
                <x-icon concept="document" /> View scan<span class="visually-hidden"> (opens in a new tab)</span>
            </a>
            @endif
            @if($canEdit && ! $editBlocker)
            <button type="button" class="btn btn--secondary" data-modal-open="editDialog">
                <x-icon concept="edit" /> Edit details
            </button>
            @endif
            @if($canDelete && ! $deleteBlocker)
            <x-confirm :action="route('documents.destroy', $document)" method="DELETE" size="md" icon="delete"
                       label="Delete document"
                       :confirm-label="'Confirm: delete ' . $controlNo"
                       :description="$controlNo . ' leaves the ' . mb_strtolower($logbookName) . ' and search. Its control number is retired and will not be issued again. Use this only for a duplicate or wrong entry.'" />
            @endif
        </x-slot:actions>
    </x-page-header>

    @if($transitionError)
    <div class="x-flash x-flash--error" role="alert">
        <x-icon concept="error" class="x-flash__icon" />
        <div class="x-flash__body">{{ $transitionError }} The page below shows the current state.</div>
    </div>
    @endif

    {{-- DETAILS --}}
    <x-panel title="Details" id="details" class="doc-head">
        <dl class="doc-meta">
            <div><dt>Logbook</dt><dd>{{ $document->classification ?? '—' }}</dd></div>
            <div><dt>Category</dt><dd>{{ $document->category->name ?? 'Uncategorized' }}</dd></div>
            <div><dt>Reference no.</dt><dd>{{ $document->document_number ?: '—' }}</dd></div>
            @if($isIncoming)
                <div><dt>From</dt><dd>{{ $document->sender ?: '—' }}</dd></div>
                <div><dt>Date received</dt><dd>{{ $fmt($document->date_received) }}</dd></div>
            @elseif($isOutgoing)
                <div><dt>To</dt><dd>{{ $document->recipient ?: '—' }}</dd></div>
                <div><dt>Date released</dt><dd>{{ $document->released_at ? $fmtTime($document->released_at) : 'Not yet released' }}</dd></div>
            @endif
            <div><dt>Date of document</dt><dd>{{ $fmt($document->document_date) }}</dd></div>
            <div><dt>Registered</dt><dd>{{ $fmtTime($document->created_at) }} · {{ $document->uploader->name ?? 'Unknown' }}</dd></div>
            <div><dt>Owning unit</dt><dd>{{ $document->ownerLabel() }}</dd></div>
            <div><dt>In office</dt><dd><span class="doc-num">{{ $document->daysInOffice() }}</span> {{ \Illuminate\Support\Str::plural('day', $document->daysInOffice()) }}{{ $document->isClosed() ? ' (closed)' : '' }}</dd></div>
            @if($document->description)
                <div class="doc-meta-wide"><dt>Remarks</dt><dd>{{ $document->description }}</dd></div>
            @endif
        </dl>

        @if($canEdit && $editBlocker)
            <p class="doc-muted doc-head-note"><x-icon concept="lock" /> {{ $editBlocker }}</p>
        @endif
        @if($canDelete && $deleteBlocker)
            <p class="doc-muted doc-head-note"><x-icon concept="info" /> {{ $deleteBlocker }}</p>
        @endif

        <div class="doc-holder-box">
            <span class="doc-holder-box-label">{{ $document->isClosed() ? 'Last held by' : 'Now with' }}</span>
            <strong>{{ $document->holderLabel() }}</strong>
            @if($document->holderContext())<span class="doc-holder-context">{{ $document->holderContext() }}</span>@endif
            <span class="doc-holder-since">
                @if($document->isClosed())
                    {{ $status }} {{ $fmtTime($document->released_at ?? $document->filed_at ?? $document->status_changed_at) }}
                @else
                    {{ $status }} since {{ $fmtTime($document->status_changed_at) }}
                @endif
            </span>
        </div>
    </x-panel>

    {{-- ACTIONS --}}
    @if(! $document->isClosed())
    <x-panel title="Actions" id="actions" variant="action" class="doc-actions">
        @if(! $canAct)
            <p class="doc-muted">Only {{ $document->holderLabel() }} (or their heads) can act on this document while it is with them.</p>
        @elseif($actions === [])
            <p class="doc-muted">No routing actions are available while the document is {{ $status }}.</p>
        @else
            <p class="doc-muted">Stamps record your name and the current date and time.</p>

            <div class="doc-action-list">
                @if(in_array('receive', $actions, true))
                <form method="POST" action="{{ route('documents.routing.receive', $document) }}" class="doc-action-inline"
                      data-confirm
                      data-confirm-tone="question"
                      data-confirm-title="Mark as received?"
                      data-confirm-text="Your name and the current date and time are stamped on the routing record, confirming the paper copy reached {{ $document->holderLabel() }}."
                      data-confirm-button="Mark received">
                    @csrf
                    <button type="submit" class="btn btn--primary">
                        <x-icon concept="received" /> Mark received
                    </button>
                    <span class="field-help">Confirms the paper copy reached {{ $document->holderLabel() }}.</span>
                </form>
                @endif

                @if(in_array('act', $actions, true))
                <details class="doc-action" @if($errors->has('action_taken')) open @endif>
                    <summary class="btn btn--secondary"><x-icon concept="acted" /> Mark acted</summary>
                    <form method="POST" action="{{ route('documents.routing.act', $document) }}" class="doc-action-form">
                        @csrf
                        <input type="hidden" name="form" value="act">
                        <div class="field">
                            <label for="a-taken">Action taken <span class="doc-optional">optional</span></label>
                            <textarea id="a-taken" name="action_taken" rows="2" maxlength="1000" placeholder="e.g. Certified list prepared and signed by the Division Chief"
                                      @error('action_taken') aria-invalid="true" aria-describedby="a-taken-error" @enderror>{{ old('action_taken') }}</textarea>
                            @error('action_taken')<p class="field-error" id="a-taken-error">{{ $message }}</p>@enderror
                        </div>
                        <div class="btn-row">
                            <button type="submit" class="btn btn--primary">Save as acted</button>
                        </div>
                    </form>
                </details>
                @endif

                @if(in_array('route', $actions, true) && $routeTargets)
                <details class="doc-action" @if($formWithErrors === 'route' && $errors->hasAny(['target', 'action_requested', 'remarks'])) open @endif>
                    <summary class="btn btn--secondary"><x-icon concept="route" /> Route document</summary>
                    <form method="POST" action="{{ route('documents.routing.route', $document) }}" class="doc-action-form"
                          data-confirm
                          data-confirm-tone="question"
                          data-confirm-title="Route {{ $controlNo }}?"
                          data-confirm-text="The receiving unit is told and the document shows as with them until they receive it."
                          data-confirm-button="Route document">
                        @csrf
                        <input type="hidden" name="form" value="route">
                        <div class="doc-form-grid">
                            <div class="field">
                                <label for="rt-target">Route to<span class="req" aria-hidden="true">*</span></label>
                                <select id="rt-target" name="target" required data-searchable @if($err('route', 'target')) aria-invalid="true" aria-describedby="rt-target-error" @endif>
                                    <option value="">Choose a section, division, sector or person</option>
                                    @foreach($routeTargets as $group => $options)
                                        <optgroup label="{{ $group }}">
                                            @foreach($options as $value => $label)
                                                <option value="{{ $value }}" @selected(old('target') === $value)>{{ $label }}</option>
                                            @endforeach
                                        </optgroup>
                                    @endforeach
                                </select>
                                @if($err('route', 'target'))<p class="field-error" id="rt-target-error">{{ $errors->first('target') }}</p>@endif
                            </div>
                            <div class="field">
                                <label for="rt-action">Action requested<span class="req" aria-hidden="true">*</span></label>
                                <select id="rt-action" name="action_requested" required @if($err('route', 'action_requested')) aria-invalid="true" aria-describedby="rt-action-error" @endif>
                                    @foreach($actionsRequested as $requested)
                                        <option value="{{ $requested }}" @selected(old('action_requested', 'For action') === $requested)>{{ $requested }}</option>
                                    @endforeach
                                </select>
                                @if($err('route', 'action_requested'))<p class="field-error" id="rt-action-error">{{ $errors->first('action_requested') }}</p>@endif
                            </div>
                            <div class="field doc-field--full">
                                <label for="rt-remarks">Remarks <span class="doc-optional">optional</span></label>
                                <textarea id="rt-remarks" name="remarks" rows="2" maxlength="1000" placeholder="Instructions for the receiving unit"
                                          @if($err('route', 'remarks')) aria-invalid="true" aria-describedby="rt-remarks-error" @endif>{{ $formWithErrors === 'route' ? old('remarks') : '' }}</textarea>
                                @if($err('route', 'remarks'))<p class="field-error" id="rt-remarks-error">{{ $errors->first('remarks') }}</p>@endif
                            </div>
                        </div>
                        <div class="btn-row">
                            <button type="submit" class="btn btn--primary">Route document</button>
                            @if($currentHop && in_array($currentHop->status, ['Received', 'Acted'], true))
                                <span class="field-help">This stamps the current hop as released by you, and tells the receiving unit.</span>
                            @else
                                <span class="field-help">The receiving unit is told.</span>
                            @endif
                        </div>
                    </form>
                </details>
                @endif

                @if(in_array('release', $actions, true))
                <details class="doc-action" @if($err('release', 'remarks')) open @endif>
                    <summary class="btn btn--secondary"><x-icon concept="released" /> Release</summary>
                    <form method="POST" action="{{ route('documents.routing.release', $document) }}" class="doc-action-form"
                          data-confirm
                          data-confirm-tone="warning"
                          data-confirm-title="Release {{ $controlNo }} and close it?"
                          data-confirm-text="Use this when the document leaves BRO. Once released it can no longer be routed."
                          data-confirm-button="Release and close">
                        @csrf
                        <input type="hidden" name="form" value="release">
                        <div class="field">
                            <label for="rl-remarks">Released to / remarks <span class="doc-optional">optional</span></label>
                            <textarea id="rl-remarks" name="remarks" rows="2" maxlength="1000" placeholder="e.g. Sent by courier, LBC tracking no. 1234 5678 9012"
                                      @if($err('release', 'remarks')) aria-invalid="true" aria-describedby="rl-remarks-error" @endif>{{ $formWithErrors === 'release' ? old('remarks') : '' }}</textarea>
                            @if($err('release', 'remarks'))<p class="field-error" id="rl-remarks-error">{{ $errors->first('remarks') }}</p>@endif
                        </div>
                        <div class="btn-row">
                            <button type="submit" class="btn btn--primary">Release and close</button>
                            <span class="field-help">Use when the document leaves BRO. It can no longer be routed.</span>
                        </div>
                    </form>
                </details>
                @endif

                @if(in_array('file', $actions, true))
                <details class="doc-action" @if($err('file', 'remarks')) open @endif>
                    <summary class="btn btn--secondary"><x-icon concept="filed" /> File</summary>
                    <form method="POST" action="{{ route('documents.routing.file', $document) }}" class="doc-action-form"
                          data-confirm
                          data-confirm-tone="warning"
                          data-confirm-title="File {{ $controlNo }} and close it?"
                          data-confirm-text="Once filed the document can no longer be routed."
                          data-confirm-button="File and close">
                        @csrf
                        <input type="hidden" name="form" value="file">
                        <div class="field">
                            <label for="fl-remarks">Filing location / remarks <span class="doc-optional">optional</span></label>
                            <textarea id="fl-remarks" name="remarks" rows="2" maxlength="1000" placeholder="e.g. ROD records cabinet 2, folder RPT-2026"
                                      @if($err('file', 'remarks')) aria-invalid="true" aria-describedby="fl-remarks-error" @endif>{{ $formWithErrors === 'file' ? old('remarks') : '' }}</textarea>
                            @if($err('file', 'remarks'))<p class="field-error" id="fl-remarks-error">{{ $errors->first('remarks') }}</p>@endif
                        </div>
                        <div class="btn-row">
                            <button type="submit" class="btn btn--primary">File and close</button>
                        </div>
                    </form>
                </details>
                @endif

                @if(in_array('return', $actions, true))
                <details class="doc-action" @if($err('return', 'remarks')) open @endif>
                    <summary class="btn btn--danger"><x-icon concept="returned" /> Return</summary>
                    <form method="POST" action="{{ route('documents.routing.return', $document) }}" class="doc-action-form"
                          data-confirm
                          data-confirm-tone="warning"
                          data-confirm-title="Return {{ $controlNo }} to {{ $currentHop?->fromLabel() ?? 'the sender' }}?"
                          data-confirm-text="They are told, with your reason."
                          data-confirm-button="Return document">
                        @csrf
                        <input type="hidden" name="form" value="return">
                        <div class="field">
                            <label for="rtn-remarks">Reason for returning<span class="req" aria-hidden="true">*</span></label>
                            <textarea id="rtn-remarks" name="remarks" rows="2" maxlength="1000" required placeholder="e.g. Wrong unit; amusement tax is handled by the Assessment Section"
                                      @if($err('return', 'remarks')) aria-invalid="true" aria-describedby="rtn-remarks-error" @endif>{{ $formWithErrors === 'return' ? old('remarks') : '' }}</textarea>
                            @if($err('return', 'remarks'))<p class="field-error" id="rtn-remarks-error">{{ $errors->first('remarks') }}</p>@endif
                        </div>
                        <div class="btn-row">
                            <button type="submit" class="btn btn--danger">Return to {{ $currentHop?->fromLabel() ?? 'sender' }}</button>
                            <span class="field-help">They are told, with your reason.</span>
                        </div>
                    </form>
                </details>
                @endif
            </div>
        @endif
    </x-panel>
    @endif

    {{-- SECTION NAV --}}
    <nav class="doc-section-nav" aria-label="Sections">
        <a href="#routing">Routing <span class="doc-count">{{ $hops->count() }}</span></a>
        <a href="#versions">Versions <span class="doc-count">{{ $document->versions->count() }}</span></a>
        <a href="#links">Linked records <span class="doc-count">{{ $links->count() }}</span></a>
        <a href="#history">Edits <span class="doc-count">{{ $history->count() }}</span></a>
        @if($canSeeLog)<a href="#access-log">Access log</a>@endif
    </nav>

    {{-- ROUTING TIMELINE --}}
    <x-panel title="Routing" id="routing" tabindex="-1">
        @if($hops->isEmpty())
            <p class="doc-muted">Registered {{ $fmtTime($document->created_at) }} at {{ $document->ownerLabel() }}. It has not been routed yet.</p>
        @else
        <ol class="doc-timeline">
            @foreach($hops as $hop)
            @php
                $isLogIn = (int) $hop->sequence === 1 && ! $hop->from_type;
                $isCurrent = $currentHop && $hop->id === $currentHop->id;
            @endphp
            <li class="doc-hop {{ $isCurrent ? 'is-current' : '' }} doc-hop--{{ strtolower($hop->status) }}">
                <div class="doc-hop-marker" aria-hidden="true">{{ $hop->sequence }}</div>
                <div class="doc-hop-body">
                    <div class="doc-hop-head">
                        <p class="doc-hop-route">
                            @if($isLogIn)
                                Logged in at <strong>{{ $hop->toLabel() }}</strong>
                                @if($isIncoming && $document->sender)<span class="doc-muted">from {{ $document->sender }}</span>@endif
                            @else
                                <span>{{ $hop->fromLabel() }}</span>
                                <x-icon name="arrow-right-long" /><span class="visually-hidden">to</span>
                                <strong>{{ $hop->toLabel() }}</strong>
                            @endif
                        </p>
                        <x-status :status="$hop->status" class="{{ \App\Models\Document::STATUS_TONES[$hop->status] ?? '' }}" />
                    </div>

                    <p class="doc-hop-meta">
                        @unless($isLogIn)
                        <span class="tag">{{ $hop->action_requested }}</span>
                        Routed {{ $fmtTime($hop->routed_at) }} by @if($hop->routedActingBy)<span class="acting-by">{{ $hop->routedActingBy->name }} <span class="acting-by__note">(acting as {{ $hop->routedBy->name ?? 'unknown' }})</span></span>@else{{ $hop->routedBy->name ?? 'unknown' }}@endif
                        @endunless
                        @if($isCurrent && ! $document->isClosed())
                            <span class="doc-hop-current">Current</span>
                        @endif
                    </p>

                    @if($hop->remarks)
                        <p class="doc-hop-note"><span class="doc-hop-note-label">Remarks</span> {{ $hop->remarks }}</p>
                    @endif
                    @if($hop->action_taken)
                        <p class="doc-hop-note"><span class="doc-hop-note-label">Action taken</span> {{ $hop->action_taken }}</p>
                    @endif
                    @if($hop->closing_remarks)
                        <p class="doc-hop-note"><span class="doc-hop-note-label">{{ $hop->status === 'Returned' ? 'Reason returned' : ($hop->status === 'Filed' ? 'Filed' : 'Release remarks') }}</span> {{ $hop->closing_remarks }}</p>
                    @endif

                    <div class="doc-stamps">
                        @if($hop->received_at)
                            @include('documents.partials.stamp', ['label' => 'Received', 'at' => $hop->received_at, 'by' => $hop->receivedBy, 'actingBy' => $hop->receivedActingBy, 'tone' => 'received'])
                        @elseif(in_array($hop->status, ['Routed'], true))
                            <div class="doc-stamp doc-stamp--pending"><span class="doc-stamp-label">Not yet received</span><span class="doc-stamp-time">{{ $hop->routed_at->diffForHumans(null, true) }} in transit</span></div>
                        @endif
                        @if($hop->acted_at)
                            @include('documents.partials.stamp', ['label' => 'Acted', 'at' => $hop->acted_at, 'by' => $hop->actedBy, 'actingBy' => $hop->actedActingBy, 'tone' => 'acted'])
                        @endif
                        @if($hop->released_at)
                            @include('documents.partials.stamp', ['label' => $hop->status === 'Returned' ? 'Returned' : 'Released', 'at' => $hop->released_at, 'by' => $hop->releasedBy, 'actingBy' => $hop->releasedActingBy, 'tone' => $hop->status === 'Returned' ? 'returned' : 'released'])
                        @endif
                    </div>
                </div>
            </li>
            @endforeach
        </ol>
        @endif
    </x-panel>

    {{-- VERSIONS --}}
    <x-panel title="Versions" id="versions" tabindex="-1"
             :description="$driveConnected ? 'Files are kept in the BROMS Google Drive.' : 'Google Drive is not connected; new files are kept on the BROMS server.'">
        @if($document->versions->isEmpty())
            <x-empty compact icon="attachment" title="No file attached"
                     :body="$canUploadVersion ? 'Upload the scanned copy as version 1.' : 'The owning unit can upload the scanned copy.'" />
        @else
        <div class="table-wrap">
            <table class="table" data-client-page="10" data-client-page-label="versions">
                <caption class="visually-hidden">File versions, newest first</caption>
                <thead>
                    <tr>
                        <th scope="col">Version</th>
                        <th scope="col">File</th>
                        <th scope="col" class="num">Size</th>
                        <th scope="col">Uploaded by</th>
                        <th scope="col">Date</th>
                        <th scope="col">Note</th>
                        <th scope="col" class="table__actions"><span class="visually-hidden">Actions</span></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($document->versions as $version)
                    @php $canPreview = in_array($version->effectiveMimeType(), $previewable, true); @endphp
                    <tr>
                        <td class="doc-nowrap">
                            <span class="doc-num">v{{ $version->version_no }}</span>
                            @if($loop->first)<span class="tag doc-latest">Latest</span>@endif
                        </td>
                        <td class="doc-filename">
                            @if($canPreview)
                                <a href="{{ route('documents.preview', ['document' => $document, 'version' => $version->id]) }}" target="_blank" rel="noopener">{{ $version->original_name ?? 'File' }}<span class="visually-hidden"> (version {{ $version->version_no }}, opens in a new tab)</span></a>
                            @else
                                {{ $version->original_name ?? 'File' }}
                            @endif
                            <span class="doc-storage">{{ $version->isLocal() ? 'BROMS server' : 'Google Drive' }}</span>
                        </td>
                        <td class="num">{{ $version->sizeLabel() }}</td>
                        <td>{{ $version->uploader->name ?? 'Unknown' }}</td>
                        <td class="doc-nowrap">{{ $fmtTime($version->created_at) }}</td>
                        <td>@if(filled($version->change_notes)){{ $version->change_notes }}@else<span class="nil">—</span>@endif</td>
                        <td class="table__actions">
                            <a href="{{ route('documents.versions.download', [$document, $version]) }}" class="btn btn--ghost btn--sm">
                                <x-icon concept="download" /> Download<span class="visually-hidden"> version {{ $version->version_no }}</span>
                            </a>
                        </td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @endif

        @if($canUploadVersion)
        <details class="doc-action doc-action--block" @if($errors->hasAny(['file', 'change_notes'])) open @endif>
            <summary class="btn btn--secondary">
                <x-icon concept="upload" />
                Upload version {{ ($document->versions->max('version_no') ?? 0) + 1 }}
            </summary>
            <form method="POST" action="{{ route('documents.versions.store', $document) }}" enctype="multipart/form-data" class="doc-action-form">
                @csrf
                <div class="doc-form-grid">
                    <div class="field">
                        <label for="v-file">File<span class="req" aria-hidden="true">*</span></label>
                        <input type="file" id="v-file" name="file" accept=".pdf,.jpg,.jpeg,.png" required
                               aria-describedby="v-file-help{{ $errors->has('file') ? ' v-file-error' : '' }}" @error('file') aria-invalid="true" @enderror>
                        <p class="field-help" id="v-file-help">PDF, JPG or PNG, up to 20 MB.</p>
                        @error('file')<p class="field-error" id="v-file-error">{{ $message }}</p>@enderror
                    </div>
                    <div class="field">
                        <label for="v-note">What changed <span class="doc-optional">optional</span></label>
                        <input type="text" id="v-note" name="change_notes" maxlength="1000" value="{{ old('change_notes') }}" placeholder="e.g. Signed copy with the Director General's marginal note"
                               @error('change_notes') aria-invalid="true" aria-describedby="v-note-error" @enderror>
                        @error('change_notes')<p class="field-error" id="v-note-error">{{ $message }}</p>@enderror
                    </div>
                </div>
                <div class="btn-row">
                    <button type="submit" class="btn btn--primary">Upload version</button>
                </div>
            </form>
        </details>
        @endif
    </x-panel>

    {{-- LINKED RECORDS --}}
    <x-panel title="Linked records" id="links" tabindex="-1">
        @if($links->isEmpty())
            <p class="doc-muted">Not linked to a task or PAP.</p>
        @else
        <ul class="doc-links">
            @foreach($links as $link)
            <li>
                <span class="tag">{{ $link->type }}</span>
                @if($link->code)<x-control-no :value="$link->code" :copy="false" class="doc-control-no" />@endif
                @if($link->url)
                    <a href="{{ $link->url }}">{{ $link->label }}</a>
                @elseif($link->missing)
                    <span class="doc-muted">{{ $link->label }}</span>
                @else
                    <span>{{ $link->label }}</span>
                    <span class="doc-muted doc-no-access">No access</span>
                @endif
                @if($canLink)
                <form method="POST" action="{{ route('documents.links.destroy', [$document, $link->id]) }}" class="doc-inline-form"
                      data-confirm
                      data-confirm-tone="warning"
                      data-confirm-title="Unlink {{ $link->code ?? $link->label }}?"
                      data-confirm-text="The record stays; it is only no longer linked to this document. You can link it again."
                      data-confirm-button="Unlink">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="btn btn--ghost btn--sm">Unlink<span class="visually-hidden"> {{ $link->code ?? $link->label }}</span></button>
                </form>
                @endif
            </li>
            @endforeach
        </ul>
        @endif

        @if($canLink)
        {{-- Pick a record by typing part of its title, name or number
             (live search, lookup.tasks / lookup.paps: only records the
             user can open), or type the exact number. --}}
        @can('tasks.view')
        <form method="POST" action="{{ route('documents.links.store', $document) }}" class="doc-link-form">
            @csrf
            <div class="field">
                <label for="l-task">Link a task</label>
                <select id="l-task" name="task_id" data-remote="{{ route('lookup.tasks') }}" placeholder="Type a task title or number"
                        aria-describedby="l-task-help{{ $errors->has('task_id') ? ' l-task-error' : '' }}" @error('task_id') aria-invalid="true" @enderror>
                    <option value="">Type a task title or number</option>
                </select>
                <p class="field-help" id="l-task-help">Type part of the title or number, then choose the task.</p>
                @error('task_id')<p class="field-error" id="l-task-error">{{ $message }}</p>@enderror
            </div>
            <button type="submit" class="btn btn--secondary"><x-icon concept="link" /> Link task</button>
        </form>
        @endcan

        @can('paps.view')
        <form method="POST" action="{{ route('documents.links.store', $document) }}" class="doc-link-form">
            @csrf
            <div class="field">
                <label for="l-pap">Link a PAP</label>
                <select id="l-pap" name="pap_id" data-remote="{{ route('lookup.paps') }}" placeholder="Type a PAP code or name"
                        aria-describedby="l-pap-help{{ $errors->has('pap_id') ? ' l-pap-error' : '' }}" @error('pap_id') aria-invalid="true" @enderror>
                    <option value="">Type a PAP code or name</option>
                </select>
                <p class="field-help" id="l-pap-help">Type part of the code or name, then choose the PAP.</p>
                @error('pap_id')<p class="field-error" id="l-pap-error">{{ $message }}</p>@enderror
            </div>
            <button type="submit" class="btn btn--secondary"><x-icon concept="link" /> Link PAP</button>
        </form>
        @endcan

        <details class="doc-link-typed" @if($errors->has('reference')) open @endif>
            <summary>Have the number? Type it instead</summary>
            <form method="POST" action="{{ route('documents.links.store', $document) }}" class="doc-link-form">
                @csrf
                <div class="field">
                    <label for="l-ref">Task number or PAP code</label>
                    <input type="text" id="l-ref" name="reference" value="{{ old('reference') }}" maxlength="60" placeholder="{{ \App\Services\IdGenerator::example(\App\Services\IdGenerator::TASK) }} or PAP code"
                           aria-describedby="l-ref-help{{ $errors->has('reference') ? ' l-ref-error' : '' }}" @error('reference') aria-invalid="true" @enderror>
                    <p class="field-help" id="l-ref-help">Only records you can open are linked.</p>
                    @error('reference')<p class="field-error" id="l-ref-error">{{ $message }}</p>@enderror
                </div>
                <button type="submit" class="btn btn--secondary"><x-icon concept="link" /> Link record</button>
            </form>
        </details>
        @endif
    </x-panel>

    {{-- EDIT HISTORY --}}
    <x-panel title="Edits to details" id="history" tabindex="-1"
             description="Every change to the subject, category, reference no., sender or addressee, dates and remarks, with the old and new value.">
        @if($history->isEmpty())
            <p class="doc-muted">No edits since it was registered {{ $fmtTime($document->created_at) }}.</p>
        @else
        <ol class="doc-history">
            @foreach($history as $entry)
            <li class="doc-history-item">
                <p class="doc-history-head">
                    <strong>@include('partials.acting-by', ['log' => $entry])</strong>
                    <span class="doc-muted doc-num">{{ $fmtTime($entry->created_at) }}</span>
                </p>
                <dl class="doc-history-changes">
                    @foreach(($entry->changes ?? []) as $field => $change)
                    <div>
                        <dt>{{ \App\Models\DocumentAccessLog::FIELD_LABELS[$field] ?? $field }}</dt>
                        <dd>
                            <del>{{ filled($change['old'] ?? null) ? $change['old'] : 'blank' }}</del>
                            <x-icon name="arrow-right-long" /><span class="visually-hidden">changed to</span>
                            <ins>{{ filled($change['new'] ?? null) ? $change['new'] : 'blank' }}</ins>
                        </dd>
                    </div>
                    @endforeach
                </dl>
            </li>
            @endforeach
        </ol>
        @endif
    </x-panel>

    {{-- ACCESS LOG --}}
    @if($canSeeLog)
    <x-panel title="Access log" id="access-log" tabindex="-1"
             :description="'Last 20 views, previews, downloads, slip prints and edits. Visible to administrators and the heads of ' . $document->ownerLabel() . '.'">
        @if($accessLogs->isEmpty())
            <p class="doc-muted">No access recorded yet.</p>
        @else
        <div class="table-wrap">
            <table class="table table--compact">
                <thead>
                    <tr>
                        <th scope="col">Date and time</th>
                        <th scope="col">Person</th>
                        <th scope="col">Action</th>
                        <th scope="col">IP address</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($accessLogs as $log)
                    <tr>
                        <td class="doc-nowrap doc-num">{{ $fmtTime($log->created_at) }}</td>
                        <td>@include('partials.acting-by', ['log' => $log])</td>
                        <td>{{ $log->actionLabel() }}</td>
                        <td class="doc-mono">@if(filled($log->ip_address)){{ $log->ip_address }}@else<span class="nil">—</span>@endif</td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @endif
    </x-panel>
    @endif
</div>

{{-- EDIT DETAILS DIALOG --}}
@if($canEdit && ! $editBlocker)
@php
    $editErrors = $errors->edit;
    $editOld = fn (string $field, $current) => $editErrors->any() ? old($field) : $current;
    $dateValue = fn ($date) => $date ? $date->format('Y-m-d') : null;
@endphp
<x-modal id="editDialog" :title="'Edit details of ' . $controlNo" size="lg" :open="$editErrors->any()"
         description="The control number and logbook stay the same. Your name, the time and the old and new values are recorded under Edits to details.">
    <form method="POST" action="{{ route('documents.update', $document) }}" id="editForm" novalidate>
        @csrf
        @method('PUT')

        @if($editErrors->any())
        <p class="field-error doc-form-alert" role="alert">
            <x-icon concept="error" /> Nothing was saved. Check the highlighted fields.
        </p>
        @endif

        <div class="doc-form-grid">
            <div class="field doc-field--full">
                <label for="e-subject">Subject<span class="req" aria-hidden="true">*</span></label>
                <input type="text" id="e-subject" name="subject" value="{{ $editOld('subject', $document->displaySubject()) }}" maxlength="500" required
                       @error('subject', 'edit') aria-invalid="true" aria-describedby="e-subject-error" @enderror>
                @error('subject', 'edit')<p class="field-error" id="e-subject-error">{{ $message }}</p>@enderror
            </div>

            <div class="field">
                <label for="e-category">Category<span class="req" aria-hidden="true">*</span></label>
                <select id="e-category" name="category_id" required @error('category_id', 'edit') aria-invalid="true" aria-describedby="e-category-error" @enderror>
                    @foreach($editCategories as $category)
                        <option value="{{ $category->id }}" @selected((string) $editOld('category_id', $document->category_id) === (string) $category->id)>{{ $category->name }}{{ $category->is_active ? '' : ' (no longer used)' }}</option>
                    @endforeach
                </select>
                @error('category_id', 'edit')<p class="field-error" id="e-category-error">{{ $message }}</p>@enderror
            </div>

            <div class="field">
                <label for="e-number">Reference no. <span class="doc-optional">optional</span></label>
                <input type="text" id="e-number" name="document_number" value="{{ $editOld('document_number', $document->document_number) }}" maxlength="150"
                       placeholder="Number printed on the document"
                       @error('document_number', 'edit') aria-invalid="true" aria-describedby="e-number-error" @enderror>
                @error('document_number', 'edit')<p class="field-error" id="e-number-error">{{ $message }}</p>@enderror
            </div>

            @if($isIncoming)
            <div class="field doc-field--full">
                <label for="e-sender">From<span class="req" aria-hidden="true">*</span></label>
                <input type="text" id="e-sender" name="sender" value="{{ $editOld('sender', $document->sender) }}" maxlength="255" required
                       placeholder="Office, agency or taxpayer, e.g. City Treasurer, Cotabato City"
                       @error('sender', 'edit') aria-invalid="true" aria-describedby="e-sender-error" @enderror>
                @error('sender', 'edit')<p class="field-error" id="e-sender-error">{{ $message }}</p>@enderror
            </div>
            @elseif($isOutgoing)
            <div class="field doc-field--full">
                <label for="e-recipient">To<span class="req" aria-hidden="true">*</span></label>
                <input type="text" id="e-recipient" name="recipient" value="{{ $editOld('recipient', $document->recipient) }}" maxlength="255" required
                       placeholder="Addressee, e.g. Municipal Assessors, Lanao del Sur"
                       @error('recipient', 'edit') aria-invalid="true" aria-describedby="e-recipient-error" @enderror>
                @error('recipient', 'edit')<p class="field-error" id="e-recipient-error">{{ $message }}</p>@enderror
            </div>
            @endif

            <div class="field">
                <label for="e-date">Date of document <span class="doc-optional">optional</span></label>
                <input type="date" id="e-date" name="document_date" value="{{ $editOld('document_date', $dateValue($document->document_date)) }}"
                       @error('document_date', 'edit') aria-invalid="true" aria-describedby="e-date-error" @enderror>
                @error('document_date', 'edit')<p class="field-error" id="e-date-error">{{ $message }}</p>@enderror
            </div>

            @if($isIncoming)
            <div class="field">
                <label for="e-received">Date received<span class="req" aria-hidden="true">*</span></label>
                <input type="date" id="e-received" name="date_received" required max="{{ now()->toDateString() }}"
                       value="{{ $editOld('date_received', $dateValue($document->date_received)) }}"
                       @error('date_received', 'edit') aria-invalid="true" aria-describedby="e-received-error" @enderror>
                @error('date_received', 'edit')<p class="field-error" id="e-received-error">{{ $message }}</p>@enderror
            </div>
            @endif

            <div class="field doc-field--full">
                <label for="e-remarks">Remarks <span class="doc-optional">optional</span></label>
                <textarea id="e-remarks" name="description" rows="3" maxlength="2000"
                          placeholder="e.g. Original received without the annexes; annexes to follow by email"
                          @error('description', 'edit') aria-invalid="true" aria-describedby="e-remarks-error" @enderror>{{ $editOld('description', $document->description) }}</textarea>
                @error('description', 'edit')<p class="field-error" id="e-remarks-error">{{ $message }}</p>@enderror
            </div>
        </div>
    </form>

    <x-slot:footer>
        <button type="button" class="btn btn--secondary" data-modal-close>Cancel</button>
        <button type="submit" class="btn btn--primary" form="editForm">Save changes</button>
    </x-slot:footer>
</x-modal>
@endif
@endsection
