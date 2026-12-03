@extends('layouts.app')

@section('title', 'New task')
@section('page-title', 'New task')
@section('page-description', 'Create a general task or a task under a PAP, choose its type, and assign it.')

{{-- Every field shows its own error; the layout flash keeps session messages only. --}}
@section('flash_summary', 'off')

@push('styles')
<link rel="stylesheet" href="{{ asset('css/tasks-ui.css') }}?v={{ @filemtime(public_path('css/tasks-ui.css')) }}">
<link rel="stylesheet" href="{{ asset('css/task-flow.css') }}?v={{ @filemtime(public_path('css/task-flow.css')) }}">
<link href="https://cdn.jsdelivr.net/npm/quill@2.0.3/dist/quill.snow.css" rel="stylesheet">
@endpush

@php
// aria attributes for a field with optional help text and an error.
$describe = function (string $field, ?string $helpId = null) use ($errors) {
$ids = array_filter([$helpId, $errors->has($field) ? $field . '_error' : null]);
$attrs = $ids ? 'aria-describedby="' . e(implode(' ', $ids)) . '"' : '';

return $errors->has($field) ? $attrs . ' aria-invalid="true"' : $attrs;
};

$hasPaps = $paps->isNotEmpty();
$kind = old('kind', $selectedKind);
if (! $hasPaps && $kind === \App\Models\Task::KIND_PAP && ! old('kind')) {
$kind = \App\Models\Task::KIND_GENERAL;
}
$typeId = (string) old('task_type_id', $selectedTaskTypeId ?? '');
$workflowId = (string) old('workflow_template_id', $selectedWorkflowId ?? '');
$typeTitle = $typeId !== '' ? $taskTypes->firstWhere('id', (int) $typeId)?->title : null;
$builderUrl = route('workflow-templates.index', array_filter(['return' => 'task', 'for_type' => $typeId !== '' ? $typeId : null]));
@endphp

@section('content')

