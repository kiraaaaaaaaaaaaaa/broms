@extends('layouts.app')

@section('title', 'Workflow templates')
@section('page-title', 'Workflow templates')
{{-- Field errors are shown next to their fields (dialogs and stage forms). --}}
@section('flash_summary', 'off')

@push('styles')
<link rel="stylesheet" href="{{ asset('css/admin-ui.css') }}?v={{ @filemtime(public_path('css/admin-ui.css')) }}">
<link rel="stylesheet" href="{{ asset('css/task-flow.css') }}?v={{ @filemtime(public_path('css/task-flow.css')) }}">
@endpush

@php
    $status = in_array(request('status'), ['active', 'inactive'], true) ? request('status') : null;
    $processFilter = in_array(request('process_type'), \App\Http\Controllers\WorkflowTemplateController::PROCESS_TYPES, true) ? request('process_type') : null;
    $filtered = filled(request('search')) || $status || $processFilter;
    // Every workflow-template write route sits behind organization-management.update.
    $canManage = auth()->user()->can('organization-management.update');
    $indexUrl = route('workflow-templates.index');

    $heading = match ($status) {
        'active' => 'Active workflow templates',
        'inactive' => 'Inactive workflow templates',
        default => 'All workflow templates',
    };

    $processLabels = ['pap' => 'PAP', 'activity' => 'Activity', 'task' => 'Task', 'budget' => 'Budget'];
    $actionLabels = ['review' => 'Review', 'approval' => 'Approval'];
    $ruleLabels = ['all' => 'All reviewers must act', 'any' => 'Any one reviewer completes it'];

    // Reviewer kinds, in the order shown in the picker.
    $reviewerGroups = [
        'user' => ['label' => 'People', 'kind' => 'Person', 'items' => $users->pluck('name', 'id')],
        'role' => ['label' => 'Roles', 'kind' => 'Role', 'items' => $roles->pluck('name', 'id')],
        'position' => ['label' => 'Positions', 'kind' => 'Position', 'items' => $positions->pluck('title', 'id')],
        'office' => ['label' => 'Sectors', 'kind' => 'Sector', 'items' => $offices->pluck('name', 'id')],
        'division' => ['label' => 'Divisions', 'kind' => 'Division', 'items' => $divisions->pluck('name', 'id')],
        'organizational_unit' => ['label' => 'Sections', 'kind' => 'Section', 'items' => $organizationalUnits->pluck('name', 'id')],
    ];

    // Which template's stages are open: ?template={id}, or the one whose
    // stage form was just submitted with an error.
    $openTemplate = (int) request('template');
    $submitted = (string) old('_dialog');
    if (preg_match('/^(?:add-stage|add-reviewer|add-person)-(\d+)/', $submitted, $m)) {
        $openTemplate = (int) $m[1];
    } elseif ($submitted === 'edit-stage') {
        $openTemplate = (int) old('workflow_template_id');
    }

    // Building a workflow for a task type (Task types shortcut, or the task
    // form's "Create a custom workflow"): the Add dialog opens ready for a
    // Task workflow named after the type.
    $buildType = $building['type'] ?? null;
    $openAddForBuilding = $building && $canManage && ! request('template') && $submitted === '';
    $buildingFields = $building ? array_filter([
        'for_type' => $buildType?->id,
        'link' => $building['link'] ? 1 : null,
        'return' => $building['return'] ? 'task' : null,
    ]) : [];
    $builtTemplate = $building && request('template')
        ? $templates->getCollection()->firstWhere('id', (int) request('template'))
        : null;

    $editingTemplate = $submitted === 'edit-workflow' && old('workflow_template_id');
    $editTemplateAction = $editingTemplate
        ? route('workflow-templates.update', old('workflow_template_id'))
        : ($templates->first() ? route('workflow-templates.update', $templates->first()) : null);

    $firstStep = $templates->getCollection()->flatMap(fn ($t) => $t->steps)->first();
    $editingStep = $submitted === 'edit-stage' && old('workflow_template_id') && old('workflow_step_id');
    $editStepAction = $editingStep
        ? route('workflow-templates.steps.update', [old('workflow_template_id'), old('workflow_step_id')])
        : ($firstStep ? route('workflow-templates.steps.update', [$firstStep->workflow_template_id, $firstStep->id]) : null);
@endphp

