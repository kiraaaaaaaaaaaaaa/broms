@extends('layouts.app')

@use('App\Services\ReportService', 'R')
@use('App\Models\PapActivity')

@section('title', $pap->pap_code ?? 'PAP Details')
@section('page-title', 'PAP Details')
@section('page-description', ($pap->pap_code ?? 'No PAP code') . ' · ' . $pap->name)

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/pap-monitoring.css') }}?v={{ @filemtime(public_path('css/pap-monitoring.css')) }}">
@endpush

@section('content')
@php
    [$papPill, $papPillLabel] = \App\Models\PapStatus::pill($pap->status?->name);
    $initials = fn (?string $name) => $name
        ? collect(preg_split('/\s+/', trim($name)))->filter()->map(fn ($p) => mb_strtoupper(mb_substr($p, 0, 1)))->take(3)->implode('')
        : '—';
    $transactions = $pap->budgetAllocations
        ->flatMap(fn ($line) => $line->transactions->each(fn ($t) => $t->setRelation('allocation', $line)))
        ->sortByDesc(fn ($t) => $t->transaction_date->format('Y-m-d') . sprintf('%010d', $t->id))
        ->values();
    $activeStatuses = \App\Services\WorkflowProgressService::ACTIVE_STATUSES;
    $openTaskCount = $pap->tasks->filter(fn ($t) => in_array($t->status?->name, $activeStatuses, true) || $t->status?->name === 'On Hold')->count();
    $overdueTaskCount = $pap->tasks->filter(fn ($t) => $t->due_date && $t->due_date->lt(today()) && in_array($t->status?->name, $activeStatuses, true))->count();
    $createTaskUrl = $canCreateTask
        ? route('tasks.create', ['pap_id' => $pap->id, 'from' => 'pap:' . $pap->id])
        : null;
    $canSeeDocuments = \Illuminate\Support\Facades\Gate::allows('viewAny', \App\Models\Document::class);
    $taskFiltered = $taskFilters['status'] !== '' || $taskFilters['q'] !== '';

    // A budget save or a failed budget form lands on the Budget tab; a
    // failed document link on Linked documents.
    $budgetBags = collect($errors->getBags())->keys()->contains(fn ($bag) => in_array($bag, ['allocation', 'transaction'], true) || preg_match('/^(line|entry)\d+$/', $bag));
    $forcedTab = match (true) {
        $budgetBags || session()->has('budget_success') || session()->has('budget_error') => 'budget',
        $errors->has('document_id') => 'documents',
        default => null,
    };

    $tabs = [
        'info' => 'PAP information',
        'activities' => ['label' => 'Activities', 'count' => $pap->activities->count()],
        'budget' => ['label' => 'Budget', 'count' => $pap->budgetAllocations->count()],
        'tasks' => ['label' => 'Tasks', 'count' => $pap->tasks->count()],
        'documents' => $canSeeDocuments ? ['label' => 'Linked documents', 'count' => $linkedDocuments->count()] : null,
        'history' => 'History',
    ];
@endphp

