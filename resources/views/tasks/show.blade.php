@extends('layouts.app')

@section('title', $taskHeader['controlNo'] . ' · ' . $task->title)
@section('page-title', 'Task')

@push('styles')
<link rel="stylesheet" href="{{ asset('css/tasks-ui.css') }}?v={{ @filemtime(public_path('css/tasks-ui.css')) }}">
<link rel="stylesheet" href="{{ asset('css/task-flow.css') }}?v={{ @filemtime(public_path('css/task-flow.css')) }}">
@endpush

@section('content')
@php
    $userId = auth()->id();

    $isCreator = (int) $task->created_by === (int) $userId;

    $isReviewer = $task->reviews->contains('reviewer_id', $userId);

    $statusName = $taskHeader['status'];

    $canManageTask = $isAssignee || $isCreator;

    // Uploads are closed once the task is Completed or Cancelled.
    $canUpload = $canManageTask && !$isTerminal;

    // Editing is closed on finished tasks too (the review history stays as it was).
    $canEdit = $isCreator && !$isTerminal;

    // A staff assignee who has not started the task sees a reduced page.
    $isStaffAssigneeOnly = $isAssignee && !$isReviewer && !$isCreator && $statusName === 'Pending';

    // What the viewer can do now (each action is checked again on the server).
    $canStart = $isAssignee && $statusName === 'Pending';
    $canResubmit = $isAssignee && $statusName === 'For Revision';
    $canForward = $isAssignee && !$isStaffAssigneeOnly && !$isTerminal && $canForwardDocument;

    // WORKFLOW PROGRESS (WorkflowProgressService::progressDetail, passed by
    // TaskController::show; the task list and dashboards use the same numbers)
    $progressPercent = $workflowProgress['percent'];
    $stepsDone = $workflowProgress['groups_done'];
    $stepsTotal = $workflowProgress['groups_total'];

    $due = $taskHeader['due'];

    $formatBytes = function ($bytes) {
        $bytes = (int) $bytes;

        if ($bytes <= 0) {
            return '—';
        }

        if ($bytes >= 1048576) {
            return number_format($bytes / 1048576, 1) . ' MB';
        }

        if ($bytes >= 1024) {
            return number_format($bytes / 1024) . ' KB';
        }

        return $bytes . ' B';
    };

    $initials = fn (?string $name) => $name
        ? collect(preg_split('/\s+/', trim($name)))->filter()->map(fn ($part) => mb_strtoupper(mb_substr($part, 0, 1)))->take(2)->implode('')
        : '?';

    $editErrorFields = ['kind', 'task_type_id', 'pap_id', 'pap_activity_id', 'description', 'priority', 'assigned_users', 'assigned_users.*', 'primary_assignee_id', 'start_date', 'due_date'];
    $editHasErrors = $canEdit && $errors->hasAny($editErrorFields);

    // The step the viewer reviews now (for the Next step texts).
    $myStep = $myReview
        ? collect($reviewSteps)->first(fn ($step) => $step['order'] === (int) $myReview->review_order)
        : null;

    $currentStep = collect($reviewSteps)->first(fn ($step) => $step['state'] === 'current');

    // The step the document is forwarded to next, in the same "Step N"
    // numbering as the Review tab (review_order values may skip numbers).
    $stepNumberFor = fn ($order) => collect($reviewSteps)->firstWhere('order', (int) $order)['number'] ?? null;
    $forwardStep = $activeWorkflowOrder !== null
        ? collect($reviewSteps)->firstWhere('order', (int) $activeWorkflowOrder)
        : null;
    $forwardTarget = $forwardStep
        ? 'Step ' . $forwardStep['number'] . ': ' . $forwardStep['title'] . ' (' . $forwardingGroupLabel . ')'
        : $forwardingGroupLabel;

    // Which action dialog a rejected form came from (hidden _dialog field),
    // so only that dialog reopens with the typed remarks and the error.
    $failedDialog = $errors->has('remarks') ? (string) old('_dialog', '') : '';

    $returnedReviews = $task->reviews
        ->where('status', 'Returned')
        ->sortBy('review_order');

    $returningReviewers = $returnedReviews
        ->pluck('reviewer.name')
        ->filter()
        ->unique()
        ->implode(', ');

    // "Next step" bar: one sentence on what happens next, and only the
    // actions this viewer can take now.
    $assigneeName = $task->assignee->name ?? 'the assignee';

    $next = match (true) {
        $canResubmit => [
            'title' => 'Returned to you: revise and resubmit',
            'body' => 'Returned by ' . ($returningReviewers ?: 'the reviewer') . '. Fix the document, upload the corrected file, then resubmit it for review.',
            'idle' => false,
        ],
        $myReview !== null => [
            'title' => 'Your review is needed',
            'body' => ($myStep ? 'Step ' . $myStep['number'] . ': ' . $myStep['title'] . '. ' : '') . 'Approve it, or return it to ' . $assigneeName . ' with remarks on what to fix.',
            'idle' => false,
        ],
        $canStart => [
            'title' => 'Start this task',
            'body' => 'Start it when you begin working on it. The status changes to In Progress and the review workflow opens.',
            'idle' => false,
        ],
        $canForward => [
            'title' => 'Forward the document for review',
            'body' => 'Next: ' . $forwardTarget . '. Forward it when the document is ready.',
            'idle' => false,
        ],
        $statusName === 'Completed' => [
            'title' => 'This task is completed',
            'body' => $task->completed_at ? 'Completed on ' . $task->completed_at->display() . '. Its files and history stay available.' : 'Its files and history stay available.',
            'idle' => true,
        ],
        $statusName === 'Cancelled' => [
            'title' => 'This task was cancelled',
            'body' => 'Nothing more can be done on it. Its files and history stay available.',
            'idle' => true,
        ],
        $statusName === 'For Revision' => [
            'title' => 'Waiting for the revision',
            'body' => 'Returned to ' . $assigneeName . ' for revision. Review continues after they resubmit it.',
            'idle' => true,
        ],
        $currentStep !== null && $alreadyForwarded => [
            'title' => 'Waiting for review',
            'body' => 'Step ' . $currentStep['number'] . ' (' . $currentStep['title'] . ') is with ' . $forwardingGroupLabel . '.',
            'idle' => true,
        ],
        $activeWorkflowOrder !== null => [
            'title' => 'Waiting for the assignee',
            'body' => $assigneeName . ' forwards the document to ' . $forwardingGroupLabel . ' when it is ready.',
            'idle' => true,
        ],
        default => [
            'title' => 'No action needed from you',
            'body' => $statusName === 'Pending' ? 'Waiting for ' . $assigneeName . ' to start the task.' : 'Nothing is waiting on you for this task right now.',
            'idle' => true,
        ],
    };

    $hasNextActions = $canResubmit || $myReview !== null || $canStart || $canForward || $canReassign;
    // Phones pin the bar to the bottom of the screen only for a real next
    // step (not for a bar that only offers Reassign).
    $hasPrimaryNext = $canResubmit || $myReview !== null || $canStart || $canForward;
    // Secondary actions fold under "More actions" in the pinned phone bar.
    $hasSecondaryNext = $myReview !== null || $canReassign;

    // Tabs. Staff who have not started their task see only the basics.
    $showFiles = !$isStaffAssigneeOnly || $canViewDocuments;
    $filesCount = ($isStaffAssigneeOnly ? 0 : $task->attachments->count()) + ($canViewDocuments ? $linkedDocuments->count() : 0);

    $tabs = [
        'overview' => 'Overview',
        'files' => $showFiles ? ['label' => 'Files & documents', 'count' => $filesCount] : null,
        'review' => $isStaffAssigneeOnly ? null : ['label' => 'Review', 'count' => count($reviewSteps)],
        'comments' => ['label' => 'Comments', 'count' => $task->comments->count()],
        'history' => $isStaffAssigneeOnly ? null : ['label' => 'History', 'count' => $timeline->count()],
    ];

    // A failed comment or upload reopens its tab.
    $forcedTab = $errors->comment->any() ? 'comments' : ($errors->has('attachment') ? 'files' : null);

    $comments = $task->comments->sortBy(fn ($comment) => [$comment->created_at, $comment->id])->values();
