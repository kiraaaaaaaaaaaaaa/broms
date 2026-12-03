@extends('layouts.app')

@section('title', 'Assigned to me')
@section('page-title', 'My Work')

@push('styles')
<link rel="stylesheet" href="{{ asset('css/tasks-ui.css') }}?v={{ @filemtime(public_path('css/tasks-ui.css')) }}">
@endpush

@php
    $workflow = app(\App\Services\WorkflowProgressService::class);
    // Status chips and headings use the status name as stored, so they
    // match the <x-status> pill, the task page and the Tasks filter.
    $viewTitle = $status ?: $views[$view];
    // Switching view or status keeps the chosen rows per page.
    $keep = request()->has('per_page') ? ['per_page' => $tasks->perPage()] : [];
@endphp

@section('content')

<div class="mytasks-page tasks-ui">

    <x-page-header title="Tasks assigned to you">
        <x-slot:meta>
            <ul class="page-meta">
                <li><strong>{{ number_format($viewCounts['open']) }}</strong> <a href="{{ route('my-work.tasks') }}">open</a></li>
                <li><strong>{{ number_format($dueThisWeek) }}</strong> <a href="{{ route('my-work.tasks', ['view' => 'due-week']) }}">due in the next 7 days</a></li>
                <li><strong>{{ number_format($viewCounts['overdue']) }}</strong> <a href="{{ route('my-work.tasks', ['view' => 'overdue']) }}">overdue</a></li>
                <li><strong>{{ number_format($statusCounts['For Revision'] ?? 0) }}</strong> <a href="{{ route('my-work.tasks', ['view' => 'all', 'status' => 'For Revision']) }}">returned to you</a></li>
            </ul>
        </x-slot:meta>
    </x-page-header>

    @include('my-work.partials.tabs', ['current' => 'tasks'])

    {{-- VIEW AND STATUS CHIPS (links; the URL holds the filter) --}}
    <nav class="tasks-tabs" aria-label="Show tasks">
        <ul>
            @foreach($views as $key => $label)
            @php $isCurrent = $view === $key && !$status; @endphp
            <li>
                <a href="{{ route('my-work.tasks', ($key === 'open' ? [] : ['view' => $key]) + $keep) }}"
                   @class(['tasks-tab', 'is-current' => $isCurrent])
                   @if($isCurrent) aria-current="page" @endif>
                    {{ $label }}
                    <span class="count-badge {{ $key === 'overdue' && $viewCounts[$key] > 0 ? 'count-badge--danger' : '' }}">{{ number_format($viewCounts[$key]) }}</span>
                </a>
            </li>
            @endforeach
        </ul>
    </nav>

    <nav class="tasks-status-chips" aria-label="Filter by status">
        <span class="tasks-chips__label" aria-hidden="true">Status</span>
        <ul>
            @foreach($statuses as $statusName)
            @php
                $isCurrent = $status === $statusName;
                $count = $statusCounts[$statusName] ?? 0;
            @endphp
            <li>
                <a href="{{ $isCurrent ? route('my-work.tasks', ['view' => 'all'] + $keep) : route('my-work.tasks', ['view' => 'all', 'status' => $statusName] + $keep) }}"
                   @class(['tasks-status-chip', 'is-current' => $isCurrent])
                   @if($isCurrent) aria-current="page" @endif>
                    @if($isCurrent)<x-icon concept="check" />@endif
                    {{ $statusName }}
                    <span class="tasks-status-chip__count">{{ number_format($count) }}</span>
                    @if($isCurrent)<span class="visually-hidden">(selected; select again to clear)</span>@endif
                </a>
            </li>
            @endforeach
        </ul>
    </nav>

    <section class="tasks-list" aria-labelledby="mytasks-heading">
        <div class="tasks-list__head">
            <h2 class="tasks-list__count" id="mytasks-heading">
                {{ $viewTitle }}: {{ number_format($tasks->total()) }} {{ \Illuminate\Support\Str::plural('task', $tasks->total()) }}
            </h2>

            @if($tasks->isNotEmpty())
            <div class="table-toolbar">
                <x-column-toggle for="my-tasks" />
            </div>
            @endif
        </div>

        @if($tasks->isEmpty())
            @if($status || $view !== 'open')
                @php
                    $emptyTitle = $status
                        ? 'No ' . strtolower($status) . ' tasks'
                        : [
                            'due-today' => 'Nothing due today',
                            'due-week' => 'Nothing due in the next 7 days',
                            'overdue' => 'Nothing overdue',
                            'completed' => 'No completed tasks',
                            'all' => 'No tasks assigned to you',
                        ][$view];
                @endphp
                <x-empty :title="$emptyTitle"
                         body="Nothing assigned to you matches this view."
                         :action="['label' => 'Show open tasks', 'href' => route('my-work.tasks')]" />
            @else
                <x-empty title="No open tasks"
                         body="Tasks assigned to you appear here until they are completed or cancelled."
                         :action="['label' => 'Show all your tasks', 'href' => route('my-work.tasks', ['view' => 'all'])]" />
            @endif
        @else
        <div class="table-wrap">
            <table class="table tasks-table" data-table-id="my-tasks" data-col-toggle>
                <caption class="visually-hidden">Tasks assigned to you</caption>
                <thead>
                    <tr>
                        <th scope="col" data-col="task" data-col-required>Task</th>
                        <th scope="col" data-col="pap">PAP</th>
                        <th scope="col" data-col="status">Status</th>
                        <th scope="col" data-col="priority" data-col-priority="low">Priority</th>
                        <th scope="col" data-col="progress" data-col-priority="low">Progress</th>
                        <th scope="col" data-col="due">Due date</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($tasks as $task)
                    @php
                        $taskNo = $task->controlNumber();
                        $taskUrl = route('tasks.show', ['task' => $task, 'from' => 'my-tasks']);
                        // Same definition as tasks/index and the task page.
                        $progress = $workflow->progressDetail($task);
                        $statusName = $task->status?->name;
                        $returnedReview = $statusName === 'For Revision'
                            ? $task->reviews
                                ->where('status', 'Returned')
                                ->sortByDesc(fn ($review) => $review->returned_at ?? $review->updated_at)
                                ->first()
                            : null;
                    @endphp
                    <tr>
                        <td>
                            <div class="tasks-table__title"><a href="{{ $taskUrl }}">{{ $task->title }}</a></div>
                            <x-control-no :value="$taskNo" :href="$taskUrl" label="task number" />

                            @if($statusName === 'For Revision')
                            <div class="tasks-returned">
                                <p>
                                    <strong>Returned by {{ $returnedReview?->reviewer?->name ?? 'the reviewer' }}</strong>
                                    @if($returnedReview?->returned_at)
                                        <span class="tasks-table__sub">on {{ $returnedReview->returned_at->displayTime() }}</span>
                                    @endif
                                </p>
                                <p>{{ $returnedReview?->remarks ?: 'No return remarks provided.' }}</p>
                                <a href="{{ route('tasks.show', ['task' => $task, 'from' => 'my-tasks']) }}#resubmit">Revise and resubmit<span class="visually-hidden"> {{ $taskNo }}</span></a>
                            </div>
                            @endif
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

                        <td><x-status :status="$statusName" /></td>

                        <td><x-priority :value="$task->priority" /></td>

                        <td>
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
                                @elseif($task->due_date->isToday() && $workflow->isActive($task))
                                    <small class="tasks-due-soon">Due today</small>
                                @endif
                            @else
                                <span class="nil">—</span>
                            @endif
                        </td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        <x-pagination :paginator="$tasks" label="tasks" />
        @endif
    </section>

</div>

@endsection