@section('content')
<div class="admin-page">

    <x-page-header :title="$heading">
        <x-slot:meta>
            @include('organizational-management.partials.status-meta', [
                'url' => $indexUrl,
                'noun' => 'template',
                'counts' => $counts,
            ])
        </x-slot:meta>
        @if($canManage)
            <x-slot:actions>
                <button type="button" class="btn btn--primary" data-modal-open="add-workflow">
                    <x-icon concept="add" /> Add workflow template
                </button>
            </x-slot:actions>
        @endif
    </x-page-header>

    @if($building)
        <x-panel variant="action" class="wf-builder-banner"
                 :title="$buildType ? 'Workflow for ' . $buildType->title : 'New workflow for a task'"
                 :description="$building['link'] ? 'The workflow you add now is linked to this task type.' : 'You opened this from the task form.'">
            <ol>
                <li>Add the workflow template (process <strong>Task</strong>).</li>
                <li>Add its stages and a reviewer for each stage.</li>
                <li>Activate it.</li>
            </ol>
            @if($building['return'])
                <p class="field-help">Then go back to your task form tab and press <strong>Refresh the list</strong> to choose it.</p>
                @if($builtTemplate && $builtTemplate->is_active && $builtTemplate->process_type === 'task' && $builtTemplate->steps_count > 0)
                    <a href="{{ route('tasks.create', array_filter(['task_type_id' => $buildType?->id, 'workflow_template_id' => $builtTemplate->id])) }}" class="btn btn--primary btn--sm">
                        <x-icon concept="add" /> Start a new task with {{ $builtTemplate->name }}
                    </a>
                @endif
            @elseif($buildType && ($canViewTaskTypes ?? false))
                <a href="{{ route('task-types.index', ['search' => $buildType->title]) }}" class="btn btn--secondary btn--sm"><x-icon concept="back" /> Back to task types</a>
            @endif
        </x-panel>
    @endif

    <x-filter-bar :action="$indexUrl" label="Filter workflow templates" id="wf-filter"
                  search="Name or description" :filtered="$filtered">
        <div class="field">
            <label for="wf-filter-process">Process</label>
            <select id="wf-filter-process" name="process_type">
                <option value="">All processes</option>
                @foreach($processLabels as $processValue => $processLabel)
                    <option value="{{ $processValue }}" @selected($processFilter === $processValue)>{{ $processLabel }}</option>
                @endforeach
            </select>
        </div>
        <div class="field">
            <label for="wf-filter-status">Status</label>
            <select id="wf-filter-status" name="status">
                <option value="">All statuses</option>
                <option value="active" @selected($status === 'active')>Active</option>
                <option value="inactive" @selected($status === 'inactive')>Inactive</option>
            </select>
        </div>
    </x-filter-bar>

    @if($templates->isEmpty())
        <x-empty icon="workflow-templates"
                 :title="$filtered ? 'No workflow templates match these filters' : 'No workflow templates yet'"
                 :body="$filtered ? 'Change the search or filters, or reset them.' : 'A workflow template lists the review stages a task goes through and who reviews each one.'"
                 :action="$filtered ? ['label' => 'Reset filters', 'href' => route('workflow-templates.index', request()->only('per_page'))] : null" />
    @else
        <div class="wf-list">
            @foreach($templates as $template)
                @php
                    $editable = $canManage && !$template->is_active;
                    $stepIds = $template->steps->pluck('id')->all();
                    $missingReviewers = $template->steps->filter(fn ($s) => $s->assignees->isEmpty())->count();
                @endphp
                <x-panel :id="'template-' . $template->id" :title="$template->name" :description="$template->description">
                    @if($canManage)
                        <x-slot:actions>
                            <div class="btn-row" role="group" aria-label="Actions for {{ $template->name }}">
                            <button type="button" class="btn btn--secondary btn--sm"
                                    data-modal-open="edit-workflow"
                                    data-action="{{ route('workflow-templates.update', $template) }}"
                                    data-record="{{ json_encode([
                                        'workflow_template_id' => $template->id,
                                        'name' => $template->name,
                                        'process_type' => $template->process_type,
                                        'description' => $template->description,
                                        '_label' => $template->name,
                                    ]) }}">
                                <x-icon concept="edit" /> Edit<span class="visually-hidden"> {{ $template->name }}</span>
                            </button>
                            @if($template->is_active)
                                <x-confirm :action="route('workflow-templates.toggle-status', $template)"
                                           label="Deactivate"
                                           icon="deactivate"
                                           tone="secondary"
                                           :confirm-label="'Confirm: deactivate ' . $template->name"
                                           description="Task types that use it cannot start new reviews until it is active again. Stages become editable." />
                            @else
                                <form method="POST" action="{{ route('workflow-templates.toggle-status', $template) }}" class="inline-form"
                                      data-confirm
                                      data-confirm-title="Activate {{ $template->name }}?"
                                      data-confirm-text="Task types that use it can start reviews with it. Its stages are locked while it is active."
                                      data-confirm-tone="question"
                                      data-confirm-button="Activate">
                                    @csrf
                                    <button type="submit" class="btn btn--secondary btn--sm">
                                        <x-icon concept="activate" /> Activate<span class="visually-hidden"> {{ $template->name }}</span>
                                    </button>
                                </form>
                                <x-confirm :action="route('workflow-templates.destroy', $template)"
                                           method="DELETE"
                                           label="Delete"
                                           icon="delete"
                                           :confirm-label="'Confirm: delete ' . $template->name"
                                           description="The template, its stages and reviewers are removed. This cannot be undone." />
                            @endif
                            </div>
                        </x-slot:actions>
                    @endif

                    <ul class="page-meta">
                        <li><x-status kind="state" :status="(bool) $template->is_active" /></li>
                        <li>Process: <strong>{{ $processLabels[$template->process_type] ?? ucfirst((string) $template->process_type) }}</strong></li>
                        <li>Version <strong>{{ $template->version }}</strong></li>
                        <li><strong>{{ $template->steps_count }}</strong> {{ \Illuminate\Support\Str::plural('stage', $template->steps_count) }}</li>
                        <li>Created by {{ $template->creator?->name ?? 'the system' }}</li>
                        <li class="wf-used-by">
                            Used by task types:
                            @forelse($template->taskTypes as $usedBy)
                                @if($canViewTaskTypes ?? false)
                                    <a href="{{ route('task-types.index', ['search' => $usedBy->title]) }}" class="tag">{{ $usedBy->title }}@unless($usedBy->is_active) (inactive)@endunless</a>
                                @else
                                    <span class="tag">{{ $usedBy->title }}@unless($usedBy->is_active) (inactive)@endunless</span>
                                @endif
                            @empty
                                <strong>none</strong>
                            @endforelse
                        </li>
                    </ul>

                    <details class="wf-stages" @if($openTemplate === $template->id) open @endif>
                        <summary>
                            <x-icon concept="expand" /> Stages and reviewers
                            <span class="count-badge">{{ $template->steps_count }}</span>
                            @if($missingReviewers > 0)
                                <span class="count-badge count-badge--warning">{{ $missingReviewers }} without a reviewer</span>
                            @endif
                        </summary>

                        <div class="wf-stages__body">
                            @if($canManage && $template->is_active)
                                <p class="wf-locked"><x-icon concept="lock" /> Stages are locked while the template is active. Deactivate it to change them.</p>
                            @endif

                            @if($template->steps->isEmpty())
                                <x-empty compact icon="stage" title="No stages yet"
                                         :body="$editable ? 'Add the first stage below, then assign its reviewers.' : 'Stages define who reviews a task and in what order.'" />
                            @else
                                <ol class="wf-stage-list">
                                    @foreach($template->steps as $step)
                                        @php
                                            $swap = function (int $from, int $to) use ($stepIds) {
                                                $ids = $stepIds;
                                                [$ids[$from], $ids[$to]] = [$ids[$to], $ids[$from]];
                                                return $ids;
                                            };
                                            $i = $loop->index;
                                        @endphp
                                        <li class="wf-stage" id="stage-{{ $step->id }}">
                                            <div class="wf-stage__head">
                                                <div class="wf-stage__title">
                                                    <span class="wf-stage__order" aria-hidden="true">{{ $step->step_order }}</span>
                                                    <div>
                                                        <h4 class="wf-stage__name"><span class="visually-hidden">Stage {{ $step->step_order }}: </span>{{ $step->step_name }}</h4>
                                                        <div class="tag-list wf-stage__rules">
                                                            <span class="tag">{{ $actionLabels[$step->action_type] ?? ucfirst((string) $step->action_type) }}</span>
                                                            <span class="tag">{{ $ruleLabels[$step->completion_rule] ?? $step->completion_rule }}</span>
                                                            <span class="tag">{{ $step->due_days ? 'Due in ' . $step->due_days . ' ' . \Illuminate\Support\Str::plural('day', $step->due_days) : 'No due days' }}</span>
                                                        </div>
                                                        <ul class="page-meta wf-stage__rules">
                                                            <li>Return {{ $step->allow_return ? 'allowed' : 'not allowed' }}</li>
                                                            <li>Reject {{ $step->allow_reject ? 'allowed' : 'not allowed' }}</li>
                                                            <li>Not applicable {{ $step->allow_not_applicable ? 'allowed' : 'not allowed' }}</li>
                                                        </ul>
                                                    </div>
                                                </div>

                                                @if($editable)
                                                    <div class="btn-row" role="group" aria-label="Actions for stage {{ $step->step_name }}">
                                                        @unless($loop->first)
                                                            <form method="POST" action="{{ route('workflow-templates.steps.reorder', $template) }}" class="inline-form">
                                                                @csrf
                                                                @method('PUT')
                                                                @foreach($swap($i, $i - 1) as $id)
                                                                    <input type="hidden" name="steps[]" value="{{ $id }}">
                                                                @endforeach
                                                                <button type="submit" class="btn btn--ghost btn--sm btn--icon" aria-label="Move {{ $step->step_name }} up"><x-icon concept="up" /></button>
                                                            </form>
                                                        @endunless
                                                        @unless($loop->last)
                                                            <form method="POST" action="{{ route('workflow-templates.steps.reorder', $template) }}" class="inline-form">
                                                                @csrf
                                                                @method('PUT')
                                                                @foreach($swap($i, $i + 1) as $id)
                                                                    <input type="hidden" name="steps[]" value="{{ $id }}">
                                                                @endforeach
                                                                <button type="submit" class="btn btn--ghost btn--sm btn--icon" aria-label="Move {{ $step->step_name }} down"><x-icon concept="down" /></button>
                                                            </form>
                                                        @endunless
                                                        <button type="button" class="btn btn--secondary btn--sm"
                                                                data-modal-open="edit-stage"
                                                                data-action="{{ route('workflow-templates.steps.update', [$template, $step]) }}"
                                                                data-record="{{ json_encode([
                                                                    'workflow_template_id' => $template->id,
                                                                    'workflow_step_id' => $step->id,
                                                                    'step_name' => $step->step_name,
                                                                    'action_type' => $step->action_type,
                                                                    'completion_rule' => $step->completion_rule,
                                                                    'due_days' => $step->due_days,
                                                                    'allow_return' => (bool) $step->allow_return,
                                                                    'allow_reject' => (bool) $step->allow_reject,
                                                                    'allow_not_applicable' => (bool) $step->allow_not_applicable,
                                                                    '_label' => $step->step_name,
                                                                ]) }}">
                                                            <x-icon concept="edit" /> Edit<span class="visually-hidden"> stage {{ $step->step_name }}</span>
                                                        </button>
                                                        <x-confirm :action="route('workflow-templates.steps.destroy', [$template, $step])"
                                                                   method="DELETE"
                                                                   label="Delete"
                                                                   icon="delete"
                                                                   :confirm-label="'Confirm: delete stage ' . $step->step_name"
                                                                   description="The stage and its reviewers are removed and the later stages move up." />
                                                    </div>
                                                @endif
                                            </div>

                                            <div class="wf-reviewers">
                                                <h5 class="wf-reviewers__title">Reviewers</h5>
                                                @if($step->assignees->isEmpty())
                                                    <p class="field-help"><x-icon concept="warning" /> No reviewer yet. The template cannot be activated until every stage has one.</p>
                                                @else
                                                    <ul class="wf-reviewer-list">
                                                        @foreach($step->assignees as $assignee)
                                                            @php
                                                                $group = $reviewerGroups[$assignee->assignment_type] ?? null;
                                                                $reviewerName = $group['items'][$assignee->assignment_id] ?? null;
                                                            @endphp
                                                            <li>
                                                                <span>
                                                                    @if($reviewerName)
                                                                        {{ $reviewerName }}
                                                                    @else
                                                                        <span class="nil">Inactive or removed record</span>
                                                                    @endif
                                                                    <span class="tag">{{ $group['kind'] ?? ucwords(str_replace('_', ' ', $assignee->assignment_type)) }}</span>
                                                                </span>
                                                                @if($editable)
                                                                    <div class="btn-row" role="group" aria-label="Actions for reviewer {{ $reviewerName ?? 'inactive or removed record' }}">
                                                                        <x-confirm :action="route('workflow-templates.assignees.destroy', [$template, $step, $assignee])"
                                                                                   method="DELETE"
                                                                                   label="Remove"
                                                                                   icon="delete"
                                                                                   :confirm-label="'Confirm: remove ' . ($reviewerName ?? 'reviewer')"
                                                                                   :description="'They will no longer review ' . $step->step_name . '.'" />
                                                                    </div>
                                                                @endif
                                                            </li>
                                                        @endforeach
                                                    </ul>
                                                @endif

                                                @if($editable)
                                                    @php
                                                        // A person is found by typing (live search, lookup.users);
                                                        // roles, positions, sectors, divisions and sections are picked from a list.
                                                        $personDialog = 'add-person-' . $template->id . '-' . $step->id;
                                                        $personError = old('_dialog') === $personDialog
                                                            ? ($errors->first('assignment_id') ?: $errors->first('assignment_type'))
                                                            : null;
                                                        // The person picked before a failed save stays picked.
                                                        $oldPersonId = old('_dialog') === $personDialog && is_scalar(old('assignment_id')) ? (string) old('assignment_id') : '';
                                                        $oldPersonName = $oldPersonId !== '' ? ($reviewerGroups['user']['items'][$oldPersonId] ?? null) : null;
                                                        $reviewerDialog = 'add-reviewer-' . $template->id . '-' . $step->id;
                                                        $reviewerError = old('_dialog') === $reviewerDialog
                                                            ? ($errors->first('assignment_type') ?: $errors->first('assignment_id'))
                                                            : null;
                                                    @endphp
                                                    <form method="POST" action="{{ route('workflow-templates.assignees.store', [$template, $step]) }}" class="wf-reviewer-form">
                                                        @csrf
                                                        <input type="hidden" name="_dialog" value="{{ $personDialog }}">
                                                        <input type="hidden" name="assignment_type" value="user">
                                                        <div class="field">
                                                            <label for="reviewer-person-{{ $step->id }}">Add a person to {{ $step->step_name }}</label>
                                                            <select id="reviewer-person-{{ $step->id }}" name="assignment_id" required
                                                                    data-remote="{{ route('lookup.users') }}"
                                                                    aria-describedby="reviewer-person-{{ $step->id }}-help{{ $personError ? ' reviewer-person-' . $step->id . '-error' : '' }}"
                                                                    @if($personError) aria-invalid="true" @endif>
                                                                <option value="">Type a name or employee no.</option>
                                                                @if($oldPersonName)
                                                                    <option value="{{ $oldPersonId }}" selected>{{ $oldPersonName }}</option>
                                                                @endif
                                                            </select>
                                                            <p class="field-help" id="reviewer-person-{{ $step->id }}-help">Type part of the name, then pick the person.</p>
                                                            <noscript>
                                                                <p class="field-help">Searching for people needs scripts turned on in your browser. You can still add a role, position, sector, division or section below.</p>
                                                            </noscript>
                                                            @if($personError)
                                                                <p class="field-error" id="reviewer-person-{{ $step->id }}-error"><x-icon concept="error" /> {{ $personError }}</p>
                                                            @endif
                                                        </div>
                                                        <button type="submit" class="btn btn--secondary"><x-icon concept="assign" /> Add person</button>
                                                    </form>
                                                    <form method="POST" action="{{ route('workflow-templates.assignees.store', [$template, $step]) }}" class="wf-reviewer-form">
                                                        @csrf
                                                        <input type="hidden" name="_dialog" value="{{ $reviewerDialog }}">
                                                        <div class="field">
                                                            <label for="reviewer-{{ $step->id }}">Or add a role, position, sector, division or section to {{ $step->step_name }}</label>
                                                            <select id="reviewer-{{ $step->id }}" name="assignee" required data-searchable
                                                                    @if($reviewerError) aria-invalid="true" aria-describedby="reviewer-{{ $step->id }}-error" @endif>
                                                                <option value="">Pick a role, position, sector, division or section</option>
                                                                @foreach($reviewerGroups as $reviewerType => $group)
                                                                    @continue($reviewerType === 'user')
                                                                    @if($group['items']->isNotEmpty())
                                                                        <optgroup label="{{ $group['label'] }}">
                                                                            @foreach($group['items'] as $optionId => $optionName)
                                                                                <option value="{{ $reviewerType }}:{{ $optionId }}">{{ $optionName }}</option>
                                                                            @endforeach
                                                                        </optgroup>
                                                                    @endif
                                                                @endforeach
                                                            </select>
                                                            @if($reviewerError)
                                                                <p class="field-error" id="reviewer-{{ $step->id }}-error"><x-icon concept="error" /> {{ $reviewerError }}</p>
                                                            @endif
                                                        </div>
                                                        <button type="submit" class="btn btn--secondary"><x-icon concept="assign" /> Add reviewer</button>
                                                    </form>
                                                @endif
                                            </div>
                                        </li>
                                    @endforeach
                                </ol>
                            @endif

                            @if($editable)
                                @php $stageDialog = 'add-stage-' . $template->id; @endphp
                                <form method="POST" action="{{ route('workflow-templates.steps.store', $template) }}" class="wf-add-stage" aria-labelledby="{{ $stageDialog }}-title">
                                    @csrf
                                    <input type="hidden" name="_dialog" value="{{ $stageDialog }}">
                                    <h4 class="wf-reviewers__title" id="{{ $stageDialog }}-title">Add a stage to {{ $template->name }}</h4>
                                    <div class="field-grid">
                                        @include('organizational-management.partials.field', ['dialog' => $stageDialog, 'name' => 'step_name', 'label' => 'Stage name', 'required' => true, 'help' => 'For example Division review.', 'attrs' => ['maxlength' => 150, 'autocomplete' => 'off']])
                                        @include('organizational-management.partials.field', ['dialog' => $stageDialog, 'name' => 'action_type', 'label' => 'Action', 'type' => 'select', 'required' => true, 'options' => $actionLabels, 'value' => 'review'])
                                        @include('organizational-management.partials.field', ['dialog' => $stageDialog, 'name' => 'completion_rule', 'label' => 'Completion rule', 'type' => 'select', 'required' => true, 'options' => $ruleLabels, 'value' => 'all'])
                                        @include('organizational-management.partials.field', ['dialog' => $stageDialog, 'name' => 'due_days', 'label' => 'Due days', 'type' => 'number', 'help' => 'Optional. Days the reviewers have.', 'attrs' => ['min' => 1, 'max' => 365]])
                                    </div>
                                    @php $stageOld = old('_dialog') === $stageDialog; @endphp
                                    <fieldset class="dialog-section">
                                        <legend class="visually-hidden">Reviewers may</legend>
                                        <div class="check-inline">
                                            <label><input type="checkbox" name="allow_return" value="1" @checked($stageOld ? old('allow_return') : true)> Allow return</label>
                                            <label><input type="checkbox" name="allow_reject" value="1" @checked($stageOld && old('allow_reject'))> Allow reject</label>
                                            <label><input type="checkbox" name="allow_not_applicable" value="1" @checked($stageOld && old('allow_not_applicable'))> Allow not applicable</label>
                                        </div>
                                    </fieldset>
                                    <button type="submit" class="btn btn--primary"><x-icon concept="add" /> Add stage</button>
                                </form>
                            @endif
                        </div>
                    </details>
                </x-panel>
            @endforeach
        </div>

        <x-pagination :paginator="$templates" label="templates" />
    @endif
