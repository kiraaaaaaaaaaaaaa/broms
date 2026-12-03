{{--
    The My Work region (re-rendered by GET my-work with X-My-Work-Partial).
    $mw: MyWorkController::workspaceData()
--}}
@php
    $view = $mw['view'];
    $counts = $mw['counts'];
    $views = ['todo' => 'To-do', 'board' => 'Board', 'notes' => 'Notes'];
    // Keep no-JS links on the page the workspace is shown on.
    $base = (request()->routeIs('dashboard') || request()->header('X-My-Work-Base') === 'dashboard')
        ? route('dashboard')
        : route('my-work.index');
@endphp

{{-- Attention strip --}}
<nav class="mw-strip" aria-label="Needs attention">
    <a href="{{ $base }}?view=todo#mw-group-returned"
       class="mw-strip__link {{ $counts['returned'] > 0 ? 'is-alert' : '' }}"
       data-mw-jump="todo" data-mw-target="mw-group-returned">
        Returned to me <span class="mw-num">{{ $counts['returned'] }}</span>
    </a>

    @if($counts['overdue'] > 0)
        <a href="{{ $base }}?view=todo#mw-group-today"
           class="mw-strip__link is-alert"
           data-mw-jump="todo" data-mw-target="mw-group-today">
            Overdue <span class="mw-num">{{ $counts['overdue'] }}</span>
        </a>
    @endif

    <a href="{{ $base }}?view=todo#mw-group-today"
       class="mw-strip__link"
       data-mw-jump="todo" data-mw-target="mw-group-today">
        Due this week <span class="mw-num">{{ $counts['dueThisWeek'] }}</span>
    </a>

    <span class="mw-strip__private">
        <x-icon concept="lock" />
        Only you can see your to-dos and notes.
    </span>
</nav>

{{-- View switcher --}}
<div class="mw-tabs" role="tablist" aria-label="My Work view">
    @foreach($views as $key => $label)
        <a href="{{ $base }}?view={{ $key }}"
           id="mw-tab-{{ $key }}"
           class="mw-tab"
           role="tab"
           data-mw-tab="{{ $key }}"
           aria-controls="mw-panel-{{ $key }}"
           aria-selected="{{ $view === $key ? 'true' : 'false' }}"
           tabindex="{{ $view === $key ? '0' : '-1' }}">{{ $label }}</a>
    @endforeach
</div>

{{-- TO-DO --}}
<section id="mw-panel-todo" class="mw-panel" role="tabpanel" aria-labelledby="mw-tab-todo" data-mw-panel="todo" @if($view !== 'todo') hidden @endif>
    @include('my-work.partials.quick-add', ['type' => 'todo', 'key' => 'todo', 'placeholder' => 'Add a to-do and press Enter'])
    @include('my-work.partials.todo-list', ['mw' => $mw])
</section>

{{-- BOARD --}}
<section id="mw-panel-board" class="mw-panel" role="tabpanel" aria-labelledby="mw-tab-board" data-mw-panel="board" @if($view !== 'board') hidden @endif>
    @include('my-work.partials.quick-add', ['type' => 'todo', 'key' => 'board', 'placeholder' => 'Add a card to Pending and press Enter'])
    @include('my-work.partials.board', ['mw' => $mw])
</section>

{{-- NOTES --}}
<section id="mw-panel-notes" class="mw-panel" role="tabpanel" aria-labelledby="mw-tab-notes" data-mw-panel="notes" @if($view !== 'notes') hidden @endif>
    @include('my-work.partials.quick-add', ['type' => 'note', 'key' => 'notes', 'placeholder' => 'Write a note and press Enter'])
    @include('my-work.partials.notes', ['mw' => $mw])
</section>