<div class="pm-page">

    <x-page-header :title="$pap->name"
                   :breadcrumbs="[['PAPs', route('paps.index')], [$pap->pap_code ?: 'PAP']]">
        <x-slot:actions>
            @if($canUpdate)
                <a href="{{ route('paps.edit', $pap) }}" class="btn btn--secondary"><x-icon concept="edit" /> Edit PAP</a>
            @endif
            @if($createTaskUrl)
                <a href="{{ $createTaskUrl }}" class="btn btn--secondary"><x-icon concept="add" /> New task</a>
            @endif
            <button type="button" class="btn btn--secondary" data-print-page><x-icon concept="print" /> Print summary</button>
        </x-slot:actions>
    </x-page-header>

    {{-- SUMMARY --}}
    <section class="x-summary" aria-label="PAP summary">
        <div>
            <p class="x-summary__id">
                <x-control-no :value="$pap->pap_code" label="PAP code" />
                <x-status :status="$papPill" :label="$papPillLabel" />
            </p>
            <dl class="x-summary__facts">
                <div><dt>Fiscal year</dt><dd>{{ $pap->fiscalYear ? 'FY ' . $pap->fiscalYear->year : 'No fiscal year' }}</dd></div>
                <div><dt>Division</dt><dd>{{ $pap->division?->name ?? 'No division' }}</dd></div>
                <div><dt>Focal person</dt><dd>{{ $pap->focalUser?->name ?? 'Unassigned' }}</dd></div>
                <div>
                    <dt>Activities</dt>
                    <dd>
                        <strong class="tnum">{{ $pap->activities->count() }}</strong>
                        @if($canViewActivities && $pap->activities->isNotEmpty())
                            <a href="{{ route('activities.index', ['pap' => $pap->id]) }}">{{ \Illuminate\Support\Str::plural('activity', $pap->activities->count()) }}</a>
                        @else
                            {{ \Illuminate\Support\Str::plural('activity', $pap->activities->count()) }}
                        @endif
                    </dd>
                </div>
                <div>
                    <dt>Tasks</dt>
                    <dd>
                        <strong class="tnum">{{ $openTaskCount }}</strong>
                        <a href="{{ route('tasks.index', ['pap' => $pap->id, 'open' => 1]) }}">open {{ \Illuminate\Support\Str::plural('task', $openTaskCount) }}</a>
                        @if($overdueTaskCount)
                            · <strong class="tnum is-overdue">{{ $overdueTaskCount }}</strong>
                            <a href="{{ route('tasks.index', ['pap' => $pap->id, 'overdue' => 1]) }}">overdue</a>
                        @endif
                    </dd>
                </div>
            </dl>
        </div>

        <div class="x-summary__meters">
            <div>
                <p class="x-summary__meter-label"><span>Overall progress (activities completed)</span></p>
                @include('reports.partials.bar', ['value' => $physical['pct'], 'label' => 'Overall progress: activities completed'])
                <p class="x-summary__meter-note">{{ $physical['completed'] }} of {{ $physical['activities'] }} {{ \Illuminate\Support\Str::plural('activity', $physical['activities']) }} completed</p>
            </div>
            <div>
                <p class="x-summary__meter-label"><span>Budget used (allotment obligated)</span></p>
                @include('reports.partials.bar', ['value' => $financial['utilization_pct'], 'label' => 'Budget utilization'])
                <p class="x-summary__meter-note">
                    @if($financial['lines'] === 0)
                        No budget lines yet
                    @else
                        <x-money :amount="$financial['obligations']" /> of <x-money :amount="$financial['allotment']" />
                    @endif
                </p>
            </div>
        </div>
    </section>

    <x-tabs name="pap" label="PAP sections" :tabs="$tabs" :active="$forcedTab">

    {{-- PAP INFORMATION --}}
    <x-tabs.panel name="info" title="PAP information" print>
        {{-- PROGRESS: physical and financial side by side --}}
        <section class="pm-progress" aria-label="Physical and financial progress">
            <article class="pm-card pm-progress__card">
                <header class="pm-card__head">
                    <h3>Activities completed <span class="tag">Physical</span></h3>
                </header>
                <p class="pm-big tnum">{{ R::pct($physical['pct']) }}</p>
                @include('reports.partials.bar', ['value' => $physical['pct'], 'label' => 'Physical accomplishment'])
                <dl class="pm-figures">
                    <div><dt>Activities completed</dt><dd>{{ $physical['completed'] }} of {{ $physical['activities'] }}</dd></div>
                    <div><dt>Tasks completed</dt><dd>{{ $physical['tasks_completed'] }} of {{ $physical['tasks'] }} ({{ R::pct($physical['task_pct']) }})</dd></div>
                </dl>
                <p class="pm-note">Completed activities ÷ activities planned, Cancelled excluded. Same formula as the PAP Accomplishment report.</p>
            </article>

            <article class="pm-card pm-progress__card">
                <header class="pm-card__head">
                    <h3>Allotment obligated <span class="tag">Financial</span></h3>
                </header>
                <p class="pm-big tnum">{{ R::pct($financial['utilization_pct']) }}</p>
                @include('reports.partials.bar', ['value' => $financial['utilization_pct'], 'label' => 'Budget utilization'])
                <dl class="pm-figures pm-figures--money">
                    <div><dt>Allotment</dt><dd><x-money :amount="$financial['allotment']" /></dd></div>
                    <div><dt>Obligations</dt><dd><x-money :amount="$financial['obligations']" /></dd></div>
                    <div><dt>Disbursements</dt><dd><x-money :amount="$financial['disbursements']" /> <span class="pm-muted">({{ R::pct($financial['disbursement_pct']) }} of obligations)</span></dd></div>
                    <div><dt>Unobligated balance</dt><dd><x-money :amount="$financial['unobligated']" /></dd></div>
                </dl>
                @if($financial['lines'] === 0)
                    <p class="pm-note">No budget lines yet.{{ $canUpdate ? ' Add the allotment in the Budget tab.' : '' }}</p>
                @else
                    <p class="pm-note">Obligations ÷ allotment. Disbursement rate = disbursements ÷ obligations.</p>
                @endif
            </article>
        </section>

        <section class="pm-card" aria-labelledby="pm-info-title">
            <header class="pm-card__head">
                <h3 id="pm-info-title">Details</h3>
            </header>

            <dl class="pm-info">
                <div><dt>Fiscal year</dt><dd>{{ $pap->fiscalYear?->year ?? '—' }}</dd></div>
                <div><dt>Division</dt><dd>{{ $pap->division?->name ?? '—' }}</dd></div>
                <div><dt>Fund source</dt><dd>{{ $pap->fundSource?->name ?? '—' }}</dd></div>
                <div><dt>Program</dt><dd>{{ $pap->program?->name ?? '—' }}</dd></div>
                <div><dt>Output category</dt><dd>{{ $pap->outputCategory?->name ?? '—' }}</dd></div>
                <div><dt>Focal person</dt><dd>{{ $pap->focalUser?->name ?? 'Unassigned' }}</dd></div>
                <div><dt>Start date</dt><dd class="tnum">{{ $pap->start_date?->display() ?? '—' }}</dd></div>
                <div><dt>End date</dt><dd class="tnum">{{ $pap->end_date?->display() ?? '—' }}</dd></div>
            </dl>

            @if($pap->description)
                <p class="pm-description">{{ $pap->description }}</p>
            @endif
        </section>

        @if($canDelete)
            <x-panel id="pap-delete" title="Delete PAP" variant="muted" data-print-hide>
                @if($deleteBlocker)
                    <p class="pm-note">{{ $deleteBlocker }}</p>
                @else
                    <p class="pm-note">The PAP, its activities and budget lines leave PAP lists and reports. It has no tasks and no recorded obligations or disbursements. An administrator can restore it from the database.</p>
                    <x-confirm :action="route('paps.destroy', $pap)" method="DELETE" size="md"
                               label="Delete PAP" icon="delete"
                               :confirm-label="'Confirm: delete ' . $pap->pap_code"
                               description="The PAP, its activities and budget lines leave PAP lists and reports. An administrator can restore it from the database." />
                @endif
            </x-panel>
        @endif
    </x-tabs.panel>

    {{-- ACTIVITIES --}}
    <x-tabs.panel name="activities" title="Activities">
    <section class="pm-card" aria-labelledby="pm-activities-title">
        <header class="pm-card__head">
            <div>
                <h3 id="pm-activities-title">Activities ({{ $pap->activities->count() }})</h3>
                <p>Status is worked out from the schedule and tasks, as in the Activity Monitoring report.</p>
            </div>
            <div class="btn-row">
                @if($canViewActivities && $pap->activities->isNotEmpty())
                    <a href="{{ route('activities.index', ['pap' => $pap->id]) }}" class="btn btn--ghost btn--sm">View in activity list</a>
                @endif
                @if($canCreateActivity)
                    <a href="{{ route('activities.create', ['pap_id' => $pap->id]) }}" class="btn btn--secondary btn--sm">
                        <x-icon concept="add" /> Add activity
                    </a>
                @endif
            </div>
        </header>

        <div class="table-wrap pm-table-wrap" tabindex="0" role="region" aria-labelledby="pm-activities-title">
            <table class="table pm-table" data-client-page="10" data-client-page-label="activities">
                <thead>
                    <tr>
                        <th scope="col">Activity</th>
                        <th scope="col">Schedule</th>
                        <th scope="col">Location</th>
                        <th scope="col">Focal person</th>
                        <th scope="col" class="pm-col-progress">Tasks done</th>
                        <th scope="col">Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($pap->activities->sortBy(fn ($a) => $a->start_date?->timestamp ?? PHP_INT_MAX) as $activity)
                        @php
                            $monitoring = $activity->monitoringStatus();
                            [$aPill, $aLabel] = PapActivity::monitoringPill($monitoring);
                            $aTasks = $activity->countableTasks();
                            $aDone = $aTasks->filter(fn ($t) => $t->status?->name === 'Completed')->count();
                        @endphp
                        <tr>
                            <td>
                                @if($canViewActivities)
                                    <a href="{{ route('activities.show', $activity) }}">{{ $activity->title }}</a>
                                @else
                                    {{ $activity->title }}
                                @endif
                            </td>
                            <td class="tnum nowrap">
                                {{ $activity->start_date?->display() ?? '—' }}
                                @if($activity->end_date && (!$activity->start_date || !$activity->end_date->isSameDay($activity->start_date)))
                                    <span class="pm-sub">to {{ $activity->end_date->display() }}</span>
                                @endif
                            </td>
                            <td>{{ $activity->location ?: '—' }}</td>
                            <td>{!! $activity->focalPerson ? e($activity->focalPerson->name) : '<span class="nil">Unassigned</span>' !!}</td>
                            <td class="pm-col-progress">
                                @include('reports.partials.bar', ['value' => $aTasks->count() ? round($aDone / $aTasks->count() * 100, 1) : null, 'label' => 'Tasks done for ' . $activity->title])
                                <span class="pm-sub tnum">{{ $aDone }} of {{ $aTasks->count() }}</span>
                            </td>
                            <td><x-status :status="$aPill" :label="$aLabel" /></td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6">
                                <x-empty compact icon="activities"
                                         title="No activities yet"
                                         body="Add the first activity to start tracking physical accomplishment."
                                         :action="$canCreateActivity ? ['label' => 'Add activity', 'href' => route('activities.create', ['pap_id' => $pap->id])] : null" />
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
    </x-tabs.panel>

    {{-- BUDGET --}}
    <x-tabs.panel name="budget" title="Budget">
    <section class="pm-card" id="budget" aria-labelledby="pm-budget-title">
        <header class="pm-card__head">
            <div>
                <h3 id="pm-budget-title">Budget</h3>
                <p>Allotment per budget line, with obligations (ORS/BURS) and disbursements (DV) recorded against it.</p>
            </div>
        </header>

        {{-- Budget save/delete notices sit here, where the redirect to #budget lands, not in the page-top flash. --}}
        @foreach(['budget_success' => 'success', 'budget_error' => 'error'] as $key => $tone)
            @if(session($key))
                <div class="pm-alert pm-alert--{{ $tone }}" role="{{ $tone === 'success' ? 'status' : 'alert' }}">
                    <x-icon :concept="$tone === 'success' ? 'success' : 'error'" />
                    <p>{{ session($key) }}</p>
                </div>
            @endif
        @endforeach

        <div class="table-wrap pm-table-wrap" tabindex="0" role="region" aria-label="Budget lines">
            <table class="table pm-table">
                <thead>
                    <tr>
                        <th scope="col">Budget line</th>
                        <th scope="col">Fund</th>
                        <th scope="col" class="num">Allotment</th>
                        <th scope="col" class="num">Obligations</th>
                        <th scope="col" class="num">Disbursements</th>
                        <th scope="col" class="num">Unobligated</th>
                        <th scope="col" class="num">Utilization</th>
                        @if($canUpdate)<th scope="col"><span class="visually-hidden">Actions</span></th>@endif
                    </tr>
                </thead>
                <tbody>
                    @forelse($pap->budgetAllocations as $line)
                        @php
                            $lineBag = $errors->getBag('line' . $line->id);
                            $lineOld = fn (string $field, $current) => $lineBag->any() ? old($field) : $current;
                            $lineEntries = $line->transactions->count();
                        @endphp
                        <tr id="line-{{ $line->id }}">
                            <td>
                                {{ $line->particulars ?: 'Budget line' }}
                                <span class="pm-sub">
                                    {{ $line->expense_class ?: 'No expense class' }}@if($line->object_code) · <span class="pm-mono">{{ $line->object_code }}</span>@endif
                                </span>
                            </td>
                            <td class="nowrap" title="{{ $line->fundSource?->name }}">{{ $line->fundSource?->code ?: $line->fundSource?->name }}</td>
                            <td class="num"><x-money :amount="$line->allocated_amount" /></td>
                            <td class="num"><x-money :amount="$line->obligated_amount" /></td>
                            <td class="num"><x-money :amount="$line->expended_amount" /></td>
                            <td class="num"><x-money :amount="$line->unobligatedBalance()" /></td>
                            <td class="num">{{ R::pct($line->allotment() > 0 ? round($line->obligations() / $line->allotment() * 100, 1) : null) }}</td>
                            @if($canUpdate)
                                <td class="pm-row-actions">
                                    <button type="button" class="btn btn--secondary btn--sm" data-pm-toggle="line-edit-{{ $line->id }}" aria-expanded="{{ $lineBag->any() ? 'true' : 'false' }}" aria-controls="line-edit-{{ $line->id }}">
                                        Edit<span class="visually-hidden"> {{ $line->label() }}</span>
                                    </button>
                                </td>
                            @endif
                        </tr>
                        @if($canUpdate)
                            <tr class="pm-edit-row" id="line-edit-{{ $line->id }}" @unless($lineBag->any()) hidden @endunless>
                                <td colspan="8">
                                    <form method="POST" action="{{ route('paps.budget-allocations.update', [$pap, $line]) }}" class="pm-form pm-form--inline" aria-labelledby="line-edit-title-{{ $line->id }}">
                                        @csrf
                                        @method('PUT')
                                        <h3 id="line-edit-title-{{ $line->id }}" tabindex="-1">Edit budget line: {{ $line->label() }}</h3>

                                        @if($lineBag->any())
                                            <div class="pm-alert pm-alert--error" role="alert">
                                                <p>Nothing was saved.</p>
                                                <ul>@foreach($lineBag->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
                                            </div>
                                        @endif

                                        <div class="pm-form__grid pm-form__grid--3">
                                            <div class="field pm-field">
                                                <label for="le-fund-{{ $line->id }}">Fund source</label>
                                                <select id="le-fund-{{ $line->id }}" name="fund_source_id" required data-searchable>
                                                    @foreach($fundSources as $fund)
                                                        <option value="{{ $fund->id }}" @selected((string) $lineOld('fund_source_id', $line->fund_source_id) === (string) $fund->id)>{{ $fund->code ? $fund->code . ' - ' : '' }}{{ $fund->name }}</option>
                                                    @endforeach
                                                    @if($line->fundSource && ! $fundSources->contains('id', $line->fund_source_id))
                                                        <option value="{{ $line->fund_source_id }}" @selected((string) $lineOld('fund_source_id', $line->fund_source_id) === (string) $line->fund_source_id)>{{ $line->fundSource->name }} (inactive)</option>
                                                    @endif
                                                </select>
                                            </div>
                                            <div class="field pm-field">
                                                <label for="le-class-{{ $line->id }}">Expense class</label>
                                                <select id="le-class-{{ $line->id }}" name="expense_class">
                                                    <option value="">Not specified</option>
                                                    @foreach($expenseClasses as $code => $label)
                                                        <option value="{{ $code }}" @selected($lineOld('expense_class', $line->expense_class) === $code)>{{ $code }} - {{ $label }}</option>
                                                    @endforeach
                                                </select>
                                            </div>
                                            <div class="field pm-field">
                                                <label for="le-object-{{ $line->id }}">Object code (UACS)</label>
                                                <input id="le-object-{{ $line->id }}" name="object_code" class="pm-mono" maxlength="50" value="{{ $lineOld('object_code', $line->object_code) }}" placeholder="5-02-02-010">
                                            </div>
                                            <div class="field pm-field pm-field--span2">
                                                <label for="le-particulars-{{ $line->id }}">Particulars</label>
                                                <input id="le-particulars-{{ $line->id }}" name="particulars" maxlength="255" required value="{{ $lineOld('particulars', $line->particulars) }}">
                                            </div>
                                            <div class="field pm-field">
                                                <label for="le-amount-{{ $line->id }}">Allotment (₱)</label>
                                                <input id="le-amount-{{ $line->id }}" name="allocated_amount" class="tnum" type="number" step="0.01" min="{{ max(0.01, $line->obligations()) }}" inputmode="decimal" required
                                                       value="{{ $lineOld('allocated_amount', number_format((float) $line->allocated_amount, 2, '.', '')) }}" aria-describedby="le-amount-help-{{ $line->id }}">
                                                <p class="field-help pm-help" id="le-amount-help-{{ $line->id }}">
                                                    @if($line->obligations() > 0)
                                                        At least {{ R::peso($line->obligations()) }}, the amount already obligated.
                                                    @else
                                                        Nothing obligated yet.
                                                    @endif
                                                </p>
                                            </div>
                                            <div class="field pm-field pm-field--wide">
                                                <label for="le-remarks-{{ $line->id }}">Remarks (optional)</label>
                                                <input id="le-remarks-{{ $line->id }}" name="remarks" maxlength="1000" value="{{ $lineOld('remarks', $line->remarks) }}" placeholder="e.g. Realigned per SARO-BARMM-2026-0042">
                                            </div>
                                        </div>
                                        <div class="pm-form-actions pm-form-actions--split">
                                            @if($lineEntries > 0)
                                                <button type="button" class="btn btn--danger" data-pm-toggle="line-delete-{{ $line->id }}" aria-expanded="false" aria-controls="line-delete-{{ $line->id }}">
                                                    <x-icon concept="delete" /> Delete line
                                                </button>
                                            @else
                                                <button type="submit" form="line-delete-form-{{ $line->id }}" class="btn btn--danger"
                                                        data-confirm
                                                        data-confirm-tone="danger"
                                                        data-confirm-title="Delete {{ $line->label() }}?"
                                                        data-confirm-text="The {{ R::peso($line->allocated_amount) }} allotment comes off this PAP's budget and the Budget Utilization report. The deletion is kept in the budget change log."
                                                        data-confirm-button="Delete budget line"
                                                        data-confirm-cancel="Keep line">
                                                    <x-icon concept="delete" /> Delete line
                                                </button>
                                            @endif
                                            <span class="pm-form-actions__end">
                                                <button type="button" class="btn btn--secondary" data-pm-toggle="line-edit-{{ $line->id }}">Cancel</button>
                                                <button type="submit" class="btn btn--primary">Save budget line</button>
                                            </span>
                                        </div>
                                    </form>

                                    @if($lineEntries > 0)
                                        <section class="pm-confirm pm-confirm--nested" id="line-delete-{{ $line->id }}" hidden aria-labelledby="line-delete-title-{{ $line->id }}">
                                            <h3 id="line-delete-title-{{ $line->id }}" tabindex="-1">Delete {{ $line->label() }}?</h3>
                                            <p>This line can't be deleted: {{ $lineEntries }} obligation/disbursement {{ \Illuminate\Support\Str::plural('entry', $lineEntries) }} {{ $lineEntries === 1 ? 'is' : 'are' }} recorded against it. Delete or correct those entries first; the ledger must stay complete.</p>
                                            <div class="pm-confirm__actions">
                                                <button type="button" class="btn btn--secondary" data-pm-toggle="line-delete-{{ $line->id }}">Close</button>
                                            </div>
                                        </section>
                                    @else
                                        {{-- Sent by "Delete line" above (form attribute), after the confirmation dialog. --}}
                                        <form method="POST" action="{{ route('paps.budget-allocations.destroy', [$pap, $line]) }}" id="line-delete-form-{{ $line->id }}" hidden>
                                            @csrf
                                            @method('DELETE')
                                        </form>
                                    @endif
                                </td>
                            </tr>
                        @endif
                    @empty
                        <tr>
                            <td colspan="{{ $canUpdate ? 8 : 7 }}" class="pm-empty">No budget lines recorded for this PAP.</td>
                        </tr>
                    @endforelse
                </tbody>
                @if($pap->budgetAllocations->isNotEmpty())
                    <tfoot>
                        <tr>
                            <th scope="row" colspan="2">Total</th>
                            <td class="num"><x-money :amount="$financial['allotment']" /></td>
                            <td class="num"><x-money :amount="$financial['obligations']" /></td>
                            <td class="num"><x-money :amount="$financial['disbursements']" /></td>
                            <td class="num"><x-money :amount="$financial['unobligated']" /></td>
                            <td class="num">{{ R::pct($financial['utilization_pct']) }}</td>
                            @if($canUpdate)<td></td>@endif
                        </tr>
                    </tfoot>
                @endif
            </table>
        </div>

        @if($transactions->isNotEmpty())
            <h3 class="pm-subhead">Obligations and disbursements</h3>
            <div class="table-wrap pm-table-wrap" tabindex="0" role="region" aria-label="Obligation and disbursement entries">
                <table class="table pm-table">
                    <thead>
                        <tr>
                            <th scope="col">Date</th>
                            <th scope="col">Type</th>
                            <th scope="col">Reference no.</th>
                            <th scope="col">Budget line</th>
                            <th scope="col" class="num">Amount</th>
                            <th scope="col">Recorded</th>
                            @if($canUpdate)<th scope="col"><span class="visually-hidden">Actions</span></th>@endif
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($transactions as $entry)
                            @php
                                $entryBag = $errors->getBag('entry' . $entry->id);
                                $entryOld = fn (string $field, $current) => $entryBag->any() ? old($field) : $current;
                                $entryName = $entry->type . ' ' . ($entry->reference_no ?: '#' . $entry->id);
                                $entryLine = $entry->allocation;
                                $isObligation = $entry->type === \App\Models\BudgetTransaction::OBLIGATION;
                                // Same rule as PapController::ledgerViolation, shown before the user types.
                                $entryMax = $entryLine
                                    ? ($isObligation
                                        ? $entryLine->allotment() - $entryLine->obligations() + (float) $entry->amount
                                        : $entryLine->obligations() - $entryLine->disbursements() + (float) $entry->amount)
                                    : null;
                                $entryMin = $entryLine && $isObligation
                                    ? max(0.01, $entryLine->disbursements() - ($entryLine->obligations() - (float) $entry->amount))
                                    : 0.01;
                                $deleteBlocked = $entryLine && $isObligation
                                    && ($entryLine->obligations() - (float) $entry->amount) + 0.004 < $entryLine->disbursements();
                            @endphp
                            <tr id="entry-{{ $entry->id }}">
                                <td class="tnum nowrap">{{ $entry->transaction_date->display() }}</td>
                                <td>{{ $entry->type }}</td>
                                <td class="pm-mono nowrap"><x-control-no :value="$entry->reference_no" label="reference no." /></td>
                                <td>
                                    {{ $entry->allocation?->particulars ?? '—' }}
                                    @if($entry->particulars)<span class="pm-sub">{{ $entry->particulars }}</span>@endif
                                </td>
                                <td class="num"><x-money :amount="$entry->amount" /></td>
                                <td>
                                    <span class="pm-stamp" title="Recorded by {{ $entry->creator?->name ?? 'system' }}">
                                        <span class="pm-stamp__label">Recorded</span>
                                        <span class="tnum">{{ $entry->created_at?->copy()->setTimezone('Asia/Manila')->displayTime() }}</span>
                                        <span class="pm-stamp__initials">{{ $initials($entry->creator?->name) }}</span>
                                    </span>
                                </td>
                                @if($canUpdate)
                                    <td class="pm-row-actions">
                                        <button type="button" class="btn btn--secondary btn--sm" data-pm-toggle="entry-edit-{{ $entry->id }}" aria-expanded="{{ $entryBag->any() ? 'true' : 'false' }}" aria-controls="entry-edit-{{ $entry->id }}">
                                            Edit<span class="visually-hidden"> {{ $entryName }}</span>
                                        </button>
                                    </td>
                                @endif
                            </tr>
                            @if($canUpdate)
                                <tr class="pm-edit-row" id="entry-edit-{{ $entry->id }}" @unless($entryBag->any()) hidden @endunless>
                                    <td colspan="7">
                                        <form method="POST" action="{{ route('paps.budget-transactions.update', [$pap, $entry]) }}" class="pm-form pm-form--inline" aria-labelledby="entry-edit-title-{{ $entry->id }}">
                                            @csrf
                                            @method('PUT')
                                            <h4 id="entry-edit-title-{{ $entry->id }}" tabindex="-1">Edit {{ mb_strtolower($entry->type) }} <span class="pm-mono">{{ $entry->reference_no }}</span></h4>
                                            <p class="field-help pm-help">
                                                On {{ $entryLine?->label() ?? 'its budget line' }}. To change the type or the budget line, delete this entry and record it again.
                                            </p>

                                            @if($entryBag->any())
                                                <div class="pm-alert pm-alert--error" role="alert">
                                                    <p>Nothing was saved.</p>
                                                    <ul>@foreach($entryBag->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
                                                </div>
                                            @endif

                                            <div class="pm-form__grid pm-form__grid--3">
                                                <div class="field pm-field">
                                                    <label for="ee-date-{{ $entry->id }}">Date</label>
                                                    <input id="ee-date-{{ $entry->id }}" name="transaction_date" type="date" required max="{{ now('Asia/Manila')->format('Y-m-d') }}" value="{{ $entryOld('transaction_date', $entry->transaction_date->format('Y-m-d')) }}">
                                                </div>
                                                <div class="field pm-field">
                                                    <label for="ee-ref-{{ $entry->id }}">{{ $isObligation ? 'ORS/BURS no.' : 'DV or check no.' }}</label>
                                                    <input id="ee-ref-{{ $entry->id }}" name="reference_no" class="pm-mono" maxlength="60" required value="{{ $entryOld('reference_no', $entry->reference_no) }}">
                                                </div>
                                                <div class="field pm-field">
                                                    <label for="ee-amount-{{ $entry->id }}">Amount (₱)</label>
                                                    <input id="ee-amount-{{ $entry->id }}" name="amount" class="tnum" type="number" step="0.01" min="{{ number_format(min($entryMin, max((float) $entry->amount, 0.01)), 2, '.', '') }}" @if($entryMax !== null) max="{{ number_format(max($entryMax, (float) $entry->amount, 0.01), 2, '.', '') }}" @endif inputmode="decimal" required
                                                           value="{{ $entryOld('amount', number_format((float) $entry->amount, 2, '.', '')) }}" aria-describedby="ee-amount-help-{{ $entry->id }}">
                                                    <p class="field-help pm-help tnum" id="ee-amount-help-{{ $entry->id }}">
                                                        @if($entryMax !== null)
                                                            Up to {{ R::peso(max($entryMax, 0)) }}{{ $isObligation ? ' (allotment left on the line)' : ' (unpaid obligations on the line)' }}@if($isObligation && $entryMin > 0.01), at least {{ R::peso($entryMin) }} (already disbursed)@endif.
                                                        @endif
                                                    </p>
                                                </div>
                                                <div class="field pm-field pm-field--wide">
                                                    <label for="ee-particulars-{{ $entry->id }}">Particulars (optional)</label>
                                                    <input id="ee-particulars-{{ $entry->id }}" name="particulars" maxlength="255" value="{{ $entryOld('particulars', $entry->particulars) }}">
                                                </div>
                                            </div>
                                            <div class="pm-form-actions pm-form-actions--split">
                                                @if($deleteBlocked)
                                                    <button type="button" class="btn btn--danger" data-pm-toggle="entry-delete-{{ $entry->id }}" aria-expanded="false" aria-controls="entry-delete-{{ $entry->id }}">
                                                        <x-icon concept="delete" /> Delete entry
                                                    </button>
                                                @else
                                                    <button type="submit" form="entry-delete-form-{{ $entry->id }}" class="btn btn--danger"
                                                            data-confirm
                                                            data-confirm-tone="danger"
                                                            data-confirm-title="Delete {{ $entryName }}?"
                                                            data-confirm-text="{{ R::peso($entry->amount) }} comes off the line's {{ $isObligation ? 'obligations' : 'disbursements' }}. The deletion, with the amount and reference no., is kept in the budget change log."
                                                            data-confirm-button="Delete entry"
                                                            data-confirm-cancel="Keep entry">
                                                        <x-icon concept="delete" /> Delete entry
                                                    </button>
                                                @endif
                                                <span class="pm-form-actions__end">
                                                    <button type="button" class="btn btn--secondary" data-pm-toggle="entry-edit-{{ $entry->id }}">Cancel</button>
                                                    <button type="submit" class="btn btn--primary">Save entry</button>
                                                </span>
                                            </div>
                                        </form>

                                        @if($deleteBlocked)
                                            <section class="pm-confirm pm-confirm--nested" id="entry-delete-{{ $entry->id }}" hidden aria-labelledby="entry-delete-title-{{ $entry->id }}">
                                                <h3 id="entry-delete-title-{{ $entry->id }}" tabindex="-1">Delete {{ $entryName }}?</h3>
                                                <p>This obligation can't be deleted: {{ R::peso($entryLine->disbursements()) }} has already been disbursed on this line, and only {{ R::peso($entryLine->obligations() - (float) $entry->amount) }} of obligations would remain. Delete or correct the disbursement first.</p>
                                                <div class="pm-confirm__actions">
                                                    <button type="button" class="btn btn--secondary" data-pm-toggle="entry-delete-{{ $entry->id }}">Close</button>
                                                </div>
                                            </section>
                                        @else
                                            {{-- Sent by "Delete entry" above (form attribute), after the confirmation dialog. --}}
                                            <form method="POST" action="{{ route('paps.budget-transactions.destroy', [$pap, $entry]) }}" id="entry-delete-form-{{ $entry->id }}" hidden>
                                                @csrf
                                                @method('DELETE')
                                            </form>
                                        @endif
                                    </td>
                                </tr>
                            @endif
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        @if($budgetAudit->isNotEmpty())
            <details class="pm-audit" id="budget-log">
                <summary>
                    <span class="pm-audit__title">Budget change log</span>
                    <span class="pm-sub">Last {{ $budgetAudit->count() }} {{ \Illuminate\Support\Str::plural('change', $budgetAudit->count()) }} to budget lines and entries: who, when, old and new values.</span>
                </summary>
                <div class="table-wrap pm-table-wrap" tabindex="0" role="region" aria-label="Budget change log">
                    <table class="table table--compact pm-table">
                        <thead>
                            <tr>
                                <th scope="col">When</th>
                                <th scope="col">By</th>
                                <th scope="col">Change</th>
                                <th scope="col">Details</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($budgetAudit as $log)
                                <tr>
                                    <td class="tnum nowrap">{{ $log->created_at?->copy()->setTimezone('Asia/Manila')->displayTime() }}</td>
                                    <td class="nowrap">@include('partials.acting-by', ['log' => $log])</td>
                                    <td>
                                        <span class="pm-audit__action pm-audit__action--{{ $log->action }}">{{ $log->actionLabel() }}</span>
                                        {{ $log->recordLabel() }}
                                        <span class="pm-sub">{{ $log->label }}</span>
                                    </td>
                                    <td>
                                        <ul class="pm-audit__changes">
                                            @foreach(($log->changes ?? []) as $field => $change)
                                                @php
                                                    $fmt = fn ($v) => $v === null || $v === '' ? 'blank' : (in_array($field, \App\Models\BudgetAuditLog::MONEY_FIELDS, true) ? R::peso($v) : $v);
                                                    $fieldLabel = \App\Models\BudgetAuditLog::FIELD_LABELS[$field] ?? $field;
                                                @endphp
                                                <li>
                                                    <span class="pm-audit__field">{{ $fieldLabel }}</span>
                                                    @if($log->action === \App\Models\BudgetAuditLog::UPDATED)
                                                        <del class="tnum">{{ $fmt($change['old'] ?? null) }}</del>
                                                        <x-icon name="arrow-right" /><span class="visually-hidden">changed to</span>
                                                        <ins class="tnum">{{ $fmt($change['new'] ?? null) }}</ins>
                                                    @elseif($log->action === \App\Models\BudgetAuditLog::DELETED)
                                                        <del class="tnum">{{ $fmt($change['old'] ?? null) }}</del>
                                                    @else
                                                        <span class="tnum">{{ $fmt($change['new'] ?? null) }}</span>
                                                    @endif
                                                </li>
                                            @endforeach
                                        </ul>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </details>
        @endif

        @if($canUpdate)
            <div class="pm-budget-forms">
                <form method="POST" action="{{ route('paps.budget-allocations.store', $pap) }}" class="pm-form" aria-labelledby="pm-line-form-title">
                    @csrf
                    <h3 id="pm-line-form-title">Add budget line</h3>

                    @if($errors->allocation->any())
                        <div class="pm-alert pm-alert--error" role="alert">
                            <ul>@foreach($errors->allocation->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
                        </div>
                    @endif

                    <div class="pm-form__grid">
                        <div class="field pm-field">
                            <label for="al-fund">Fund source</label>
                            <select id="al-fund" name="fund_source_id" required data-searchable>
                                @foreach($fundSources as $fund)
                                    <option value="{{ $fund->id }}" @selected((string) old('fund_source_id', $pap->fund_source_id) === (string) $fund->id)>{{ $fund->code ? $fund->code . ' - ' : '' }}{{ $fund->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="field pm-field">
                            <label for="al-class">Expense class</label>
                            <select id="al-class" name="expense_class">
                                <option value="">Not specified</option>
                                @foreach($expenseClasses as $code => $label)
                                    <option value="{{ $code }}" @selected(old('expense_class') === $code)>{{ $code }} - {{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="field pm-field">
                            <label for="al-object">Object code (UACS)</label>
                            <input id="al-object" name="object_code" class="pm-mono" maxlength="50" value="{{ old('object_code') }}" placeholder="5-02-02-010">
                        </div>
                        <div class="field pm-field pm-field--wide">
                            <label for="al-particulars">Particulars</label>
                            <input id="al-particulars" name="particulars" maxlength="255" required value="{{ old('particulars') }}" placeholder="Training expenses">
                        </div>
                        <div class="field pm-field">
                            <label for="al-amount">Allotment (₱)</label>
                            <input id="al-amount" name="allocated_amount" class="tnum" type="number" step="0.01" min="0.01" inputmode="decimal" required value="{{ old('allocated_amount') }}" placeholder="250000.00">
                        </div>
                    </div>
                    <div class="pm-form-actions">
                        <button type="submit" class="btn btn--primary">Add budget line</button>
                    </div>
                </form>

                <form method="POST" action="{{ route('paps.budget-transactions.store', $pap) }}" class="pm-form" aria-labelledby="pm-tx-form-title">
                    @csrf
                    <h3 id="pm-tx-form-title">Record obligation or disbursement</h3>

                    @if($pap->budgetAllocations->isEmpty())
                        <p class="pm-note">Add a budget line first. Obligations and disbursements are recorded against a line.</p>
                    @else
                        @if($errors->transaction->any())
                            <div class="pm-alert pm-alert--error" role="alert">
                                <ul>@foreach($errors->transaction->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
                            </div>
                        @endif

                        <div class="pm-form__grid">
                            <div class="field pm-field pm-field--wide">
                                <label for="tx-line">Budget line</label>
                                <select id="tx-line" name="budget_allocation_id" required data-searchable>
                                    @foreach($pap->budgetAllocations as $line)
                                        <option value="{{ $line->id }}" @selected((string) old('budget_allocation_id') === (string) $line->id)>
                                            {{ $line->label() }} · balance {{ R::peso($line->unobligatedBalance()) }}
                                        </option>
                                    @endforeach
                                </select>
                            </div>
                            <fieldset class="field pm-field pm-radio-group">
                                <legend>Type</legend>
                                @foreach($transactionTypes as $txType)
                                    <label>
                                        <input type="radio" name="type" value="{{ $txType }}" required @checked(old('type', 'Obligation') === $txType)>
                                        {{ $txType }}
                                    </label>
                                @endforeach
                            </fieldset>
                            <div class="field pm-field">
                                <label for="tx-date">Date</label>
                                <input id="tx-date" name="transaction_date" type="date" required max="{{ now('Asia/Manila')->format('Y-m-d') }}" value="{{ old('transaction_date', now('Asia/Manila')->format('Y-m-d')) }}">
                            </div>
                            <div class="field pm-field">
                                <label for="tx-ref">Reference no.</label>
                                <input id="tx-ref" name="reference_no" class="pm-mono" maxlength="60" required value="{{ old('reference_no') }}" placeholder="ORS-2026-11-0123" aria-describedby="tx-ref-help">
                                <p class="field-help pm-help" id="tx-ref-help">ORS/BURS no. for obligations; DV or check no. for disbursements.</p>
                            </div>
                            <div class="field pm-field">
                                <label for="tx-amount">Amount (₱)</label>
                                <input id="tx-amount" name="amount" class="tnum" type="number" step="0.01" min="0.01" inputmode="decimal" required value="{{ old('amount') }}">
                            </div>
                            <div class="field pm-field pm-field--wide">
                                <label for="tx-particulars">Particulars (optional)</label>
                                <input id="tx-particulars" name="particulars" maxlength="255" value="{{ old('particulars') }}" placeholder="Meals and venue, Tax Caravan Marawi">
                            </div>
                        </div>
                        <div class="pm-form-actions">
                            <button type="submit" class="btn btn--primary">Record entry</button>
                        </div>
                    @endif
                </form>
            </div>
        @endif
    </section>
    </x-tabs.panel>

    {{-- TASKS --}}
    <x-tabs.panel name="tasks" title="Tasks">
    <section class="pm-card" aria-labelledby="pm-tasks-title">
        <header class="pm-card__head">
            <div>
                <h3 id="pm-tasks-title">Tasks ({{ $pap->tasks->count() }})</h3>
                <p>All tasks under this PAP, including tasks not linked to an activity.</p>
            </div>
            <div class="btn-row">
                @if($pap->tasks->isNotEmpty())
                    <a href="{{ route('tasks.index', ['pap' => $pap->id]) }}" class="btn btn--ghost btn--sm">View in task list</a>
                @endif
                @if($createTaskUrl)
                    <a href="{{ $createTaskUrl }}" class="btn btn--secondary btn--sm">
                        <x-icon concept="add" /> New task
                    </a>
                @endif
            </div>
        </header>

        @if($pap->tasks->isNotEmpty())
            <form method="GET" action="{{ route('paps.show', $pap) }}#tab-tasks" class="x-tab-filter" role="search" aria-label="Filter this PAP's tasks" data-print-hide>
                <input type="hidden" name="tab" value="tasks">
                <div class="field">
                    <label for="pap_task_status">Show</label>
                    <select id="pap_task_status" name="task_status" data-native>
                        <option value="" @selected($taskFilters['status'] === '')>All tasks</option>
                        <option value="open" @selected($taskFilters['status'] === 'open')>Open</option>
                        <option value="overdue" @selected($taskFilters['status'] === 'overdue')>Overdue</option>
                        <option value="completed" @selected($taskFilters['status'] === 'completed')>Completed</option>
                    </select>
                </div>
                <div class="field">
                    <label for="pap_task_q">Search</label>
                    <input type="search" id="pap_task_q" name="task_q" value="{{ $taskFilters['q'] }}" maxlength="100" placeholder="Title, number or assignee">
                </div>
                <button type="submit" class="btn btn--secondary"><x-icon concept="filter" /> Apply</button>
                @if($taskFiltered)
                    <a href="{{ route('paps.show', ['pap' => $pap, 'tab' => 'tasks']) }}#tab-tasks" class="btn btn--ghost">Reset</a>
                @endif
            </form>
            @if($taskFiltered)
                <p class="pm-note" role="status">Showing {{ $filteredTasks->count() }} of {{ $pap->tasks->count() }} {{ \Illuminate\Support\Str::plural('task', $pap->tasks->count()) }}.</p>
            @endif
        @endif

        <div class="table-wrap pm-table-wrap" tabindex="0" role="region" aria-labelledby="pm-tasks-title">
            <table class="table pm-table" data-client-page="10" data-client-page-label="tasks">
                <thead>
                    <tr>
                        <th scope="col">Control no.</th>
                        <th scope="col">Task</th>
                        <th scope="col">Assignee</th>
                        <th scope="col">Due</th>
                        <th scope="col">Status</th>
                        <th scope="col" class="pm-col-progress">Review steps</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($filteredTasks as $task)
                        @php
                            $items = ($task->reviews ?? collect())->concat($task->routings ?? collect());
                            $doneItems = $items->filter(fn ($i) => in_array($i->status, ['Completed', 'Not Applicable'], true))->count();
                            $isLate = $task->due_date && $task->due_date->lt(today())
                                && in_array($task->status?->name, \App\Services\WorkflowProgressService::ACTIVE_STATUSES, true);
                            $taskUrl = in_array((int) $task->id, $openableTaskIds, true)
                                ? route('tasks.show', ['task' => $task, 'from' => 'pap:' . $pap->id])
                                : null;
                        @endphp
                        <tr>
                            {{-- Link only tasks this user may open; others show the control number as text. --}}
                            <td class="pm-mono nowrap"><x-control-no :value="R::controlNo($task)" :href="$taskUrl" label="task control no." /></td>
                            <td>
                                @if($taskUrl)
                                    <a href="{{ $taskUrl }}">{{ $task->title }}</a>
                                @else
                                    {{ $task->title }}
                                @endif
                                <span class="pm-sub">
                                    @if($task->activity && $canViewActivities)
                                        <a href="{{ route('activities.show', $task->activity) }}">{{ $task->activity->title }}</a>
                                    @else
                                        {{ $task->activity?->title ?? 'No activity' }}
                                    @endif
                                    @if($task->priority && $task->priority !== 'Normal') · <x-priority :value="$task->priority" />@endif
                                </span>
                            </td>
                            <td>{!! $task->assignee ? e($task->assignee->name) : '<span class="nil">Unassigned</span>' !!}</td>
                            <td class="tnum nowrap {{ $isLate ? 'pm-late' : '' }}">
                                {{ $task->due_date?->display() ?? '—' }}
                                @if($isLate)<span class="pm-sub pm-late">Past due</span>@endif
                            </td>
                            <td><x-status :status="$task->status?->name" /></td>
                            <td class="pm-col-progress">
                                @include('reports.partials.bar', ['value' => $items->count() ? round($doneItems / $items->count() * 100, 1) : null, 'label' => 'Review steps done for ' . $task->title])
                                <span class="pm-sub tnum">{{ $doneItems }} of {{ $items->count() }}</span>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6">
                                @if($taskFiltered)
                                    <x-empty compact icon="filter"
                                             title="No tasks match these filters"
                                             :action="['label' => 'Show all tasks', 'href' => route('paps.show', ['pap' => $pap, 'tab' => 'tasks']) . '#tab-tasks']" />
                                @else
                                    <x-empty compact icon="tasks"
                                             title="No tasks under this PAP yet"
                                             body="Create a task to assign work and start its review workflow."
                                             :action="$createTaskUrl ? ['label' => 'New task', 'href' => $createTaskUrl] : null" />
                                @endif
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
    </x-tabs.panel>

    {{-- LINKED DOCUMENTS --}}
    @if($canSeeDocuments)
    <x-tabs.panel name="documents" title="Linked documents">
        @include('paps.partials.linked-documents', [
            'documents' => $linkedDocuments,
            'description' => 'Documents linked to this PAP or to one of its tasks.',
            'openableTaskIds' => $openableTaskIds,
            'from' => 'pap:' . $pap->id,
            'linkPap' => $canLinkDocuments ? $pap : null,
            'unlinkableIds' => $unlinkableDocumentIds,
            'level' => 3,
        ])
    </x-tabs.panel>
    @endif

    {{-- HISTORY --}}
    <x-tabs.panel name="history" title="History">
        <x-panel id="pap-history" title="History" description="What happened to this PAP, newest first: the record, its activities and tasks, and budget changes." :level="3">
            @if($history->isEmpty())
                <x-empty compact icon="history" title="No history yet" />
            @else
                <div class="table-wrap pm-table-wrap" tabindex="0" role="region" aria-label="PAP history">
                    <table class="table table--compact pm-table" data-client-page="10" data-client-page-label="history entries">
                        <thead>
                            <tr>
                                <th scope="col">When</th>
                                <th scope="col">What happened</th>
                                <th scope="col">By</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($history as $entry)
                                <tr>
                                    <td class="tnum nowrap"><time datetime="{{ $entry['at']->toIso8601String() }}">{{ $entry['at']->copy()->setTimezone('Asia/Manila')->displayTime() }}</time></td>
                                    <td>
                                        {{ $entry['action'] }}
                                        @if($entry['detail'])<span class="pm-sub">{{ $entry['detail'] }}</span>@endif
                                    </td>
                                    <td>{!! $entry['who'] ? e($entry['who']) : '<span class="nil">Not recorded</span>' !!}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <p class="pm-note">The full budget change log, with old and new values, is in the Budget tab.</p>
            @endif
        </x-panel>
    </x-tabs.panel>

    </x-tabs>
</div>

<script>
    document.querySelectorAll('[data-pm-toggle]').forEach(function (button) {
        button.addEventListener('click', function () {
            const panel = document.getElementById(button.dataset.pmToggle);
            if (!panel) return;
            const opening = panel.hidden;
            panel.hidden = !opening;
            document.querySelectorAll('[aria-controls="' + panel.id + '"]').forEach(function (b) {
                b.setAttribute('aria-expanded', String(opening));
            });
            if (opening) {
                // Land on the question/heading, never on the destructive button,
                // so a repeated Enter/Space cannot confirm a delete by accident.
                // Tab then reaches the safe control (Keep / Close / Cancel) first.
                const focusTarget = panel.querySelector('[tabindex="-1"]') || panel.querySelector('[data-pm-toggle]');
                if (focusTarget) focusTarget.focus();
            } else {
                // Closing an edit row also closes its delete confirmation.
                panel.querySelectorAll('.pm-confirm').forEach(function (inner) {
                    inner.hidden = true;
                    document.querySelectorAll('[aria-controls="' + inner.id + '"]').forEach(function (b) {
                        b.setAttribute('aria-expanded', 'false');
                    });
                });
                const opener = document.querySelector('[aria-controls="' + panel.id + '"]');
                if (opener) opener.focus();
            }
        });
    });

    // Escape closes the innermost open panel (delete confirmation, then edit row).
    document.addEventListener('keydown', function (event) {
        if (event.key !== 'Escape' || !event.target.closest) return;
        const panel = event.target.closest('.pm-confirm:not([hidden]), .pm-edit-row:not([hidden])');
        if (!panel) return;
        const closer = panel.querySelector('[data-pm-toggle="' + panel.id + '"]');
        if (closer) closer.click();
    });

    // A failed save reopens its row (server-rendered); bring it into view.
    const openRow = document.querySelector('.pm-edit-row:not([hidden])');
    if (openRow) {
        const heading = openRow.querySelector('[tabindex="-1"]');
        if (heading) heading.focus();
    }
</script>
@endsection
