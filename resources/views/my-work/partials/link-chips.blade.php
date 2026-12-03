{{--
    Control-number chips for a personal item's links. $item

    A chip links only when the viewer can open the record: the task through
    WorkflowProgressService::canOpenTask (a task reassigned away may no
    longer be open to them), the document through DocumentPolicy::view, or
    else the logbook it belongs to, searched for its control number. A
    record the viewer cannot open is shown as text with "No access".
--}}
@php
    $viewer = auth()->user();

    $taskChip = null;
    if ($item->task) {
        $taskChip = [
            'code' => \App\Http\Controllers\MyWorkController::taskControlNo($item->task),
            'title' => $item->task->title,
            'url' => $viewer && app(\App\Services\WorkflowProgressService::class)->canOpenTask($viewer, $item->task)
                ? route('tasks.show', $item->task_id)
                : null,
        ];
    }

    $documentChip = null;
    if ($item->document) {
        $code = \App\Http\Controllers\MyWorkController::documentControlNo($item->document);
        $url = null;

        if ($viewer?->can('view', $item->document)) {
            $url = route('documents.show', $item->document);
        } elseif ($viewer?->can('documents.view')) {
            $url = route('documents.index', array_filter([
                'classification' => in_array($item->document->classification, \App\Models\Document::CLASSIFICATIONS, true)
                    ? $item->document->classification
                    : null,
                'search' => $item->document->document_code ?: $item->document->title,
            ]));
        }

        $documentChip = ['code' => $code, 'title' => $item->document->title, 'url' => $url];
    }
@endphp
@foreach(array_filter([$taskChip, $documentChip]) as $chip)
    @if($chip['url'])
        <a href="{{ $chip['url'] }}" class="mw-chip" title="{{ $chip['title'] }}">
            <x-icon concept="link" />
            {{ $chip['code'] }}
        </a>
    @else
        <span class="mw-chip mw-chip--locked" title="{{ $chip['title'] }}">
            <x-icon concept="lock" />
            {{ $chip['code'] }}
            <span class="mw-chip__note">No access</span>
        </span>
    @endif
@endforeach