@endphp

<div class="tasks-ui tasks-ui--show">

    {{-- PAGE HEADER --}}
    <x-page-header :title="$task->task_name" :breadcrumbs="$taskHeader['breadcrumbs']">
        <x-slot:actions>
            @if($canEdit)
            <button type="button" class="btn btn--secondary" data-modal-open="edit-task">
                <x-icon concept="edit" /> Edit task
            </button>
            @endif

            <button type="button" class="btn btn--secondary" data-print-page>
                <x-icon concept="print" /> Print summary
            </button>

            <a href="{{ $taskHeader['back']['url'] }}" class="btn btn--secondary" title="Back to {{ $taskHeader['back']['label'] }}">
                <x-icon concept="back" /> Back to {{ \Illuminate\Support\Str::limit($taskHeader['back']['label'], 28) }}
            </a>
        </x-slot:actions>
    </x-page-header>

    {{-- SUMMARY --}}
    <section class="x-summary" aria-label="Task summary">
        <div>
            <p class="x-summary__id">
                <x-control-no :value="$taskHeader['controlNo']" label="task number" />
                <x-status :status="$statusName" />
                <x-priority :value="$taskHeader['priority']" />
                @if($task->isGeneral())
                    <x-general-badge />
                @else
                    <span class="tag">PAP-based</span>
                @endif
            </p>

            <dl class="x-summary__facts tasks-facts">
                <div>
                    <dt>Due</dt>
                    <dd>
                        @if($due)
                            <time datetime="{{ $due['iso'] }}" @class(['tnum', 'is-overdue' => $due['tone'] === 'danger', 'is-due-soon' => $due['tone'] === 'warning'])>{{ $due['date'] }}</time>
                            @if($due['note'])
                                <span class="tasks-due-note tasks-due-note--{{ $due['tone'] }}">{{ $due['note'] }}</span>
                            @endif
                        @else
                            <span class="nil">No due date</span>
                        @endif
                    </dd>
                </div>

                <div>
                    <dt>PAP</dt>
                    <dd>
                        @if($task->pap)
                            @if($taskHeader['papUrl'])
                                <a href="{{ $taskHeader['papUrl'] }}" class="tasks-code">{{ $task->pap->controlNumber() }}</a>
                            @else
                                <span class="tasks-code">{{ $task->pap->controlNumber() }}</span>
                            @endif
                        @elseif($task->isGeneral())
                            <span class="nil">General task (no PAP)</span>
                        @else
                            <span class="nil">—</span>
                        @endif
                    </dd>
                </div>

                <div>
                    <dt>Activity</dt>
                    <dd>
                        @if($task->activity)
                            {{-- Link only when the viewer may open the activity
                                 (PapActivityPolicy), so nobody follows a 403. --}}
                            @can('view', $task->activity)
                            <a href="{{ route('activities.show', $task->activity) }}">{{ $task->activity->title }}</a>
                            @else
                            {{ $task->activity->title }}
                            @endcan
                        @else
                            <span class="nil">{{ $task->isGeneral() ? '—' : 'No activity (the whole PAP)' }}</span>
                        @endif
                    </dd>
                </div>

                <div>
                    <dt>Assigned to</dt>
                    <dd>
                        @if($task->assignments->isNotEmpty())
                            <ul class="x-avatars">
                                @foreach($task->assignments->sortByDesc(fn ($a) => $a->assignment_role === 'Primary') as $assignment)
                                    @php $personName = $assignment->user->name ?? 'Unknown user'; @endphp
                                    <li>
                                        <span @class(['x-avatar', 'x-avatar--primary' => $assignment->assignment_role === 'Primary']) aria-hidden="true">{{ $initials($assignment->user?->name) }}</span>
                                        <span>{{ $personName }}@if($assignment->assignment_role === 'Primary')<span class="visually-hidden"> (primary assignee)</span>@endif</span>
                                    </li>
                                @endforeach
                            </ul>
                        @else
                            <span class="nil">Unassigned</span>
                        @endif
                    </dd>
                </div>
            </dl>
        </div>

        <div class="x-summary__meters">
            <div>
                <p class="x-summary__meter-label"><span>Workflow progress</span> <strong class="tnum">{{ $progressPercent }}%</strong></p>
                <div class="p1-progress-track" role="progressbar" aria-label="Workflow progress" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $progressPercent }}">
                    <span class="p1-progress-fill" style="width: {{ $progressPercent }}%"></span>
                </div>
                <p class="x-summary__meter-note">
                    @if($stepsTotal > 0)
                    {{ $stepsDone }} of {{ $stepsTotal }} workflow {{ $stepsTotal === 1 ? 'step' : 'steps' }} done
                    @else
                    No reviewers or routings are set for this task yet
                    @endif
                </p>
            </div>
        </div>
    </section>

    {{-- RETURNED FOR REVISION: the reason the assignee opened this page --}}
    @if($canResubmit)
    <section class="p1-callout p1-callout--danger" id="resubmit" aria-labelledby="revisionHeading" tabindex="-1">

        <div class="p1-callout-header">
            <h2 id="revisionHeading">Returned to you for revision</h2>
            <x-status status="For Revision" />
        </div>

        <p>
            Returned by <strong>{{ $returningReviewers ?: 'the assigned reviewer' }}</strong>.
        </p>

        @foreach($returnedReviews as $returnedReview)
        <div class="p1-callout-remark">
            <div class="p1-callout-remark-head">
                <strong>{{ $returnedReview->reviewer->name ?? 'Reviewer' }}</strong>
                <span class="p1-num">
                    {{ $returnedReview->returned_at?->displayTime() ?? 'Date not recorded' }}
                </span>
            </div>

            <p>{{ $returnedReview->remarks ?: 'No remarks provided.' }}</p>
        </div>
        @endforeach

        <p class="p1-callout-hint">
            Upload the corrected file under <a href="#task-attachments">Files &amp; documents</a>, then resubmit below.
        </p>

        <x-confirm :action="route('tasks.resubmit-for-review', $task->id)"
                   label="Resubmit for review"
                   icon="submit"
                   confirm-label="Confirm: resubmit"
                   description="The returning reviewers are notified and can review the revised document."
                   tone="secondary"
                   size="md"
                   class="tasks-confirm-form">
            <div class="field">
                <label for="resubmission_remarks">Resubmission remarks<span class="req" aria-hidden="true">*</span></label>
                <textarea name="remarks" id="resubmission_remarks" rows="3" maxlength="2000" required placeholder="The corrections made to the document" @if($errors->has('remarks') && $failedDialog === '') aria-invalid="true" aria-describedby="resubmission_remarks_error" @endif>{{ $failedDialog === '' ? old('remarks') : '' }}</textarea>
                @if($errors->has('remarks') && $failedDialog === '')
                <p class="field-error" id="resubmission_remarks_error"><x-icon concept="error" /> {{ $errors->first('remarks') }}</p>
                @endif
            </div>
        </x-confirm>

    </section>
    @endif

    {{-- NEXT STEP: one bar with only the actions this viewer can take now --}}
    {{-- Jump target for My Work's "Forward" links: stays here at the top even
         when phones pin the bar itself to the bottom of the screen. --}}
    <span id="forwarding" class="x-next-step-anchor"></span>
    <section id="next-step" aria-labelledby="nextStepTitle" @class(['x-next-step', 'x-next-step--idle' => $next['idle'], 'x-next-step--sticky' => $hasPrimaryNext]) data-next-step>
        <div class="x-next-step__text">
            <h2 class="x-next-step__title" id="nextStepTitle">Next step: {{ $next['title'] }}</h2>
            <p class="x-next-step__body">{{ $next['body'] }}</p>
        </div>

        @if($hasNextActions)
        <div class="x-next-step__actions">
            @if($canResubmit)
                <a href="#resubmit" class="btn btn--primary"><x-icon concept="submit" /> Revise and resubmit</a>
            @endif

            @if($myReview)
                <button type="button" class="btn btn--primary" data-modal-open="review-approve">
                    <x-icon concept="approve" /> Approve
                </button>
            @endif

            @if($canStart)
            <x-confirm :action="route('tasks.start', $task->id)"
                       label="Start task"
                       icon="play"
                       confirm-label="Confirm: start task"
                       description="The status changes to In Progress and the reviewer workflow opens."
                       tone="secondary"
                       size="md" />
            @endif

            @if($canForward)
                <button type="button" class="btn btn--primary" data-modal-open="forward-task">
                    <x-icon concept="forward" /> Forward for review
                </button>
            @endif

            @if($hasSecondaryNext)
                {{-- Phones (pinned bar): shown by the script below; the
                     secondary actions then fold under it. --}}
                <button type="button" class="btn btn--secondary x-next-step__more" aria-expanded="false" aria-controls="nextStepMore" data-next-step-more hidden>
                    <x-icon name="ellipsis" /> <span data-next-step-more-label>More actions</span>
                </button>
                <div class="x-next-step__secondary" id="nextStepMore">
                    @if($myReview)
                    <button type="button" class="btn btn--secondary" data-modal-open="review-return">
                        <x-icon concept="returned" /> Return with remarks
                    </button>
                    @if($myReview->status === 'Pending')
                    <button type="button" class="btn btn--secondary" data-modal-open="review-received">
                        <x-icon concept="received" /> Mark as received
                    </button>
                    @endif
                    @endif

                    @if($canReassign)
                    <button type="button" class="btn btn--secondary" data-modal-open="reassign-task">
                        <x-icon concept="reassign" /> Reassign
                    </button>
                    @endif
                </div>
            @endif
        </div>
        @endif
    </section>

    {{-- SECTIONS --}}
    <x-tabs name="task" label="Task sections" :tabs="$tabs" :active="$forcedTab">

        {{-- OVERVIEW --}}
        <x-tabs.panel name="overview" title="Overview" print>
            @if($isStaffAssigneeOnly)
            <p class="p1-notice">
                Start this task to see its reviewer workflow, routing, attachments and history.
            </p>
            @endif

            <x-panel id="task-information" title="Details">
                @if($task->qr_review_token)
                <x-slot:actions>
                    <button type="button" class="btn btn--secondary btn--sm" id="taskQrPrint" aria-describedby="taskQrStatus">
                        <x-icon concept="qr" /> Print QR code
                    </button>
                </x-slot:actions>
                @endif

                @if($task->qr_review_token)
                {{-- Liaison QR code, printed on demand (older or imported tasks may have no liaison link). --}}
                <div class="task-qr-image" id="taskQrPrintArea" hidden>
                    <img src="data:image/png;base64,{{ base64_encode(
                        (new \Endroid\QrCode\Writer\PngWriter())->write(
                            new \Endroid\QrCode\QrCode(
                                data: route('liaison.task.show', ['token' => $task->qr_review_token]),
                                encoding: new \Endroid\QrCode\Encoding\Encoding('UTF-8'),
                                errorCorrectionLevel: \Endroid\QrCode\ErrorCorrectionLevel::High,
                                size: 300,
                                margin: 10
                            )
                        )->getString()
                    ) }}" alt="Task QR code" width="190" height="190">
                </div>
                <p class="p1-help" id="taskQrStatus" role="status"></p>
                @else
                <p class="p1-help">No liaison QR code: this task was recorded without a routing link.</p>
                @endif

                <dl class="task-show-info-grid p1-info-grid">

                    <div>
                        <dt>Task type</dt>
                        <dd>{!! $task->taskType?->title ? e($task->taskType->title) : '<span class="nil">—</span>' !!}</dd>
                    </div>

                    <div>
                        <dt>Workflow</dt>
                        <dd>{{ $task->workflowTemplate->name ?? $task->taskType?->workflowTemplate?->name ?? 'No workflow assigned' }}</dd>
                    </div>

                    <div>
                        <dt>PAP</dt>
                        <dd>
                            @if($task->pap)
                                <span class="tasks-code">{{ $task->pap->controlNumber() }}</span> {{ $task->pap->name }}
                            @elseif($task->isGeneral())
                                <x-general-badge /> <span class="nil">Not linked to a PAP or activity</span>
                            @else
                                <span class="nil">—</span>
                            @endif
                        </dd>
                    </div>

                    <div>
                        <dt>Priority</dt>
                        <dd><x-priority :value="$taskHeader['priority']" /></dd>
                    </div>

                    <div>
                        <dt>Start date</dt>
                        <dd class="p1-num">{!! $task->start_date ? e($task->start_date->display()) : '<span class="nil">—</span>' !!}</dd>
                    </div>

                    <div>
                        <dt>Due date</dt>
                        <dd class="p1-num">{!! $task->due_date ? e($task->due_date->display()) : '<span class="nil">—</span>' !!}</dd>
                    </div>

                    <div>
                        <dt>Created by</dt>
                        <dd>{!! $task->creator ? e($task->creator->name) : '<span class="nil">—</span>' !!}</dd>
                    </div>

                    <div>
                        <dt>Created on</dt>
                        <dd class="p1-num">{!! $task->created_at ? e($task->created_at->displayTime()) : '<span class="nil">—</span>' !!}</dd>
                    </div>

                    <div class="task-show-info-full">
                        <dt>Description</dt>
                        <dd>{!! $task->description ? e($task->description) : '<span class="nil">—</span>' !!}</dd>
                    </div>

                </dl>
            </x-panel>

            <x-panel id="task-assignment" title="Assigned personnel">
                <div class="table-wrap">
                    <table class="table table--compact" data-client-page="10" data-client-page-label="assigned personnel">
                        <caption class="visually-hidden">Personnel assigned to this task</caption>
                        <thead>
                            <tr>
                                <th scope="col">Personnel</th>
                                <th scope="col">Role on task</th>
                                <th scope="col">Assigned</th>
                            </tr>
                        </thead>

                        <tbody>
                            @forelse($task->assignments as $assignment)
                            <tr>
                                <td>{{ $assignment->user->name ?? 'Unknown user' }}</td>
                                <td>{{ $assignment->assignment_role === 'Primary' ? 'Primary assignee' : 'Co-assignee' }}</td>
                                <td class="tasks-num">{!! $assignment->assigned_at ? e($assignment->assigned_at->display()) : '<span class="nil">—</span>' !!}</td>
                            </tr>
                            @empty
                            <tr>
                                <td colspan="3"><x-empty compact title="Unassigned" body="No personnel are assigned to this task yet." /></td>
                            </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </x-panel>
        </x-tabs.panel>

        {{-- FILES & DOCUMENTS --}}
        @if($showFiles)
        <x-tabs.panel name="files" title="Files & documents">
            @unless($isStaffAssigneeOnly)
            <x-panel id="task-attachments" title="Attachments">
                <x-slot:actions>
                    <span class="tasks-panel-count">{{ $task->attachments->count() }} {{ \Illuminate\Support\Str::plural('file', $task->attachments->count()) }}</span>
                </x-slot:actions>

                @if($canUpload)
                <form action="{{ route('tasks.attachments.upload', $task->id) }}" method="POST" enctype="multipart/form-data" class="tasks-upload">
                    @csrf

                    <div class="field">
                        <label for="attachment">Upload attachment<span class="req" aria-hidden="true">*</span></label>
                        <input type="file" name="attachment" id="attachment" required aria-describedby="attachmentHelp @error('attachment') attachment_error @enderror" @error('attachment') aria-invalid="true" @enderror>
                        <p id="attachmentHelp" class="field-help">Up to 20 MB per file.</p>
                        @error('attachment')
                        <p class="field-error" id="attachment_error"><x-icon concept="error" /> {{ $message }}</p>
                        @enderror
                    </div>

                    <button type="submit" class="btn btn--primary">
                        <x-icon concept="upload" /> Upload attachment
                    </button>
                </form>
                @elseif($canManageTask && $isTerminal)
                <p class="p1-help p1-help--block">
                    This task is {{ strtolower($statusName) }}. New attachments can no longer be uploaded.
                </p>
                @endif

                @if($task->attachments->isEmpty())
                    <x-empty compact icon="attachment" title="No attachments" body="{{ $canUpload ? 'Upload the working file or output above.' : 'No files have been uploaded to this task.' }}" />
                @else
                <div class="table-wrap">
                    <table class="table table--compact" data-client-page="10" data-client-page-label="attachments">
                        <caption class="visually-hidden">Attachments</caption>
                        <thead>
                            <tr>
                                <th scope="col">File name</th>
                                <th scope="col">Uploaded by</th>
                                <th scope="col" class="num">Size</th>
                                <th scope="col">Uploaded</th>
                                <th scope="col"><span class="visually-hidden">Actions</span></th>
                            </tr>
                        </thead>

                        <tbody>
                            @foreach($task->attachments as $attachment)
                            <tr>
                                <td>{{ $attachment->original_name }}</td>
                                <td>{{ $attachment->uploader->name ?? 'Unknown user' }}</td>
                                <td class="num">{{ $formatBytes($attachment->file_size) }}</td>
                                <td class="tasks-num">{{ $attachment->created_at?->displayTime() ?? '—' }}</td>
                                <td class="table__actions">
                                    @if($attachment->google_drive_file_id)
                                    <div class="btn-row">
                                        @if($attachment->mime_type === 'application/vnd.openxmlformats-officedocument.wordprocessingml.document')
                                        <a href="https://drive.google.com/file/d/{{ $attachment->google_drive_file_id }}/view" target="_blank" rel="noopener noreferrer" class="btn btn--secondary btn--sm">
                                            <x-icon concept="external" /> Preview<span class="visually-hidden"> {{ $attachment->original_name }} (opens Google Drive in a new tab)</span>
                                        </a>
                                        @else
                                        <button type="button" class="btn btn--secondary btn--sm"
                                                data-modal-open="task-attachment-preview"
                                                data-preview-url="{{ route('tasks.attachments.preview', $attachment->id) }}"
                                                data-preview-name="{{ $attachment->original_name }}">
                                            <x-icon concept="view" /> Preview<span class="visually-hidden"> {{ $attachment->original_name }}</span>
                                        </button>
                                        @endif

                                        <a href="{{ route('tasks.attachments.download', $attachment->id) }}" class="btn btn--secondary btn--sm">
                                            <x-icon concept="download" /> Download<span class="visually-hidden"> {{ $attachment->original_name }}</span>
                                        </a>
                                    </div>
                                    @else
                                    <span class="nil">—</span>
                                    @endif
                                </td>
                            </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @endif
            </x-panel>
            @endunless

            {{-- LINKED DOCUMENTS (reverse of document_links; only documents the viewer may open) --}}
            @if($canViewDocuments)
            <x-panel id="linked-documents" title="Linked documents" description="Logbook documents linked to this task.">
                <x-slot:actions>
                    <span class="tasks-panel-count">{{ $linkedDocuments->count() }} {{ \Illuminate\Support\Str::plural('document', $linkedDocuments->count()) }}</span>
                </x-slot:actions>

                @if($linkedDocuments->isEmpty())
                    <x-empty compact icon="documents" title="No linked documents" body="Open a document in the logbook and link it to {{ $taskHeader['controlNo'] }} to list it here." />
                @else
                <div class="table-wrap">
                    <table class="table table--compact" data-client-page="10" data-client-page-label="linked documents">
                        <caption class="visually-hidden">Linked documents</caption>
                        <thead>
                            <tr>
                                <th scope="col">Document</th>
                                <th scope="col">Logbook</th>
                                <th scope="col">Status</th>
                                <th scope="col">Currently with</th>
                                <th scope="col">Updated</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($linkedDocuments as $document)
                            @php $documentUrl = route('documents.show', $document); @endphp
                            <tr>
                                <td>
                                    <div class="tasks-table__title"><a href="{{ $documentUrl }}">{{ $document->displaySubject() ?: $document->controlNumber() }}</a></div>
                                    <x-control-no :value="$document->controlNumber()" :href="$documentUrl" />
                                </td>
                                <td>{!! $document->classification ? '<span class="tag">' . e($document->classification) . '</span>' : '<span class="nil">—</span>' !!}</td>
                                <td><x-status :status="$document->status()" /></td>
                                <td>{{ $document->holderLabel() ?: '—' }}</td>
                                <td class="tasks-num">{{ $document->updated_at?->display() ?? '—' }}</td>
                            </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @endif
            </x-panel>
            @endif
        </x-tabs.panel>
        @endif

        {{-- REVIEW: the workflow stepper and external routing --}}
        @unless($isStaffAssigneeOnly)
        <x-tabs.panel name="review" title="Review">
            <x-panel id="task-reviewers" title="Review workflow" description="The review steps in order. Each step starts when the one before it is done.">
                @if(empty($reviewSteps))
                    <x-empty compact icon="workflow" title="No review steps" body="The task's workflow has no reviewers or routings." />
                @else
                <ol class="x-stepper" aria-label="Review steps">
                    @foreach($reviewSteps as $step)
                    <li class="x-stepper__step x-stepper__step--{{ $step['state'] }}" @if($step['state'] === 'current') aria-current="step" @endif>
                        <span class="x-stepper__marker" aria-hidden="true">
                            @if($step['state'] === 'done')
                                <x-icon concept="check" />
                            @elseif($step['state'] === 'returned')
                                <x-icon concept="returned" />
                            @else
                                {{ $step['number'] }}
                            @endif
                        </span>

                        <div class="x-stepper__body">
                            <div class="x-stepper__head">
                                <h3 class="x-stepper__title">Step {{ $step['number'] }}: {{ $step['title'] }}</h3>
                                <span class="x-stepper__state">{{ $step['state_label'] }}</span>
                            </div>

                            @if($step['any_one'])
                            <p class="p1-help">Any one reviewer can complete this step. Once one does, the others are marked Not Applicable.</p>
                            @endif

                            <ul class="x-stepper__people">
                                @foreach($step['reviews'] as $review)
                                <li @class(['x-stepper__person', 'is-me' => $myReview && (int) $myReview->id === (int) $review->id])>
                                    <div class="x-stepper__person-top">
                                        <strong>{{ $review->reviewer->name ?? 'Unknown reviewer' }}</strong>
                                        <x-status :status="$review->status" />
                                    </div>
                                    <p class="x-stepper__meta">{{ $review->workflowStep->step_name ?? 'Internal review' }}</p>

                                    @if($review->received_at)
                                    <p class="x-stepper__meta">Received {{ $review->received_at->displayTime() }}</p>
                                    @endif

                                    @if($review->reviewed_at)
                                    <p class="x-stepper__meta">Reviewed {{ $review->reviewed_at->displayTime() }}</p>
                                    @endif

                                    @if($review->returned_at)
                                    <p class="x-stepper__meta">Returned {{ $review->returned_at->displayTime() }}</p>
                                    @endif

                                    @if($review->remarks)
                                    <p class="x-stepper__remarks">{{ $review->remarks }}</p>
                                    @endif

                                    {{-- ADMINISTRATOR OVERRIDE --}}
                                    @if($isTaskAdmin)
                                    <details class="p1-disclosure">
                                        <summary>Override reviewer status (administrator)</summary>

                                        <form action="{{ route('tasks.reviews.update-status', [$task->id, $review->id]) }}" method="POST" class="review-flow-action"
                                              data-confirm
                                              data-confirm-title="Override this reviewer's status?"
                                              data-confirm-text="{{ ($review->reviewer->name ?? 'The reviewer') }}'s review gets the status you chose. The change and your reason are kept in the task history."
                                              data-confirm-tone="warning"
                                              data-confirm-button="Save override">
                                            @csrf
                                            @method('PUT')

                                            <div class="field">
                                                <label for="review-status-{{ $review->id }}">New status<span class="req" aria-hidden="true">*</span></label>
                                                <select name="status" id="review-status-{{ $review->id }}" required>
                                                    @foreach(['Pending', 'Received', 'Completed', 'Returned', 'Not Applicable'] as $status)
                                                    <option value="{{ $status }}" @selected($review->status === $status)>{{ $status }}</option>
                                                    @endforeach
                                                </select>
                                            </div>

                                            <div class="field">
                                                <label for="review-reason-{{ $review->id }}">Reason<span class="req" aria-hidden="true">*</span></label>
                                                <input type="text" name="remarks" id="review-reason-{{ $review->id }}" placeholder="Why the status is being changed" required>
                                            </div>

                                            <button type="submit" class="btn btn--secondary btn--sm">
                                                <x-icon concept="save" /> Save override
                                            </button>
                                        </form>
                                    </details>
                                    @endif
                                </li>
                                @endforeach

                                @foreach($step['routings'] as $routing)
                                <li class="x-stepper__person">
                                    <div class="x-stepper__person-top">
                                        <strong>
                                            @if($routing->destination_type === 'division')
                                            {{ $routing->destinationDivision->name ?? 'Division unavailable' }}
                                            @else
                                            {{ $routing->destinationOffice->name ?? 'Sector unavailable' }}
                                            @endif
                                        </strong>
                                        <x-status :status="$routing->status" />
                                    </div>
                                    <p class="x-stepper__meta">External routing · {{ $routing->destination_type === 'office' ? 'Sector' : ucfirst($routing->destination_type) }}</p>
                                    @if($routing->dispatched_at)
                                    <p class="x-stepper__meta">Dispatched {{ $routing->dispatched_at->displayTime() }}</p>
                                    @endif
                                    @if($routing->received_at)
                                    <p class="x-stepper__meta">Received {{ $routing->received_at->displayTime() }}{{ $routing->receiving_name ? ' by ' . $routing->receiving_name : '' }}</p>
                                    @endif
                                    @if($routing->receiving_remarks || $routing->remarks)
                                    <p class="x-stepper__remarks">{{ $routing->receiving_remarks ?? $routing->remarks }}</p>
                                    @endif
                                </li>
                                @endforeach
                            </ul>
                        </div>
                    </li>
                    @endforeach
                </ol>
                @endif
            </x-panel>

            {{-- EXTERNAL ROUTING: paper routing updates by the assignees --}}
            @if($task->routings->isNotEmpty())
            <x-panel id="task-routing" title="External routing updates">
                <x-slot:actions>
                    <span class="tasks-panel-count">{{ $task->routings->count() }} {{ \Illuminate\Support\Str::plural('routing record', $task->routings->count()) }}</span>
                </x-slot:actions>

                <div class="routing-flow">
                    @foreach($task->routings->sortBy('review_order')->groupBy('review_order') as $order => $routingGroup)
                    <div class="routing-flow-group">
                        <div class="routing-flow-cards">
                            @foreach($routingGroup as $routing)
                            <div class="routing-flow-card">

                                <div class="routing-flow-card-header">
                                    <span class="routing-flow-type">
                                        {{ $routing->destination_type === 'office' ? 'Sector' : ucfirst($routing->destination_type) }} · Step {{ $stepNumberFor($order) ?? $order }}
                                    </span>

                                    <x-status :status="$routing->status" />
                                </div>

                                <h4>
                                    @if($routing->destination_type === 'division')
                                    {{ $routing->destinationDivision->name ?? 'Division unavailable' }}
                                    @else
                                    {{ $routing->destinationOffice->name ?? 'Sector unavailable' }}
                                    @endif
                                </h4>

                                <div class="routing-flow-details">
                                    <div>
                                        <span>Receiving personnel</span>
                                        <strong>{{ $routing->receiving_name ?? 'Not yet received' }}</strong>
                                    </div>

                                    <div>
                                        <span>Received</span>
                                        <strong class="p1-num">{{ $routing->received_at?->displayTime() ?? '—' }}</strong>
                                    </div>

                                    <div>
                                        <span>Dispatched</span>
                                        <strong class="p1-num">{{ $routing->dispatched_at?->displayTime() ?? '—' }}</strong>
                                    </div>
                                </div>

                                @if($isAssignee && !$isTerminal)
                                <div class="routing-flow-actions">
                                    <details class="p1-disclosure">
                                        <summary>Record paper routing update</summary>

                                        <form action="{{ route('tasks.routings.update-status', [$task->id, $routing->id]) }}" method="POST" class="task-review-status-form"
                                              data-confirm
                                              data-confirm-title="Save this routing update?"
                                              data-confirm-text="The new status and your reason are recorded in the task history."
                                              data-confirm-tone="question"
                                              data-confirm-button="Save routing update">
                                            @csrf
                                            @method('PUT')

                                            <div class="field">
                                                <label for="routing-status-{{ $routing->id }}">New status<span class="req" aria-hidden="true">*</span></label>
                                                <select name="status" id="routing-status-{{ $routing->id }}" required>
                                                    @foreach(['Pending', 'Dispatched', 'Received', 'Completed', 'Returned', 'For Revision', 'On Hold', 'Cancelled'] as $status)
                                                    <option value="{{ $status }}" @selected($routing->status === $status)>{{ $status }}</option>
                                                    @endforeach
                                                </select>
                                            </div>

                                            <div class="field">
                                                <label for="routing-reason-{{ $routing->id }}">Reason<span class="req" aria-hidden="true">*</span></label>
                                                <input type="text" name="remarks" id="routing-reason-{{ $routing->id }}" placeholder="e.g. Paper copy received at the front desk" required>
                                            </div>

                                            <button type="submit" class="btn btn--secondary btn--sm">
                                                <x-icon concept="save" /> Save routing update
                                            </button>
                                        </form>
                                    </details>
                                </div>
                                @elseif(!$isAssignee)
                                <div class="routing-flow-view-only">
                                    Only the assignees can record routing updates.
                                </div>
                                @endif

                            </div>
                            @endforeach
                        </div>
                    </div>
                    @endforeach
                </div>
            </x-panel>
            @endif
        </x-tabs.panel>
        @endunless

        {{-- COMMENTS --}}
        <x-tabs.panel name="comments" title="Comments">
            <x-panel id="task-comments" title="Comments" description="Notes for everyone working on this task. Comments do not change the task's status.">
                @if($comments->isEmpty())
                    <x-empty compact icon="comment" title="No comments yet" body="Write the first comment below, for example a question for the assignee or a note for the reviewers." />
                @else
                <ol class="x-comments">
                    @foreach($comments as $comment)
                    <li class="x-comment">
                        <span class="x-avatar" aria-hidden="true">{{ $initials($comment->user?->name) }}</span>
                        <div>
                            <p class="x-comment__head">
                                <strong>@include('partials.acting-by', ['log' => $comment, 'fallback' => 'Former user'])</strong>
                                @if($comment->created_at)
                                <time datetime="{{ $comment->created_at->toIso8601String() }}">{{ $comment->created_at->displayTime() }}</time>
                                @endif
                            </p>
                            <p class="x-comment__body">{{ $comment->comment }}</p>
                        </div>
                    </li>
                    @endforeach
                </ol>
                @endif

                <form action="{{ route('tasks.comments.store', $task) }}" method="POST" class="tasks-upload" data-print-hide>
                    @csrf
                    <div class="field">
                        <label for="task_comment">Add a comment<span class="req" aria-hidden="true">*</span></label>
                        <textarea name="comment" id="task_comment" rows="3" maxlength="2000" required
                                  aria-describedby="task_comment_help{{ $errors->comment->has('comment') ? ' task_comment_error' : '' }}"
                                  @if($errors->comment->has('comment')) aria-invalid="true" @endif>{{ $errors->comment->any() ? old('comment') : '' }}</textarea>
                        <p class="field-help" id="task_comment_help">Everyone who can open this task can read it. Up to 2,000 characters.</p>
                        @if($errors->comment->has('comment'))
                        <p class="field-error" id="task_comment_error"><x-icon concept="error" /> {{ $errors->comment->first('comment') }}</p>
                        @endif
                    </div>
                    <button type="submit" class="btn btn--primary"><x-icon concept="comment" /> Post comment</button>
                </form>
            </x-panel>
        </x-tabs.panel>

        {{-- HISTORY: one timeline of task activity, reviews and routing, newest first --}}
        @unless($isStaffAssigneeOnly)
        <x-tabs.panel name="history" title="History">
            <x-panel id="task-history" title="History" description="Everything recorded for this task, newest first: status changes, reviews, forwarding, routing and files.">
                <x-slot:actions>
                    <span class="tasks-panel-count">{{ $timeline->count() }} {{ \Illuminate\Support\Str::plural('entry', $timeline->count()) }}</span>
                </x-slot:actions>

                @include('tasks.partials.history-timeline', ['timeline' => $timeline, 'historyVisible' => 8])
            </x-panel>
        </x-tabs.panel>
        @endunless

    </x-tabs>

    {{-- ACTION DIALOGS (opened from the Next step bar) --}}
    @if($canForward)
    <x-modal id="forward-task" title="Forward for review" :description="'Next: ' . $forwardTarget . '.'" :open="$failedDialog === 'forward-task'">
        <form action="{{ route('tasks.submit-for-review', $task->id) }}" method="POST" id="forward-task-form"
              data-confirm
              data-confirm-title="{{ $forwardStep ? 'Forward to Step ' . $forwardStep['number'] . '?' : 'Forward the document?' }}"
              data-confirm-text="Everyone in {{ $forwardStep ? 'Step ' . $forwardStep['number'] . ' (' . $forwardStep['title'] . ')' : $forwardingGroupLabel }} is notified and can act on the document."
              data-confirm-tone="question"
              data-confirm-button="Forward document">
            @csrf
            <input type="hidden" name="_dialog" value="forward-task">
            <div class="field">
                <label for="forwarding_remarks">Forwarding remarks<span class="req" aria-hidden="true">*</span></label>
                <textarea name="remarks" id="forwarding_remarks" rows="3" maxlength="2000" required placeholder="Instructions or notes for the receiving reviewers" @if($failedDialog === 'forward-task') aria-invalid="true" aria-describedby="forwarding_remarks_error" @endif>{{ $failedDialog === 'forward-task' ? old('remarks') : '' }}</textarea>
                @if($failedDialog === 'forward-task')
                <p class="field-error" id="forwarding_remarks_error"><x-icon concept="error" /> {{ $errors->first('remarks') }}</p>
                @endif
            </div>
        </form>
        <x-slot:footer>
            <button type="button" class="btn btn--secondary" data-modal-close>Cancel</button>
            <button type="submit" class="btn btn--primary" form="forward-task-form"><x-icon concept="forward" /> Forward document</button>
        </x-slot:footer>
    </x-modal>
    @endif

    @if($myReview)
    @php
        $reviewActions = array_filter([
            'approve' => [
                'status' => 'Completed',
                'title' => 'Approve your review',
                'description' => 'Your step is marked complete. The task moves on once your step is done; after the last step, the task is completed.',
                'confirmTitle' => 'Approve and complete your review?',
                'confirmText' => 'Your review is marked complete. The task moves on once your step is done (after the last step, the task is completed). You cannot undo this yourself.',
                'tone' => 'question',
                'button' => 'Approve',
                'icon' => 'approve',
                'placeholder' => 'What you checked',
            ],
            'return' => [
                'status' => 'Returned',
                'title' => 'Return with remarks',
                'description' => 'The task goes back to ' . $assigneeName . ' for revision.',
                'confirmTitle' => 'Return this task to the assignee?',
                'confirmText' => 'The task goes back to ' . $assigneeName . ' for revision with your remarks. They must resubmit it before review continues.',
                'tone' => 'warning',
                'button' => 'Return to assignee',
                'icon' => 'returned',
                'placeholder' => 'What needs fixing',
            ],
            'received' => $myReview->status === 'Pending' ? [
                'status' => 'Received',
                'title' => 'Mark as received',
                'description' => 'The assignee sees that you have the document. You can approve or return it later.',
                'confirmTitle' => 'Mark as received?',
                'confirmText' => 'The assignee sees that you have the document. You can complete or return it later.',
                'tone' => 'question',
                'button' => 'Mark as received',
                'icon' => 'received',
                'placeholder' => 'e.g. Received the printed copy',
            ] : null,
        ]);
    @endphp
    @foreach($reviewActions as $actionKey => $reviewAction)
    @php $reviewDialog = 'review-' . $actionKey; @endphp
    <x-modal id="review-{{ $actionKey }}" :title="$reviewAction['title']" :description="$reviewAction['description']" :open="$failedDialog === $reviewDialog">
        <form action="{{ route('tasks.reviews.reviewer-action', [$task->id, $myReview->id]) }}" method="POST" id="review-{{ $actionKey }}-form"
              data-confirm
              data-confirm-title="{{ $reviewAction['confirmTitle'] }}"
              data-confirm-text="{{ $reviewAction['confirmText'] }}"
              data-confirm-tone="{{ $reviewAction['tone'] }}"
              data-confirm-button="{{ $reviewAction['button'] }}">
            @csrf
            @method('PUT')
            <input type="hidden" name="status" value="{{ $reviewAction['status'] }}">
            <input type="hidden" name="_dialog" value="{{ $reviewDialog }}">
            <div class="field">
                <label for="review-{{ $actionKey }}-remarks">Remarks<span class="req" aria-hidden="true">*</span></label>
                <textarea name="remarks" id="review-{{ $actionKey }}-remarks" rows="3" maxlength="2000" required placeholder="{{ $reviewAction['placeholder'] }}" @if($failedDialog === $reviewDialog) aria-invalid="true" aria-describedby="review-{{ $actionKey }}-remarks-error" @endif>{{ $failedDialog === $reviewDialog ? old('remarks') : '' }}</textarea>
                @if($failedDialog === $reviewDialog)
                <p class="field-error" id="review-{{ $actionKey }}-remarks-error"><x-icon concept="error" /> {{ $errors->first('remarks') }}</p>
                @endif
            </div>
        </form>
        <x-slot:footer>
            <button type="button" class="btn btn--secondary" data-modal-close>Cancel</button>
            <button type="submit" class="btn btn--primary" form="review-{{ $actionKey }}-form"><x-icon :concept="$reviewAction['icon']" /> {{ $reviewAction['button'] }}</button>
        </x-slot:footer>
    </x-modal>
    @endforeach
    @endif

    @if($canReassign)
    <x-modal id="reassign-task" title="Reassign primary assignee" :open="$errors->has('new_assignee_id')"
             :description="'The new person becomes the primary assignee. ' . ($task->assignee->name ?? 'The current primary assignee') . ' stays on the task as a co-assignee.'">
        <form action="{{ route('tasks.reassign', $task->id) }}" method="POST" id="reassign-task-form"
              data-confirm
              data-confirm-title="Reassign task?"
              data-confirm-text="The selected person becomes the primary assignee and is notified."
              data-confirm-tone="warning"
              data-confirm-button="Reassign task">
            @csrf
            @method('PATCH')
            <div class="field">
                <label for="new_assignee_id">New primary assignee<span class="req" aria-hidden="true">*</span></label>

                <select name="new_assignee_id" id="new_assignee_id" required data-searchable aria-describedby="newAssigneeScope @error('new_assignee_id') new_assignee_id_error @enderror" @error('new_assignee_id') aria-invalid="true" @enderror>
                    <option value="">Select personnel</option>

                    @foreach($reassignUsers->groupBy(fn ($user) => $user->organizationalUnit->name ?? 'No section') as $unitName => $unitUsers)
                    <optgroup label="{{ $unitName }}">
                        @foreach($unitUsers as $user)
                        <option value="{{ $user->id }}" @selected((string) old('new_assignee_id') === (string) $user->id)>
                            {{ $user->name }}{{ $user->position?->title ? ' — ' . $user->position->title : '' }}
                        </option>
                        @endforeach
                    </optgroup>
                    @endforeach
                </select>

                <p id="newAssigneeScope" class="field-help">
                    @if($reassignScope)
                    Showing active personnel in {{ $reassignScope }}. Type a name to find someone.
                    @else
                    Showing all active personnel. Type a name to find someone.
                    @endif
                </p>

                @error('new_assignee_id')
                <p class="field-error" id="new_assignee_id_error"><x-icon concept="error" /> {{ $message }}</p>
                @enderror
            </div>
        </form>
        <x-slot:footer>
            <button type="button" class="btn btn--secondary" data-modal-close>Cancel</button>
            <button type="submit" class="btn btn--primary" form="reassign-task-form"><x-icon concept="reassign" /> Reassign task</button>
        </x-slot:footer>
    </x-modal>
    @endif

    {{-- ATTACHMENT PREVIEW --}}
    <x-modal id="task-attachment-preview" title="Attachment preview" size="lg">
        <iframe class="tasks-preview-frame" id="taskAttachmentPreviewFrame" src="about:blank" title="Attachment preview"></iframe>
    </x-modal>

    {{-- EDIT TASK --}}
    @if($canEdit)
    <x-modal id="edit-task" title="Edit task" description="Update the task details and assignments. The review workflow already in progress is kept." size="lg" :open="$editHasErrors">
        <form action="{{ route('tasks.update', $task->id) }}" method="POST" id="edit-task-form">
            @csrf
            @method('PUT')

            @php
                $editDescribe = function (string $field, ?string $helpId = null) use ($errors) {
                    $ids = array_filter([$helpId, $errors->has($field) ? 'edit_' . $field . '_error' : null]);
                    $attrs = $ids ? 'aria-describedby="' . e(implode(' ', $ids)) . '"' : '';

                    return $errors->has($field) ? $attrs . ' aria-invalid="true"' : $attrs;
                };
            @endphp

            <div class="field-grid">
                <div class="field">
                    <label for="edit_task_type_id">Task type<span class="req" aria-hidden="true">*</span></label>
                    <select name="task_type_id" id="edit_task_type_id" required data-searchable {!! $editDescribe('task_type_id') !!}>
                        @foreach($taskTypes as $taskType)
                        <option value="{{ $taskType->id }}" data-workflow-name="{{ $taskType->workflowTemplate?->is_active ? $taskType->workflowTemplate->name : '' }}" @selected((string) old('task_type_id', $task->task_type_id) === (string) $taskType->id)>{{ $taskType->title }}</option>
                        @endforeach
                    </select>
                    @error('task_type_id')
                    <p class="field-error" id="edit_task_type_id_error"><x-icon concept="error" /> {{ $message }}</p>
                    @enderror
                </div>

                <div class="field">
                    <label for="edit_workflow_name">Review workflow</label>
                    <input type="text" id="edit_workflow_name" value="{{ $task->workflowTemplate?->name ?? $task->taskType?->workflowTemplate?->name ?? 'No workflow assigned' }}" readonly
                           data-current-type="{{ $task->task_type_id }}" data-current-workflow="{{ $task->workflowTemplate?->name }}">
                </div>

                @php $editKind = old('kind', $task->isGeneral() ? 'general' : 'pap'); @endphp
                <fieldset class="field edit-kind" {!! $editDescribe('kind') !!}>
                    <legend>Kind of task<span class="req" aria-hidden="true">*</span></legend>
                    <label class="check-row"><input type="radio" name="kind" value="general" @checked($editKind === 'general')> <span>General task (no PAP or activity)</span></label>
                    <label class="check-row"><input type="radio" name="kind" value="pap" @checked($editKind === 'pap') @disabled($paps->isEmpty())> <span>PAP-based task</span></label>
                    @error('kind')
                    <p class="field-error" id="edit_kind_error"><x-icon concept="error" /> {{ $message }}</p>
                    @enderror
                </fieldset>

                <div class="field" data-edit-kind-section="pap" @if($editKind === 'general') hidden @endif>
                    <label for="edit_pap_id">PAP<span class="req" aria-hidden="true">*</span></label>
                    <select name="pap_id" id="edit_pap_id" @if($editKind !== 'general') required @endif data-searchable {!! $editDescribe('pap_id') !!}>
                        <option value="">Select a PAP</option>
                        @foreach($paps as $pap)
                        <option value="{{ $pap->id }}" @selected((string) old('pap_id', $task->pap_id) === (string) $pap->id)>{{ $pap->controlNumber() }} · {{ $pap->name }}</option>
                        @endforeach
                    </select>
                    @error('pap_id')
                    <p class="field-error" id="edit_pap_id_error"><x-icon concept="error" /> {{ $message }}</p>
                    @enderror
                </div>

                <div class="field" data-edit-kind-section="pap" @if($editKind === 'general') hidden @endif>
                    <label for="edit_pap_activity_id">Activity</label>
                    <select name="pap_activity_id" id="edit_pap_activity_id" data-searchable {!! $editDescribe('pap_activity_id') !!}>
                        <option value="">No activity (the whole PAP)</option>
                    </select>
                    @error('pap_activity_id')
                    <p class="field-error" id="edit_pap_activity_id_error"><x-icon concept="error" /> {{ $message }}</p>
                    @enderror
                </div>

                <div class="field">
                    <label for="edit_priority">Priority<span class="req" aria-hidden="true">*</span></label>
                    <select name="priority" id="edit_priority" required {!! $editDescribe('priority') !!}>
                        @foreach(['Low', 'Normal', 'High', 'Urgent'] as $priority)
                        <option value="{{ $priority }}" @selected(old('priority', $task->priority) === $priority)>{{ $priority }}</option>
                        @endforeach
                    </select>
                    @error('priority')
                    <p class="field-error" id="edit_priority_error"><x-icon concept="error" /> {{ $message }}</p>
                    @enderror
                </div>

                <div class="field">
                    <label for="edit_start_date">Start date</label>
                    <input type="date" name="start_date" id="edit_start_date" value="{{ old('start_date', $task->start_date?->format('Y-m-d')) }}" {!! $editDescribe('start_date') !!}>
                    @error('start_date')
                    <p class="field-error" id="edit_start_date_error"><x-icon concept="error" /> {{ $message }}</p>
                    @enderror
                </div>

                <div class="field">
                    <label for="edit_due_date">Due date</label>
                    <input type="date" name="due_date" id="edit_due_date" value="{{ old('due_date', $task->due_date?->format('Y-m-d')) }}" {!! $editDescribe('due_date') !!}>
                    @error('due_date')
                    <p class="field-error" id="edit_due_date_error"><x-icon concept="error" /> {{ $message }}</p>
                    @enderror
                </div>
            </div>

            <div class="field tasks-form__full">
                <label for="edit_description">Description</label>
                <textarea name="description" id="edit_description" rows="4" {!! $editDescribe('description') !!}>{{ old('description', $task->description) }}</textarea>
                @error('description')
                <p class="field-error" id="edit_description_error"><x-icon concept="error" /> {{ $message }}</p>
                @enderror
            </div>

            <div class="field-grid tasks-form__full">
                <div class="field">
                    <label for="edit_assigned_users">Assigned personnel<span class="req" aria-hidden="true">*</span></label>
                    {{-- Live search (lookup.users) when allowed: the list then
                         holds only the people already chosen. --}}
                    <select name="assigned_users[]" id="edit_assigned_users" multiple required size="7"
                            @if($searchUsersRemotely) data-remote="{{ route('lookup.users') }}" @else data-searchable @endif
                            {!! $editDescribe('assigned_users', 'edit_assigned_users_help') !!}>
                        @php $selectedUsers = array_map('strval', (array) old('assigned_users', $task->assignments->pluck('user_id')->all())); @endphp
                        @foreach($users as $user)
                        <option value="{{ $user->id }}" @selected(in_array((string) $user->id, $selectedUsers, true))>{{ $user->name }}</option>
                        @endforeach
                    </select>
                    <p class="field-help" id="edit_assigned_users_help">Everyone who works on this task. Type a name to add a person; you can add more than one.</p>
                    @if($errors->has('assigned_users') || $errors->has('assigned_users.*'))
                    <p class="field-error" id="edit_assigned_users_error"><x-icon concept="error" /> {{ $errors->first('assigned_users') ?: $errors->first('assigned_users.*') }}</p>
                    @endif
                </div>

                <div class="field">
                    <label for="edit_primary_assignee_id">Primary assignee<span class="req" aria-hidden="true">*</span></label>
                    <select name="primary_assignee_id" id="edit_primary_assignee_id" required
                            @if($searchUsersRemotely) data-remote="{{ route('lookup.users') }}" @else data-searchable @endif
                            aria-describedby="edit_primary_assignee_help{{ $errors->has('primary_assignee_id') ? ' edit_primary_assignee_id_error' : '' }}"
                            @error('primary_assignee_id') aria-invalid="true" @enderror>
                        @foreach($users as $user)
                        <option value="{{ $user->id }}" @selected((string) old('primary_assignee_id', $task->assigned_to) === (string) $user->id)>{{ $user->name }}</option>
                        @endforeach
                    </select>
                    <p class="field-help" id="edit_primary_assignee_help">Must also be one of the assigned personnel. Type a name to find them.</p>
                    @error('primary_assignee_id')
                    <p class="field-error" id="edit_primary_assignee_id_error"><x-icon concept="error" /> {{ $message }}</p>
                    @enderror
                </div>
            </div>
        </form>

        <x-slot:footer>
            <button type="button" class="btn btn--secondary" data-modal-close>Cancel</button>
            <button type="submit" class="btn btn--primary" form="edit-task-form"><x-icon concept="save" /> Save changes</button>
        </x-slot:footer>
    </x-modal>
    @endif