<div class="task-form-page tasks-ui">

    <x-page-header title="Create a task" description="Say what kind of task it is, choose its type, assign the people responsible, and set the schedule. The task type sets who reviews it." :breadcrumbs="$breadcrumbs">
        <x-slot:actions>
            <a href="{{ $back['url'] }}" class="btn btn--secondary" title="Back to {{ $back['label'] }}">
                <x-icon concept="back" /> Back to {{ \Illuminate\Support\Str::limit($back['label'], 28) }}
            </a>
        </x-slot:actions>
    </x-page-header>

    @if($errors->has('workflow_template_id'))
    <div class="tasks-form-alert" role="alert" id="workflow_template_id_error">
        <x-icon concept="error" />
        <p>{{ $errors->first('workflow_template_id') }} Choose another task type or workflow, or ask an administrator to fix the workflow.</p>
    </div>
    @endif

    <form action="{{ route('tasks.store') }}" method="POST" class="tasks-form" id="task-create-form">
        @csrf
        @if($from)
        <input type="hidden" name="from" value="{{ $from }}">
        @endif

        {{-- STEP 1: what kind of task --}}
        <x-panel title="What kind of task?" description="A general task is office or admin work. A PAP-based task counts toward a program, activity or project (PAP).">
            <fieldset class="kind-cards" @if($errors->has('kind')) aria-invalid="true" aria-describedby="kind_error" @endif>
                <legend class="visually-hidden">What kind of task?</legend>

                <label class="kind-card">
                    <input type="radio" name="kind" value="general" @checked($kind==='general' )>
                    <span class="kind-card__body">
                        <span class="kind-card__title">
                            <x-icon concept="task" /> General task</span>
                        <span class="kind-card__text">Not linked to a PAP or activity, for example office or admin work.</span>
                    </span>
                </label>

                <label class="kind-card">
                    <input type="radio" name="kind" value="pap" @checked($kind==='pap' ) @disabled(! $hasPaps)>
                    <span class="kind-card__body">
                        <span class="kind-card__title">
                            <x-icon concept="paps" /> PAP-based task</span>
                        <span class="kind-card__text">
                            @if($hasPaps)
                            Work for a PAP. You choose the PAP and, if you like, one of its activities.
                            @else
                            Not available: you cannot see any PAPs yet. Ask your division head to add you to one.
                            @endif
                        </span>
                    </span>
                </label>
            </fieldset>
            @error('kind')
            <p class="field-error" id="kind_error">
                <x-icon concept="error" /> {{ $message }}</p>
            @enderror
        </x-panel>

        {{-- PAP and activity (PAP-based tasks only) --}}
        {{-- Hidden by public/js/task-create.js for a General task (left
             visible without JavaScript; the server ignores it then). --}}
        <div data-kind-section="pap">
            <x-panel title="PAP and activity" description="Only PAPs you can see are listed.">
                <div class="field-grid">
                    <div class="field">
                        <label for="pap_id">PAP<span class="req" aria-hidden="true">*</span></label>
                        <select name="pap_id" id="pap_id" data-searchable {!! $describe('pap_id', 'pap_id_help' ) !!}>
                            <option value="">Select a PAP</option>
                            @foreach($paps as $pap)
                            <option value="{{ $pap->id }}" @selected((string) old('pap_id', $selectedPapId ?? '' )===(string) $pap->id)>
                                {{ $pap->controlNumber() }} · {{ $pap->name }}
                            </option>
                            @endforeach
                        </select>
                        <p class="field-help" id="pap_id_help">Required for a PAP-based task. Type a code or name to find it.</p>
                        @error('pap_id')
                        <p class="field-error" id="pap_id_error">
                            <x-icon concept="error" /> {{ $message }}</p>
                        @enderror
                    </div>

                    <div class="field">
                        <label for="pap_activity_id">Activity</label>
                        <select name="pap_activity_id" id="pap_activity_id" data-searchable {!! $describe('pap_activity_id', 'pap_activity_help' ) !!}>
                            <option value="">No activity (the whole PAP)</option>
                            @foreach($paps as $pap)
                            @foreach($pap->activities as $activity)
                            @if((string) old('pap_id', $selectedPapId ?? '') === (string) $pap->id)
                            <option value="{{ $activity->id }}" @selected((string) old('pap_activity_id', $selectedActivityId ?? '' )===(string) $activity->id)>{{ $activity->title }}</option>
                            @endif
                            @endforeach
                            @endforeach
                        </select>
                        <p class="field-help" id="pap_activity_help">Optional. Choose an activity if this task counts toward its progress.</p>
                        @error('pap_activity_id')
                        <p class="field-error" id="pap_activity_id_error">
                            <x-icon concept="error" /> {{ $message }}</p>
                        @enderror
                    </div>
                </div>
            </x-panel>
        </div>

        {{-- Task type and its review workflow --}}
        <x-panel title="Task type and review" description="The task type is the task's title. Its review workflow sets who checks the work, in order.">
            <div class="field-grid">
                <div class="field">
                    <label for="task_type_id">Task<span class="req" aria-hidden="true">*</span></label>
                    <input name="task_name">
                    
                </div>
                <div class="field">
                    <label for="task_type_id">Type<span class="req" aria-hidden="true">*</span></label>
                    <select name="task_type_id" id="task_type_id" required data-searchable {!! $describe('task_type_id', 'task_type_help' ) !!}>
                        <option value="">Select a task type</option>
                        @foreach($taskTypes as $taskType)
                        <option value="{{ $taskType->id }}" @selected($typeId===(string) $taskType->id)>
                            {{ $taskType->title }}
                        </option>
                        @endforeach
                    </select>
                    <p class="field-help" id="task_type_help">Type to search. Every active task type is listed.</p>
                    @error('task_type_id')
                    <p class="field-error" id="task_type_id_error">
                        <x-icon concept="error" /> {{ $message }}</p>
                    @enderror
                </div>

                <div class="field">
                    <label for="priority">Priority<span class="req" aria-hidden="true">*</span></label>
                    <select name="priority" id="priority" required {!! $describe('priority') !!}>
                        @foreach(['Low', 'Normal', 'High', 'Urgent'] as $priority)
                        <option value="{{ $priority }}" @selected(old('priority', 'Normal' )===$priority)>{{ $priority }}</option>
                        @endforeach
                    </select>
                    @error('priority')
                    <p class="field-error" id="priority_error">
                        <x-icon concept="error" /> {{ $message }}</p>
                    @enderror
                </div>
            </div>

            {{-- Filled by public/js/task-create.js from the embedded data. --}}
            <section class="wf-preview" id="task-workflow-preview" aria-labelledby="task-workflow-preview-title" aria-live="polite" hidden>
                <h3 class="wf-preview__title" id="task-workflow-preview-title">Review workflow</h3>
                <p class="wf-preview__name" data-preview-name></p>
                <ol class="wf-preview__steps" data-preview-steps></ol>
            </section>

            {{-- A task type without a workflow: choose one (or build one). --}}
            <div class="wf-choose" id="task-workflow-choose" data-workflow-choose>
                <p class="wf-choose__intro" data-choose-intro>
                    <x-icon concept="info" />
                    <span>If the task type has no review workflow yet, choose one here.</span>
                </p>

                <div class="field">
                    <label for="workflow_template_id">Review workflow</label>
                    <select name="workflow_template_id" id="workflow_template_id" data-searchable aria-describedby="workflow_template_id_help{{ $errors->has('workflow_template_id') ? ' workflow_template_id_error' : '' }}" @error('workflow_template_id') aria-invalid="true" @enderror>
                        <option value="">Choose an existing workflow</option>
                        @foreach($workflowTemplates as $template)
                        <option value="{{ $template->id }}" @selected($workflowId===(string) $template->id)>{{ $template->name }}</option>
                        @endforeach
                    </select>
                    <p class="field-help" id="workflow_template_id_help">Only used when the task type has no workflow of its own. Type to search.</p>
                </div>

                <div class="wf-choose__actions">
                    @if($canBuildWorkflows)
                    <a href="{{ $builderUrl }}" class="btn btn--secondary btn--sm" target="_blank" rel="noopener" data-builder-link data-builder-base="{{ route('workflow-templates.index', ['return' => 'task']) }}">
                        <x-icon concept="add" /> Create a custom workflow<span class="visually-hidden"> (opens in a new tab)</span>
                    </a>
                    <button type="button" class="btn btn--ghost btn--sm" data-refresh-workflows data-url="{{ route('tasks.workflow-options') }}">
                        <x-icon concept="refresh" /> Refresh the list
                    </button>
                    <p class="field-help wf-choose__hint">The workflow builder opens in a new tab. When your workflow is active, come back here and press <strong>Refresh the list</strong>.</p>
                    @else
                    <p class="field-help wf-choose__hint">Can't find the right workflow? Ask an administrator to create one.</p>
                    @endif
                    <p class="visually-hidden" role="status" data-refresh-status></p>
                </div>

                @if($canTagTaskTypes)
                <label class="check-row" data-save-for-type>
                    <input type="checkbox" name="save_workflow_for_type" value="1" @checked(old('save_workflow_for_type'))>
                    <span>Use this workflow for all future <strong data-type-title>{{ $typeTitle ?? 'tasks of this type' }}</strong> tasks</span>
                </label>
                @endif
            </div>

            <div class="field tasks-form__full">
                <label for="description">Description</label>

                <div id="description-editor" style="min-height: 180px; background: white;"></div>

                <input type="hidden" name="description" id="description" value="{{ old('description') }}">

                @error('description')
                <p class="field-error" id="description_error">
                    <x-icon concept="error" /> {{ $message }}
                </p>
                @enderror
            </div>
        </x-panel>

        <x-panel title="Assignment" description="The people responsible for the task.">
            <div class="field-grid">
                <div class="field">
                    <label for="assigned_users">Assigned personnel<span class="req" aria-hidden="true">*</span></label>
                    {{-- Live search of active accounts (lookup.users); the list holds
                         only the people chosen before a failed save. --}}
                    <select name="assigned_users[]" id="assigned_users" multiple required size="8" data-remote="{{ route('lookup.users') }}" placeholder="Type a name to search" {!! $describe('assigned_users', 'assigned_users_help' ) !!}>
                        @foreach($users as $user)
                        <option value="{{ $user->id }}" @selected(in_array((string) $user->id, array_map('strval', (array) old('assigned_users', [])), true))>{{ $user->name }}</option>
                        @endforeach
                    </select>
                    <p class="field-help" id="assigned_users_help">Everyone who works on this task. Type a name to add a person; you can add more than one.</p>
                    @if($errors->has('assigned_users') || $errors->has('assigned_users.*'))
                    <p class="field-error" id="assigned_users_error">
                        <x-icon concept="error" /> {{ $errors->first('assigned_users') ?: $errors->first('assigned_users.*') }}</p>
                    @endif
                </div>

                <div class="field">
                    <label for="primary_assignee_id">
                        Primary assignee<span class="req" aria-hidden="true">*</span>
                    </label>

                    <select name="primary_assignee_id" id="primary_assignee_id" required {!! $describe('primary_assignee_id', 'primary_assignee_help' ) !!}>
                        <option value="">Select the primary assignee</option>
                    </select>

                    <p class="field-help" id="primary_assignee_help">
                        Must also be one of the assigned personnel. Leads the task and forwards it for review.
                    </p>

                    @error('primary_assignee_id')
                    <p class="field-error" id="primary_assignee_id_error">
                        <x-icon concept="error" /> {{ $message }}
                    </p>
                    @enderror
                </div>
            </div>
        </x-panel>

        <x-panel title="Schedule">
            <div class="field-grid">
                <div class="field">
                    <label for="start_date">Start date</label>
                    <input type="date" name="start_date" id="start_date" value="{{ old('start_date') }}" {!! $describe('start_date') !!}>
                    @error('start_date')
                    <p class="field-error" id="start_date_error">
                        <x-icon concept="error" /> {{ $message }}</p>
                    @enderror
                </div>

                <div class="field">
                    <label for="due_date">Due date</label>
                    <input type="date" name="due_date" id="due_date" value="{{ old('due_date') }}" {!! $describe('due_date', 'due_date_help' ) !!}>
                    <p class="field-help" id="due_date_help">On or after the start date.</p>
                    @error('due_date')
                    <p class="field-error" id="due_date_error">
                        <x-icon concept="error" /> {{ $message }}</p>
                    @enderror
                </div>
            </div>
        </x-panel>

        <div class="form-actions">
            <a href="{{ $back['url'] }}" class="btn btn--secondary">Cancel</a>
            <button type="submit" class="btn btn--primary">
                <x-icon concept="add" /> Create task</button>
        </div>
    </form>
