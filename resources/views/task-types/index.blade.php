@extends('layouts.app')

@section('title', 'Task types')
@section('page-title', 'Task types')
{{-- Field errors are shown inside the dialog that was submitted. --}}
@section('flash_summary', 'off')

@push('styles')
<link rel="stylesheet" href="{{ asset('css/admin-ui.css') }}?v={{ @filemtime(public_path('css/admin-ui.css')) }}">
<link rel="stylesheet" href="{{ asset('css/task-flow.css') }}?v={{ @filemtime(public_path('css/task-flow.css')) }}">
@endpush

@php
    $status = in_array(request('status'), ['active', 'inactive'], true) ? request('status') : null;
    $filtered = filled(request('search')) || $status;
    // Route permissions (docs/PERMISSIONS.md): add = task-types.create,
    // edit and deactivate = task-types.update.
    $canCreate = auth()->user()->can('task-types.create');
    $canUpdate = auth()->user()->can('task-types.update');
    $canManage = $canCreate || $canUpdate;
    $canWorkflows = auth()->user()->can('workflow-templates.view');
    $heading = match ($status) {
        'active' => 'Active task types',
        'inactive' => 'Inactive task types',
        default => 'All task types',
    };
    $workflowOptions = $workflowTemplates->mapWithKeys(fn ($t) => [$t->id => $t->name . ($t->is_active ? '' : ' (inactive)')])->all();

    $editing = old('_dialog') === 'edit-task-type' && old('task_type_id');
    $editAction = $editing
        ? route('task-types.update', old('task_type_id'))
        : ($taskTypes->first() ? route('task-types.update', $taskTypes->first()) : null);
@endphp

@section('content')
<div class="admin-page">

    <x-page-header :title="$heading">
        <x-slot:meta>
            @include('organizational-management.partials.status-meta', [
                'url' => route('task-types.index'),
                'noun' => 'task type',
                'counts' => $counts,
            ])
        </x-slot:meta>
        @if($canCreate)
            <x-slot:actions>
                <button type="button" class="btn btn--primary" data-modal-open="add-task-type">
                    <x-icon concept="add" /> Add task type
                </button>
            </x-slot:actions>
        @endif
    </x-page-header>

    @if($canManage && $workflowTemplates->isEmpty())
        <x-panel title="No task workflow yet" variant="action"
                 description="A task type can name the review workflow its tasks follow. Create a workflow template with the process type Task to offer one here.">
            @if($canWorkflows)
                <a href="{{ route('workflow-templates.index') }}" class="btn btn--secondary btn--sm"><x-icon concept="workflow-templates" /> Open workflow templates</a>
            @endif
        </x-panel>
    @endif

    <x-filter-bar :action="route('task-types.index')" label="Filter task types" id="tt-filter"
                  search="Title, category or description" :filtered="$filtered">
        <div class="field">
            <label for="tt-filter-status">Status</label>
            <select id="tt-filter-status" name="status">
                <option value="">All statuses</option>
                <option value="active" @selected($status === 'active')>Active</option>
                <option value="inactive" @selected($status === 'inactive')>Inactive</option>
            </select>
        </div>
    </x-filter-bar>

    @if($taskTypes->isEmpty())
        <x-empty icon="task-types"
                 :title="$filtered ? 'No task types match these filters' : 'No task types yet'"
                 :body="$filtered ? 'Change the search or status, or reset the filters.' : ($canCreate ? 'Add a task type so staff can pick a standard title and workflow when they create a task.' : 'Task types will appear here once someone who manages them adds one.')"
                 :action="$filtered ? ['label' => 'Reset filters', 'href' => route('task-types.index', request()->only('per_page'))] : null" />
    @else
        <div class="table-toolbar">
            <x-column-toggle for="task-types" />
        </div>

        <div class="table-wrap">
            <table class="table" data-table-id="task-types" data-col-toggle>
                <caption class="visually-hidden">Task types</caption>
                <thead>
                    <tr>
                        <th scope="col" data-col="title" data-col-required>Task type</th>
                        <th scope="col" data-col="category" data-col-priority="low">Category</th>
                        <th scope="col" data-col="workflow">Workflow</th>
                        <th scope="col" data-col="status">Status</th>
                        @if($canUpdate)
                            <th scope="col" data-col="actions" data-col-label="Actions" data-col-required><span class="visually-hidden">Actions</span></th>
                        @endif
                    </tr>
                </thead>
                <tbody>
                    @foreach($taskTypes as $taskType)
                        <tr>
                            <th scope="row">
                                <span class="cell-title">{{ $taskType->title }}</span>
                                @if($taskType->description)
                                    <span class="cell-sub" title="{{ $taskType->description }}">{{ $taskType->description }}</span>
                                @endif
                            </th>
                            <td>{!! $taskType->category ? '<span class="tag">' . e($taskType->category) . '</span>' : '<span class="nil">—</span>' !!}</td>
                            <td>
                                @if($taskType->workflowTemplate)
                                    @php $preview = $previews[$taskType->workflowTemplate->id] ?? null; @endphp
                                    @if($canWorkflows)
                                        <a href="{{ route('workflow-templates.index', ['search' => $taskType->workflowTemplate->name, 'template' => $taskType->workflowTemplate->id]) }}#template-{{ $taskType->workflowTemplate->id }}">{{ $taskType->workflowTemplate->name }}</a>
                                    @else
                                        {{ $taskType->workflowTemplate->name }}
                                    @endif
                                    @unless($taskType->workflowTemplate->is_active)
                                        <span class="tag">Inactive</span>
                                    @endunless
                                    @if($preview && count($preview['steps']))
                                        <details class="wf-preview-toggle">
                                            <summary>Show the {{ count($preview['steps']) }} {{ \Illuminate\Support\Str::plural('step', count($preview['steps'])) }}<span class="visually-hidden"> of {{ $preview['name'] }}</span></summary>
                                            <ol class="wf-preview__steps wf-preview--compact" aria-label="Review steps of {{ $preview['name'] }}">
                                                @foreach($preview['steps'] as $step)
                                                    <li class="wf-preview__step">
                                                        <span class="wf-preview__step-name">{{ $step['name'] }}</span>
                                                        <span class="wf-preview__step-meta">{{ collect($step['reviewers'])->map(fn ($r) => $r['name'] . ' (' . $r['kind'] . ')')->implode(', ') ?: 'No reviewer set' }}</span>
                                                    </li>
                                                @endforeach
                                            </ol>
                                        </details>
                                    @else
                                        <span class="cell-sub">No stages yet</span>
                                    @endif
                                @else
                                    <span class="nil">No workflow</span>
                                    <span class="cell-sub">People choose one when they create the task.</span>
                                    @if($canUpdate && $canBuildWorkflows)
                                        <a href="{{ route('workflow-templates.index', ['for_type' => $taskType->id, 'link' => 1]) }}" class="btn btn--secondary btn--sm">
                                            <x-icon concept="add" /> Create workflow for this type<span class="visually-hidden">: {{ $taskType->title }}</span>
                                        </a>
                                    @endif
                                @endif
                            </td>
                            <td><x-status kind="state" :status="(bool) $taskType->is_active" /></td>
                            @if($canUpdate)
                                <td class="table__actions">
                                    <div class="btn-row" role="group" aria-label="Actions for {{ $taskType->title }}">
                                        <button type="button" class="btn btn--secondary btn--sm"
                                                data-modal-open="edit-task-type"
                                                data-action="{{ route('task-types.update', $taskType) }}"
                                                data-record="{{ json_encode([
                                                    'task_type_id' => $taskType->id,
                                                    'title' => $taskType->title,
                                                    'category' => $taskType->category,
                                                    'description' => $taskType->description,
                                                    'workflow_template_id' => $taskType->workflow_template_id,
                                                    '_label' => $taskType->title,
                                                ]) }}">
                                            <x-icon concept="edit" /> Edit<span class="visually-hidden"> {{ $taskType->title }}</span>
                                        </button>
                                        @if($taskType->is_active)
                                            <x-confirm :action="route('task-types.destroy', $taskType)"
                                                       method="DELETE"
                                                       label="Deactivate"
                                                       icon="deactivate"
                                                       tone="secondary"
                                                       :confirm-label="'Confirm: deactivate ' . $taskType->title"
                                                       description="It will no longer be offered for new tasks. Existing tasks keep it." />
                                        @endif
                                    </div>
                                </td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        <x-pagination :paginator="$taskTypes" label="task types" />
    @endif