</div>

@php
    $activitiesByPap = $canEdit
        ? $paps->mapWithKeys(fn ($pap) => [
            $pap->id => $pap->activities->map(fn ($activity) => ['id' => $activity->id, 'title' => $activity->title])->values(),
        ])
        : collect();

    $qrPrint = [
        'controlNo' => $taskHeader['controlNo'],
        'title' => $task->title,
    ];
@endphp

@push('scripts')
<script>
(function () {
    // Next step bar, pinned to the bottom on phones: the secondary actions
    // fold under "More actions" so the bar stays small. Without this script
    // every action simply shows.
    var nextStep = document.querySelector('[data-next-step]');
    var moreButton = nextStep ? nextStep.querySelector('[data-next-step-more]') : null;

    if (moreButton) {
        var moreLabel = moreButton.querySelector('[data-next-step-more-label]');
        moreButton.hidden = false;
        nextStep.classList.add('is-collapsible');

        moreButton.addEventListener('click', function () {
            var open = moreButton.getAttribute('aria-expanded') !== 'true';
            moreButton.setAttribute('aria-expanded', open ? 'true' : 'false');
            nextStep.classList.toggle('is-expanded', open);
            if (moreLabel) moreLabel.textContent = open ? 'Fewer actions' : 'More actions';
        });
    }

    // History: reveal or collapse entries older than the latest few.
    var toggle = document.getElementById('taskTimelineToggle');

    if (toggle) {
        toggle.addEventListener('click', function () {
            var expanded = toggle.getAttribute('aria-expanded') === 'true';

            document.querySelectorAll('#taskTimeline [data-older]').forEach(function (item) {
                item.hidden = expanded;
            });

            toggle.setAttribute('aria-expanded', expanded ? 'false' : 'true');
            toggle.textContent = expanded ? toggle.dataset.more : toggle.dataset.less;
        });
    }

    // Attachment preview: the modal opens through data-modal-open; load the
    // file into the frame and name it in the title.
    var previewFrame = document.getElementById('taskAttachmentPreviewFrame');
    var previewTitle = document.getElementById('task-attachment-preview-title');

    document.addEventListener('click', function (event) {
        var opener = event.target.closest('[data-preview-url]');

        if (!opener || !previewFrame) {
            return;
        }

        var name = opener.getAttribute('data-preview-name') || 'Attachment preview';

        if (previewTitle) {
            previewTitle.textContent = name;
        }

        previewFrame.setAttribute('title', 'Preview of ' + name);
        previewFrame.src = opener.getAttribute('data-preview-url');
    });

    var previewDialog = document.getElementById('task-attachment-preview');

    if (previewDialog && previewFrame) {
        previewDialog.addEventListener('close', function () {
            previewFrame.src = 'about:blank';
        });
    }

    // Liaison QR code: print it on its own page.
    var qrButton = document.getElementById('taskQrPrint');
    var qrStatus = document.getElementById('taskQrStatus');
    var qrInfo = {{ \Illuminate\Support\Js::from($qrPrint) }};

    function setQrStatus(message) {
        if (qrStatus) {
            qrStatus.textContent = message;
        }
    }

    function escapeHtml(value) {
        return String(value).replace(/[&<>"']/g, function (ch) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch];
        });
    }

    if (qrButton) {
        qrButton.addEventListener('click', function () {
            setQrStatus('');

            var qrImage = document.querySelector('#taskQrPrintArea img');

            if (!qrImage || !qrImage.complete || qrImage.naturalWidth === 0) {
                setQrStatus('The QR code is not ready to print yet. Try again in a moment.');
                return;
            }

            var printWindow = window.open('', '_blank', 'width=600,height=700');

            if (!printWindow) {
                setQrStatus('Allow pop-ups for this site to print the QR code.');
                return;
            }

            printWindow.document.write(
                '<!DOCTYPE html><html><head><meta charset="utf-8"><title>' + escapeHtml(qrInfo.controlNo) + ' QR code</title>' +
                '<style>body{font-family:Arial,sans-serif;text-align:center;padding:40px;color:#153b2a}' +
                '.code{font-family:"Courier New",monospace;font-size:14px;letter-spacing:.04em;margin:0 0 6px}' +
                'h2{font-size:20px;margin:0 0 8px}p{font-size:12px;color:#555;margin-bottom:20px}img{width:280px;height:280px}' +
                '@media print{@page{size:A5 portrait;margin:15mm}}</style></head><body>' +
                '<p class="code">' + escapeHtml(qrInfo.controlNo) + '</p>' +
                '<h2>' + escapeHtml(qrInfo.title) + '</h2>' +
                '<p>Scan this QR code to open the task\'s liaison officer page.</p>' +
                '<img src="' + qrImage.src + '" alt="Task QR code"></body></html>'
            );

            printWindow.document.close();

            printWindow.onload = function () {
                printWindow.focus();
                printWindow.print();
                printWindow.onafterprint = function () {
                    printWindow.close();
                };
            };

            setQrStatus('QR code opened in a print window.');
        });
    }

    // Edit task: activities follow the PAP, the workflow follows the type.
    var papSelect = document.getElementById('edit_pap_id');
    var activitySelect = document.getElementById('edit_pap_activity_id');
    var taskTypeSelect = document.getElementById('edit_task_type_id');
    var workflowName = document.getElementById('edit_workflow_name');

    if (papSelect && activitySelect && taskTypeSelect && workflowName) {
        var papActivities = {{ \Illuminate\Support\Js::from($activitiesByPap) }};
        var selectedActivity = {{ \Illuminate\Support\Js::from((string) old('pap_activity_id', $task->pap_activity_id)) }};

        var loadActivities = function (papId, selectedId) {
            activitySelect.innerHTML = '';

            var none = document.createElement('option');
            none.value = '';
            none.textContent = 'No activity (the whole PAP)';
            activitySelect.appendChild(none);

            (papActivities[papId] || []).forEach(function (activity) {
                var option = document.createElement('option');
                option.value = activity.id;
                option.textContent = activity.title;
                option.selected = String(activity.id) === String(selectedId);
                activitySelect.appendChild(option);
            });
        };

        var updateWorkflowDisplay = function () {
            var option = taskTypeSelect.options[taskTypeSelect.selectedIndex];
            // A type without a workflow keeps the task's own workflow when unchanged.
            var current = workflowName.getAttribute('data-current-workflow');
            var sameType = option && option.value === workflowName.getAttribute('data-current-type');
            var name = option ? option.getAttribute('data-workflow-name') : '';
            workflowName.value = name || (sameType && current) || 'No workflow assigned';
        };

        // General task: hide and clear the PAP fields (the server clears them too).
        var applyEditKind = function () {
            var checked = document.querySelector('#edit-task-form input[name="kind"]:checked');
            var isPap = !checked || checked.value === 'pap';

            document.querySelectorAll('#edit-task-form [data-edit-kind-section="pap"]').forEach(function (section) {
                section.hidden = !isPap;
            });
            papSelect.required = isPap;
            papSelect.disabled = !isPap;
            activitySelect.disabled = !isPap;
        };

        document.querySelectorAll('#edit-task-form input[name="kind"]').forEach(function (radio) {
            radio.addEventListener('change', applyEditKind);
        });
        applyEditKind();

        taskTypeSelect.addEventListener('change', updateWorkflowDisplay);
        papSelect.addEventListener('change', function () {
            loadActivities(papSelect.value, '');
        });

        updateWorkflowDisplay();
        loadActivities(papSelect.value, selectedActivity);
    }
})();
</script>
@endpush

@endsection