</div>

{{-- Data for public/js/task-create.js (JSON, never HTML). --}}
@php
$formData = [
'activitiesByPap' => (object) $paps->mapWithKeys(fn ($pap) => [
$pap->id => $pap->activities->map(fn ($activity) => ['id' => $activity->id, 'title' => $activity->title])->values(),
])->all(),
'selectedActivityId' => (string) old('pap_activity_id', $selectedActivityId ?? ''),
'typeWorkflowIds' => (object) $typeWorkflowIds,
'typeTitles' => (object) $taskTypes->pluck('title', 'id')->all(),
'workflows' => (object) $workflowPreviews,
];
@endphp
<script type="application/json" id="taskFormData">
    @json($formData)

</script>
<script src="https://cdn.jsdelivr.net/npm/quill@2.0.3/dist/quill.js"></script>

<script>
    document.addEventListener('DOMContentLoaded', function() {

        const editor = new Quill('#description-editor', {
            theme: 'snow'
            , placeholder: 'Expected output, scope or deliverables'
            , modules: {
                toolbar: [
                    [{
                        header: [1, 2, 3, false]
                    }]
                    , ['bold', 'italic', 'underline']
                    , [{
                        list: 'ordered'
                    }, {
                        list: 'bullet'
                    }]
                    , [{
                        indent: '-1'
                    }, {
                        indent: '+1'
                    }]
                    , ['link']
                    , ['clean']
                ]
            }
        });

        const descriptionInput = document.getElementById('description');

        // Restore previously submitted content
        if (descriptionInput.value) {
            editor.clipboard.dangerouslyPasteHTML(descriptionInput.value);
        }

        // Save formatted HTML into the hidden input
        const form = descriptionInput.closest('form');

        form.addEventListener('submit', function() {
            descriptionInput.value = editor.root.innerHTML;
        });

    });

    document.addEventListener('DOMContentLoaded', function () {

    const assignedUsers = document.getElementById('assigned_users');
    const primaryAssignee = document.getElementById('primary_assignee_id');

    function updatePrimaryAssignee() {

        const currentPrimary = primaryAssignee.value;

        // Get all selected personnel
        const selectedUsers = Array.from(assignedUsers.selectedOptions);

        // Clear existing options
        primaryAssignee.innerHTML = '';

        // Default option
        const defaultOption = document.createElement('option');
        defaultOption.value = '';
        defaultOption.textContent = 'Select the primary assignee';
        primaryAssignee.appendChild(defaultOption);

        // Populate from assigned personnel
        selectedUsers.forEach(user => {

            const option = document.createElement('option');

            option.value = user.value;
            option.textContent = user.textContent;

            primaryAssignee.appendChild(option);
        });

        // Keep current primary if still assigned
        const stillAssigned = selectedUsers.some(
            user => user.value === currentPrimary
        );

        if (stillAssigned) {
            primaryAssignee.value = currentPrimary;
        } else if (selectedUsers.length > 0) {
            // Automatically select the first assigned person
            primaryAssignee.value = selectedUsers[0].value;
        } else {
            primaryAssignee.value = '';
        }
    }

    // Update whenever assigned personnel changes
    assignedUsers.addEventListener('change', updatePrimaryAssignee);

    // Initialize on page load
    updatePrimaryAssignee();

});

</script>


@endsection

@push('scripts')
<script src="{{ asset('js/task-create.js') }}?v={{ @filemtime(public_path('js/task-create.js')) }}" defer></script>
@endpush
