{{--
    My Work shell: status line + the swappable workspace region.
    Expects $mw from MyWorkController::workspaceData().
    Used by my-work/index.blade.php and dashboards/staff.blade.php.
--}}
@push('styles')
    <link rel="stylesheet" href="{{ asset('css/my-work.css') }}?v={{ @filemtime(public_path('css/my-work.css')) }}">
@endpush

<div class="mw"
     data-my-work
     data-refresh-url="{{ route('my-work.index') }}"
     data-view-url="{{ route('my-work.view') }}"
     data-reorder-url="{{ route('my-work.reorder') }}">

    {{-- Always-rendered live region: screen readers miss text in a region
         that was display:none a moment earlier, so the visible status line
         below is not the live region itself. --}}
    <span class="mw-sr" role="status" aria-live="polite" data-mw-live>{{ session('my_work_status') }}</span>

    {{-- Status line for adds, deletes (with Undo) and moves --}}
    <div class="mw-toast" data-mw-toast
         @unless(session('my_work_status')) hidden @endunless>
        <span data-mw-toast-text>{{ session('my_work_status') }}</span>

        @if(session('my_work_restore_url'))
            <form method="POST" action="{{ session('my_work_restore_url') }}" class="mw-inline-form">
                @csrf
                <button type="submit" class="mw-link-btn">Undo</button>
            </form>
        @endif

        <button type="button" class="mw-link-btn" data-mw-undo hidden>Undo</button>
    </div>

    <div class="mw-region" data-mw-region>
        @include('my-work.partials.workspace', ['mw' => $mw])
    </div>
</div>

@push('scripts')
    <script src="{{ asset('js/my-work.js') }}?v={{ @filemtime(public_path('js/my-work.js')) }}" defer></script>
@endpush
