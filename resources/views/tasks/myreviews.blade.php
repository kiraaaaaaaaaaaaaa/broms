@extends('layouts.app')

@section('title', 'Waiting for my review')
@section('page-title', 'My Work')

@push('styles')
<link rel="stylesheet" href="{{ asset('css/tasks-ui.css') }}?v={{ @filemtime(public_path('css/tasks-ui.css')) }}">
@endpush

@section('content')

<div class="myreviews-page tasks-ui">

    <x-page-header title="Waiting on your review" description="Tasks forwarded to you that need your review now, soonest due first.">
        <x-slot:meta>
            <ul class="page-meta">
                <li><strong>{{ number_format($reviews->total()) }}</strong> waiting on you</li>
                @if($upNextCount > 0)
                <li><strong>{{ number_format($upNextCount) }}</strong> coming once forwarded</li>
                @endif
            </ul>
        </x-slot:meta>
    </x-page-header>

    @include('my-work.partials.tabs', ['current' => 'reviews'])

    @if($reviews->isEmpty())
        <x-empty icon="my-reviews"
                 title="Nothing is waiting on your review"
                 :body="$upNextCount > 0
                    ? ($upNextCount === 1 ? '1 task' : $upNextCount . ' tasks') . ' will reach you once the assignee forwards it. Tasks you can open are on the task list.'
                    : 'A task appears here when its assignee forwards it to you. Tasks you can open are on the task list.'"
                 :action="['label' => 'Go to tasks', 'href' => route('tasks.index')]" />
    @else
    <section class="tasks-list" aria-labelledby="myreviews-heading">
    <div class="tasks-list__head">
        <h2 class="tasks-list__count" id="myreviews-heading">
            {{ number_format($reviews->total()) }} {{ \Illuminate\Support\Str::plural('task', $reviews->total()) }} to review
        </h2>

        <div class="table-toolbar">
            <x-column-toggle for="my-reviews" />
        </div>
    </div>

    <div class="table-wrap">
        <table class="table tasks-table" data-table-id="my-reviews" data-col-toggle>
            <caption class="visually-hidden">Tasks waiting on your review</caption>
            <thead>
                <tr>
                    <th scope="col" data-col="task" data-col-required>Task</th>
                    <th scope="col" data-col="pap">PAP</th>
                    <th scope="col" data-col="priority" data-col-priority="low">Priority</th>
                    <th scope="col" data-col="review">Your review</th>
                    <th scope="col" data-col="waiting" data-col-priority="low">Waiting</th>
                    <th scope="col" data-col="due">Due date</th>
                </tr>
            </thead>

            <tbody>
                @foreach($reviews as $review)
                @php
                    $task = $review->task;
                    $taskNo = $task->controlNumber();
                    $taskUrl = route('tasks.show', ['task' => $task, 'from' => 'action-center']);
                    $waiting = $daysWaiting($review);
                @endphp
                <tr>
                    <td>
                        <div class="tasks-table__title">
                            <a href="{{ $taskUrl }}#task-reviewers">{{ $task->title }}</a>
                        </div>
                        <x-control-no :value="$taskNo" :href="$taskUrl" label="task number" />
                        @if($review->workflowStep?->step_name)
                            <small class="tasks-table__sub">{{ $review->workflowStep->step_name }}</small>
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

                    <td><x-priority :value="$task->priority" /></td>

                    <td><x-status :status="$review->status" /></td>

                    <td class="tasks-num">
                        {{ $waiting === 0 ? 'Today' : $waiting . ' ' . \Illuminate\Support\Str::plural('day', $waiting) }}
                    </td>

                    <td class="tasks-num">
                        @if($task->due_date)
                            <time datetime="{{ $task->due_date->format('Y-m-d') }}">{{ $task->due_date->display() }}</time>
                            @if(app(\App\Services\WorkflowProgressService::class)->isOverdue($task))
                                <small class="tasks-overdue"><x-icon concept="overdue" /> Overdue</small>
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

    <x-pagination :paginator="$reviews" label="tasks" />
    </section>
    @endif

</div>

@endsection