</div>

@if($canManage)
    @foreach(['add-workflow' => ['Add workflow template', route('workflow-templates.store'), false], 'edit-workflow' => ['Edit workflow template', $editTemplateAction, true]] as $dialogId => [$dialogTitle, $dialogAction, $isEdit])
        @continue(!$dialogAction)
        <x-modal :id="$dialogId" :title="$dialogTitle"
                 :description="$isEdit ? null : 'New templates start inactive. Add stages and reviewers, then activate it.'"
                 :open="$isEdit ? (bool) $editingTemplate : ($submitted === 'add-workflow' || $openAddForBuilding)">
            <form method="POST" action="{{ $dialogAction }}" id="{{ $dialogId }}-form" class="dialog-form" @if($isEdit) data-record-form @endif>
                @csrf
                @if($isEdit)
                    @method('PUT')
                    <input type="hidden" name="workflow_template_id" value="{{ old('workflow_template_id') }}">
                @endif
                <input type="hidden" name="_dialog" value="{{ $dialogId }}">
                @unless($isEdit)
                    @foreach($buildingFields as $buildingName => $buildingValue)
                        <input type="hidden" name="{{ $buildingName }}" value="{{ $buildingValue }}">
                    @endforeach
                @endunless
                @include('organizational-management.partials.field', ['dialog' => $dialogId, 'name' => 'name', 'label' => 'Name', 'required' => true, 'help' => 'For example Task output review.', 'value' => ! $isEdit && $buildType ? $buildType->title . ' review' : null, 'attrs' => ['maxlength' => 150, 'autocomplete' => 'off']])
                @include('organizational-management.partials.field', ['dialog' => $dialogId, 'name' => 'process_type', 'label' => 'Process', 'type' => 'select', 'required' => true, 'options' => $processLabels, 'empty' => 'Select a process', 'value' => ! $isEdit && $building ? 'task' : null, 'help' => 'Task types can only use Task templates.'])
                @include('organizational-management.partials.field', ['dialog' => $dialogId, 'name' => 'description', 'label' => 'Description', 'type' => 'textarea'])
            </form>
            <x-slot:footer>
                <button type="button" class="btn btn--secondary" data-modal-close>Cancel</button>
                <button type="submit" class="btn btn--primary" form="{{ $dialogId }}-form"><x-icon concept="save" /> {{ $isEdit ? 'Save changes' : 'Save template' }}</button>
            </x-slot:footer>
        </x-modal>
    @endforeach

    @if($editStepAction)
        @php $stepOld = $submitted === 'edit-stage'; @endphp
        <x-modal id="edit-stage" title="Edit stage" :open="(bool) $editingStep">
            <form method="POST" action="{{ $editStepAction }}" id="edit-stage-form" class="dialog-form" data-record-form>
                @csrf
                @method('PUT')
                <input type="hidden" name="_dialog" value="edit-stage">
                <input type="hidden" name="workflow_template_id" value="{{ old('workflow_template_id') }}">
                <input type="hidden" name="workflow_step_id" value="{{ old('workflow_step_id') }}">
                <p class="field-help">Stage: <strong data-record-label>{{ $stepOld ? old('step_name') : '' }}</strong></p>
                @include('organizational-management.partials.field', ['dialog' => 'edit-stage', 'name' => 'step_name', 'label' => 'Stage name', 'required' => true, 'attrs' => ['maxlength' => 150, 'autocomplete' => 'off']])
                <div class="field-grid">
                    @include('organizational-management.partials.field', ['dialog' => 'edit-stage', 'name' => 'action_type', 'label' => 'Action', 'type' => 'select', 'required' => true, 'options' => $actionLabels])
                    @include('organizational-management.partials.field', ['dialog' => 'edit-stage', 'name' => 'completion_rule', 'label' => 'Completion rule', 'type' => 'select', 'required' => true, 'options' => $ruleLabels])
                    @include('organizational-management.partials.field', ['dialog' => 'edit-stage', 'name' => 'due_days', 'label' => 'Due days', 'type' => 'number', 'help' => 'Optional.', 'attrs' => ['min' => 1, 'max' => 365]])
                </div>
                <fieldset class="dialog-section">
                    <legend>Reviewers may</legend>
                    <div class="check-inline">
                        <label><input type="checkbox" name="allow_return" value="1" @checked($stepOld && old('allow_return'))> Return the task</label>
                        <label><input type="checkbox" name="allow_reject" value="1" @checked($stepOld && old('allow_reject'))> Reject the task</label>
                        <label><input type="checkbox" name="allow_not_applicable" value="1" @checked($stepOld && old('allow_not_applicable'))> Mark the stage not applicable</label>
                    </div>
                </fieldset>
            </form>
            <x-slot:footer>
                <button type="button" class="btn btn--secondary" data-modal-close>Cancel</button>
                <button type="submit" class="btn btn--primary" form="edit-stage-form"><x-icon concept="save" /> Save changes</button>
            </x-slot:footer>
        </x-modal>
    @endif

    <x-record-dialog-script />
@endif
@endsection
