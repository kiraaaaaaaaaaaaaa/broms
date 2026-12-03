{{-- Board view. Personal cards move freely; official tasks follow the workflow. --}}
<p class="mw-board-msg" data-mw-board-msg role="alert" hidden></p>

<p class="mw-board-help">
    Drag a card, or use <strong>Move to</strong> on the card. Official tasks can only be started (Pending to In Progress) or sent for review from here.
</p>

<div class="mw-board" data-mw-board>
    @foreach($mw['board'] as $columnKey => $column)
        @php $total = count($column['tasks']) + count($column['items']); @endphp
        <section class="mw-col" data-column="{{ $columnKey }}" aria-labelledby="mw-col-{{ $columnKey }}">
            <header class="mw-col__head">
                <h3 id="mw-col-{{ $columnKey }}">{{ $column['label'] }}</h3>
                <span class="mw-num mw-count" data-mw-col-count>{{ $total }}</span>
            </header>

            <ol class="mw-col__list" data-mw-dropzone data-column="{{ $columnKey }}" aria-labelledby="mw-col-{{ $columnKey }}">
                @foreach($column['tasks'] as $task)
                    @include('my-work.partials.board-task', ['task' => $task, 'columnKey' => $columnKey, 'columns' => $mw['columns']])
                @endforeach
                @foreach($column['items'] as $item)
                    @include('my-work.partials.board-todo', ['item' => $item, 'columnKey' => $columnKey, 'columns' => $mw['columns']])
                @endforeach
            </ol>

            <p class="mw-col__empty" data-mw-col-empty @if($total > 0) hidden @endif>No cards</p>
        </section>
    @endforeach
</div>

@if($mw['onHold']->isNotEmpty())
    <p class="mw-board-foot">
        On hold, not shown on the board:
        @foreach($mw['onHold'] as $task)
            <a href="{{ route('tasks.show', $task->id) }}" class="mw-chip">{{ \App\Http\Controllers\MyWorkController::taskControlNo($task) }}</a>
        @endforeach
    </p>
@endif