</div>

@if($canManage)
    @foreach(['add-task-type' => ['Add task type', route('task-types.store'), null], 'edit-task-type' => ['Edit task type', $editAction, 'PUT']] as $dialogId => [$dialogTitle, $dialogAction, $dialogMethod])
        @continue(!$dialogAction)
        @continue($dialogMethod ? ! $canUpdate : ! $canCreate)
        <x-modal :id="$dialogId" :title="$dialogTitle" :open="$dialogMethod ? (bool) $editing : old('_dialog') === 'add-task-type'">
            <form method="POST" action="{{ $dialogAction }}" id="{{ $dialogId }}-form" class="dialog-form" @if($dialogMethod) data-record-form @endif>
                @csrf
                @if($dialogMethod)
                    @method('PUT')
                    <input type="hidden" name="task_type_id" value="{{ old('task_type_id') }}">
                @endif
                <input type="hidden" name="_dialog" value="{{ $dialogId }}">
                @include('organizational-management.partials.field', ['dialog' => $dialogId, 'name' => 'title', 'label' => 'Title', 'required' => true, 'help' => 'The standard task title, for example Activity Proposal Form (APF).', 'attrs' => ['maxlength' => 255, 'autocomplete' => 'off']])
                @include('organizational-management.partials.field', ['dialog' => $dialogId, 'name' => 'category', 'label' => 'Category', 'attrs' => ['maxlength' => 255, 'autocomplete' => 'off']])
                @include('organizational-management.partials.field', ['dialog' => $dialogId, 'name' => 'workflow_template_id', 'label' => 'Workflow', 'type' => 'select', 'required' => false, 'options' => $workflowOptions, 'empty' => 'No workflow yet (choose one per task)', 'help' => 'Workflow templates with the process type Task. Type to search. Optional: without one, people choose a workflow when they create the task.', 'attrs' => ['data-searchable' => true]])
                @include('organizational-management.partials.field', ['dialog' => $dialogId, 'name' => 'description', 'label' => 'Description', 'type' => 'textarea'])
            </form>
            <x-slot:footer>
                <button type="button" class="btn btn--secondary" data-modal-close>Cancel</button>
                <button type="submit" class="btn btn--primary" form="{{ $dialogId }}-form"><x-icon concept="save" /> {{ $dialogMethod ? 'Save changes' : 'Save task type' }}</button>
            </x-slot:footer>
        </x-modal>
    @endforeach

    <x-record-dialog-script />
@endif
@endsection
