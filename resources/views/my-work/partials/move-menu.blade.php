{{--
    Keyboard alternative to drag. $id, $columnKey, $columns, $label
    Optional $allowed (official tasks): only these column keys are offered.
    An empty $allowed means no move is possible here, so link to the task.
--}}
@php
    $targets = collect($columns)->except($columnKey);
    if (isset($allowed)) {
        $targets = $targets->only($allowed);
    }
@endphp
@if($targets->isEmpty() && isset($taskUrl))
    <a href="{{ $taskUrl }}" class="mw-move__btn" aria-label="Open task {{ $label }}">Open task</a>
@elseif($targets->isNotEmpty())
    <details class="mw-move" data-mw-move>
        <summary id="mw-move-{{ $id }}" class="mw-move__btn" aria-label="Move {{ $label }} to another column">
            Move to <x-icon concept="expand" />
        </summary>
        <div class="mw-move__menu">
            @foreach($targets as $key => $columnLabel)
                <button type="button" class="mw-move__item" data-mw-move-to="{{ $key }}">{{ $columnLabel }}</button>
            @endforeach
        </div>
    </details>
@endif
