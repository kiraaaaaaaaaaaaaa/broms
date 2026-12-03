{{-- Personal card. $item, $columnKey, $columns --}}
<li class="mw-card mw-card--todo {{ $item->isDone() ? 'is-done' : '' }}"
    draggable="true"
    data-kind="todo"
    data-id="{{ $item->id }}"
    data-column="{{ $columnKey }}">
    <div class="mw-card__top">
        <span class="mw-meta-item mw-meta-item--personal">Personal</span>
    </div>

    <p class="mw-card__body">{{ $item->body }}</p>

    <div class="mw-card__foot">
        @include('my-work.partials.due', ['due' => $item->due_date, 'done' => $item->isDone()])
        @include('my-work.partials.link-chips', ['item' => $item])
        @include('my-work.partials.move-menu', ['id' => 'todo-' . $item->id, 'columnKey' => $columnKey, 'columns' => $columns, 'label' => \Illuminate\Support\Str::limit($item->body, 40)])
    </div>
</li>
