@extends('layouts.app')

@section('title', $showingDeleted ? 'Deleted tasks' : 'Tasks')
@section('page-title', 'Tasks')

@push('styles')
<link rel="stylesheet" href="{{ asset('css/tasks-ui.css') }}?v={{ @filemtime(public_path('css/tasks-ui.css')) }}">
@endpush

@php
    $workflow = app(\App\Services\WorkflowProgressService::class);
    $hasFilters = count($activeFilters) > 0;
    $perPageChoice = request()->has('per_page') ? $tasks->perPage() : null;
    // Reset clears the filters but keeps the deleted list and rows per page.
    $listParams = array_filter([
        'show' => $showingDeleted ? 'deleted' : null,
        'per_page' => $perPageChoice,
    ]);
    // Quick links and the All / Deleted switch keep rows per page too.
    $keep = $perPageChoice ? ['per_page' => $perPageChoice] : [];
    $tableId = $showingDeleted ? 'tasks-deleted' : 'tasks';
@endphp

@section('content')

<div class="task-index-page tasks-ui">

    <x-page-header :title="$showingDeleted ? 'Deleted tasks' : 'Tasks you can open'">
        @if($headerCounts)
        <x-slot:meta>
            <ul class="page-meta">
                <li><strong>{{ number_format($headerCounts['open']) }}</strong> <a href="{{ route('tasks.index', ['open' => 1] + $keep) }}">open</a></li>
                <li><strong>{{ number_format($headerCounts['overdue']) }}</strong> <a href="{{ route('tasks.index', ['overdue' => 1] + $keep) }}">overdue</a></li>
            </ul>
        </x-slot:meta>
        @endif

        @unless($showingDeleted)
        @can('tasks.create')
        <x-slot:actions>
            <a href="{{ route('tasks.create') }}" class="btn btn--primary">
                <x-icon concept="add" /> Create task
            </a>
        </x-slot:actions>
        @endcan
        @endunless
    </x-page-header>

    @if($canManageDeleted)
    <nav class="task-index-views" aria-label="Task lists">
        <a href="{{ route('tasks.index', $keep) }}" @class(['task-index-view', 'is-current' => !$showingDeleted]) @if(!$showingDeleted) aria-current="page" @endif>
            All tasks
        </a>
        <a href="{{ route('tasks.index', ['show' => 'deleted'] + $keep) }}" @class(['task-index-view', 'is-current' => $showingDeleted]) @if($showingDeleted) aria-current="page" @endif>
            Deleted tasks ({{ number_format($deletedCount) }})
        </a>
    </nav>
    @endif

    {{-- FILTERS (GET; state lives in the URL) --}}
    <form method="GET" action="{{ route('tasks.index') }}" class="tasks-filter" aria-label="Filter tasks">
        @if($showingDeleted)
            <input type="hidden" name="show" value="deleted">
        @endif
        @if($perPageChoice)
            {{-- New filters start on page 1 with the same rows per page. --}}
            <input type="hidden" name="per_page" value="{{ $perPageChoice }}">
        @endif

        <div class="tasks-filter__fields">
            <div class="field tasks-filter__search">
                <label for="task_search">Search</label>
                <input type="search" id="task_search" name="search" value="{{ $filters['search'] }}" placeholder="Title, task no. or PAP code" aria-describedby="task_search_help">
                <p class="field-help visually-hidden" id="task_search_help">Searches task titles, task numbers such as {{ \App\Services\IdGenerator::example(\App\Services\IdGenerator::TASK) }}, and PAP codes.</p>
            </div>

            <div class="field">
                <label for="task_status_filter">Status</label>
                <select id="task_status_filter" name="status" data-searchable>
                    <option value="">All statuses</option>
                    @foreach(($statuses ?? collect()) as $statusName)
                        <option value="{{ $statusName }}" @selected($filters['status'] === $statusName)>{{ $statusName }}</option>
                    @endforeach
                </select>
            </div>

            @unless($showingDeleted)
            <div class="field">
                <label for="task_assignee_filter">Assignee</label>
                <select id="task_assignee_filter" name="assignee" data-searchable>
                    <option value="">Anyone</option>
                    @foreach($filterOptions['assignees'] as $person)
                        <option value="{{ $person->id }}" @selected($filters['assignee'] === (int) $person->id)>{{ $person->name }}</option>
                    @endforeach
                </select>
            </div>

            <div class="field">
                <label for="task_pap_filter">PAP</label>
                <select id="task_pap_filter" name="pap" data-searchable>
                    <option value="">All PAPs</option>
                    <option value="{{ \App\Http\Controllers\TaskController::GENERAL_FILTER }}" @selected($filters['pap'] === \App\Http\Controllers\TaskController::GENERAL_FILTER)>General tasks (no PAP)</option>
                    @foreach($filterOptions['paps'] as $papOption)
                        <option value="{{ $papOption->id }}" @selected($filters['pap'] === (int) $papOption->id)>{{ $papOption->controlNumber() }} · {{ \Illuminate\Support\Str::limit($papOption->name, 48) }}</option>
                    @endforeach
                </select>
            </div>

            <div class="field">
                <label for="task_division_filter">Division</label>
                <select id="task_division_filter" name="division" data-searchable>
                    <option value="">All divisions</option>
                    @foreach($filterOptions['divisions'] as $divisionOption)
                        <option value="{{ $divisionOption->id }}" @selected($filters['division'] === (int) $divisionOption->id)>{{ $divisionOption->name }}</option>
                    @endforeach
                </select>
            </div>

            <fieldset class="tasks-filter__checks">
                <legend class="visually-hidden">Limit to</legend>
                <label><input type="checkbox" name="open" value="1" @checked($filters['open'])> Open only</label>
                <label><input type="checkbox" name="overdue" value="1" @checked($filters['overdue'])> Overdue only</label>
            </fieldset>
            @endunless
        </div>

        <div class="btn-row tasks-filter__actions">
            <button type="submit" class="btn btn--primary btn--sm"><x-icon concept="apply" /> Apply</button>
            <a href="{{ route('tasks.index', $listParams) }}" class="btn btn--secondary btn--sm"><x-icon concept="reset" /> Reset</a>
        </div>
    </form>

    @if($hasFilters)
    <div class="tasks-chips">
        <span class="tasks-chips__label" id="active-filters-label">Filtered by</span>
        <ul class="tasks-chips__list" aria-labelledby="active-filters-label">
            @foreach($activeFilters as $chip)
            <li class="tasks-chip">
                <span>{{ $chip['label'] }}</span>
                <a href="{{ $chip['remove'] }}" class="tasks-chip__remove" aria-label="Remove filter {{ $chip['label'] }}">
                    <x-icon concept="close" />
                </a>
            </li>
            @endforeach
        </ul>
    </div>
    @endif

    {{-- TASK TABLE --}}
    <section class="tasks-list" aria-labelledby="task-list-count">
        <div class="tasks-list__head">
            <h2 class="tasks-list__count" id="task-list-count">
                @if($showingDeleted)
                    {{ number_format($tasks->total()) }} deleted
                @else
                    {{ number_format($tasks->total()) }} {{ \Illuminate\Support\Str::plural('task', $tasks->total()) }}
                @endif
            </h2>

            @if($tasks->isNotEmpty())
            <div class="table-toolbar">
                <x-column-toggle :for="$tableId" />
            </div>
            @endif
        </div>

        <div class="table-wrap">
            <table class="table tasks-table" data-table-id="{{ $tableId }}" data-col-toggle>
                <caption class="visually-hidden">{{ $showingDeleted ? 'Deleted tasks' : 'Tasks' }}</caption>
                <thead>
                    <tr>
                        <th scope="col" data-col="task" data-col-required>Task</th>
                        <th scope="col" data-col="pap">PAP</th>
                        <th scope="col" data-col="assignee">Primary assignee</th>
                        @if($showingDeleted)
                            <th scope="col" data-col="deleted">Deleted</th>
                        @else
                            <th scope="col" data-col="priority" data-col-priority="low">Priority</th>
                        @endif
                        <th scope="col" data-col="status">Status</th>
                        @unless($showingDeleted)
                            <th scope="col" data-col="progress" data-col-priority="low">Progress</th>
                            <th scope="col" data-col="due">Due date</th>
                        @endunless
                        <th scope="col" data-col="actions" data-col-label="Actions" data-col-required><span class="visually-hidden">Actions</span></th>
                    </tr>
                </thead>

                <tbody>
                    @forelse($tasks as $task)
                    @php
                        $taskNo = $task->controlNumber();
                        $taskUrl = $showingDeleted ? null : route('tasks.show', $task);
                    @endphp
                    <tr>
                        <td>
                            <div class="tasks-table__title">
                                @if($taskUrl)
                                    <a href="{{ $taskUrl }}">{{ $task->task_name }}</a>
                                @else
                                    {{ $task->title }}
                                @endif
                            </div>
                            <x-control-no :value="$taskNo" :href="$taskUrl" label="task number" />
                        </td>

                        <td>
                            @if($task->pap)
                                @if(in_array((int) $task->pap_id, $viewablePapIds, true))
                                    <a href="{{ route('paps.show', $task->pap) }}" class="tasks-code">{{ $task->pap->controlNumber() }}</a>
                                @else
                                    <span class="tasks-code">{{ $task->pap->controlNumber() }}</span>
                                @endif
                                <small class="tasks-table__sub">{{ \Illuminate\Support\Str::limit($task->pap->name, 60) }}</small>
                            @elseif($task->isGeneral())
                                <x-general-badge />
                            @else
                                <span class="nil">—</span>
                            @endif
                        </td>

                        <td>
                            @if($task->assignee)
                                {{ $task->assignee->name }}
                            @else
                                <span class="nil">Unassigned</span>
                            @endif
                        </td>

                        @if($showingDeleted)
                            @php
                                $deletedLog = $task->activityLogs->first();
                            @endphp
                            <td>
                                <span class="tasks-num">{{ $task->deleted_at?->displayTime() ?? '—' }}</span>
                                <small class="tasks-table__sub">by {{ $deletedLog?->user ? $deletedLog->actorName() : 'not recorded' }}</small>
                            </td>
                        @else
                            <td>
                                <x-priority :value="$task->priority" />
                            </td>
                        @endif

                        <td>
                            <x-status :status="$task->status?->name" />
                        </td>

                        @unless($showingDeleted)
                        <td>
                            @php
                                // Same definition as the task page and dashboards.
                                $progress = $workflow->progressDetail($task);
                            @endphp

                            <div class="task-index-progress">
                                <div class="task-index-progress-info">
                                    <span>{{ $progress['percent'] }}%</span>
                                    <small>
                                        @if($progress['groups_total'] > 0)
                                            {{ $progress['groups_done'] }}/{{ $progress['groups_total'] }} steps
                                        @else
                                            No steps
                                        @endif
                                    </small>
                                </div>

                                <div class="task-index-progress-track" role="progressbar" aria-label="Workflow progress of {{ $taskNo }}" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $progress['percent'] }}">
                                    <div class="task-index-progress-fill" style="width: {{ $progress['percent'] }}%"></div>
                                </div>
                            </div>
                        </td>

                        <td class="tasks-num">
                            @if($task->due_date)
                                <time datetime="{{ $task->due_date->format('Y-m-d') }}">{{ $task->due_date->display() }}</time>
                                @if($workflow->isOverdue($task))
                                    <small class="tasks-overdue"><x-icon concept="overdue" /> Overdue</small>
                                @endif
                            @else
                                <span class="nil">—</span>
                            @endif
                        </td>
                        @endunless

                        <td class="table__actions">
                            <div class="btn-row tasks-row-actions">
                                @if($showingDeleted)
                                    <form action="{{ route('tasks.restore', $task->id) }}" method="POST"
                                          data-confirm
                                          data-confirm-title="Restore {{ $taskNo }}?"
                                          data-confirm-text="The task returns to every list with its reviews, routings and files."
                                          data-confirm-tone="question"
                                          data-confirm-button="Restore">
                                        @csrf
                                        @method('PATCH')

                                        <button type="submit" class="btn btn--secondary btn--sm">
                                            <x-icon concept="restore" /> Restore<span class="visually-hidden"> {{ $taskNo }}</span>
                                        </button>
                                    </form>

                                    <x-confirm :action="route('tasks.force-destroy', $task->id)"
                                               method="DELETE"
                                               label="Delete permanently"
                                               icon="delete"
                                               :confirm-label="'Confirm: delete ' . $taskNo . ' for good'"
                                               description="Removes the task, its reviews and routings, and moves its files to the Google Drive trash. This cannot be undone here." />
                                @elseif($canDelete($task))
                                    <x-confirm :action="route('tasks.destroy', $task)"
                                               method="DELETE"
                                               label="Delete"
                                               icon="delete"
                                               :confirm-label="'Confirm: delete ' . $taskNo"
                                               description="The task leaves every list. Its files stay on Google Drive and an administrator can restore it." />
                                @endif
                            </div>
                        </td>
                    </tr>
                    @empty
                    <tr>
                        <td colspan="{{ $showingDeleted ? 6 : 8 }}">
                            @if($showingDeleted)
                                <x-empty compact title="No deleted tasks" body="Tasks deleted from the task list appear here until they are restored or deleted permanently." />
                            @elseif($hasFilters)
                                <x-empty compact title="No tasks match these filters"
                                         body="Remove a filter above, or reset to see every task you can open."
                                         :action="['label' => 'Reset filters', 'href' => route('tasks.index', $listParams)]" />
                            @else
                                @can('tasks.create')
                                <x-empty compact title="No tasks yet"
                                         body="Tasks you create, are assigned to or review will be listed here."
                                         :action="['label' => 'Create task', 'href' => route('tasks.create')]" />
                                @else
                                <x-empty compact title="No tasks yet" body="Tasks you are assigned to or review will be listed here." />
                                @endcan
                            @endif
                        </td>
                    </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <x-pagination :paginator="$tasks" :label="$showingDeleted ? 'deleted tasks' : 'tasks'" />
    </section>

</div>

@endsection
