{{-- Personal to-do row (tickable). $item --}}
@php
    $done = $item->isDone();
@endphp
<li class="mw-row mw-row--todo {{ $done ? 'is-done' : '' }}" data-kind="todo" data-id="{{ $item->id }}">
    <form method="POST" action="{{ route('my-work.items.toggle', $item->id) }}" class="mw-inline-form" data-mw-toggle>
        @csrf
        @method('PATCH')
        <button type="submit"
                id="mw-check-{{ $item->id }}"
                class="mw-check"
                role="checkbox"
                aria-checked="{{ $done ? 'true' : 'false' }}"
                aria-label="{{ $done ? 'Mark not done' : 'Mark done' }}: {{ \Illuminate\Support\Str::limit($item->body, 60) }}">
            <x-icon concept="check" />
        </button>
    </form>

    <div class="mw-row__main" data-mw-view>
        <span class="mw-row__body">{{ $item->body }}</span>
        <div class="mw-row__meta">
            <span class="mw-meta-item mw-meta-item--personal">Personal</span>
            @include('my-work.partials.due', ['due' => $item->due_date, 'done' => $done])
            @include('my-work.partials.link-chips', ['item' => $item])
            @if($done && $item->done_at)
                <span class="mw-meta-item">Done {{ $item->done_at->display() }}</span>
            @endif
        </div>
    </div>

    {{-- Inline edit (shown by my-work.js) --}}
    <form method="POST" action="{{ route('my-work.items.update', $item->id) }}" class="mw-row__edit" data-mw-edit-form hidden>
        @csrf
        @method('PATCH')
        <label for="mw-edit-body-{{ $item->id }}" class="mw-sr">To-do text</label>
        <input type="text" id="mw-edit-body-{{ $item->id }}" name="body" value="{{ $item->body }}" maxlength="500" required class="mw-add__input">
        <label for="mw-edit-due-{{ $item->id }}" class="mw-add__due-label">Due</label>
        <input type="date" id="mw-edit-due-{{ $item->id }}" name="due_date" value="{{ $item->due_date?->toDateString() }}" class="mw-add__date">
        <button type="submit" class="mw-btn">Save</button>
        <button type="button" class="mw-link-btn" data-mw-edit-cancel>Cancel</button>
    </form>

    <div class="mw-row__actions">
        <button type="button" class="mw-icon-btn" id="mw-edit-{{ $item->id }}" data-mw-edit aria-label="Edit to-do" title="Edit">
            <x-icon concept="edit" />
        </button>
        <form method="POST" action="{{ route('my-work.items.destroy', $item->id) }}" class="mw-inline-form" data-mw-delete>
            @csrf
            @method('DELETE')
            <button type="submit" class="mw-icon-btn" aria-label="Delete to-do" title="Delete">
                <x-icon concept="delete" />
            </button>
        </form>
    </div>
</li>
