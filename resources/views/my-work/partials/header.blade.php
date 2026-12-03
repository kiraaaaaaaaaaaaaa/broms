{{--
    My Work page header. $mw (MyWorkController::workspaceData), optional
    $pendingReviewCount (staff dashboard). Used by my-work/index and
    dashboards/staff, which is the same page for Staff.
--}}
@php
    $pendingReviewCount = (int) ($pendingReviewCount ?? 0);
    $context = array_filter([
        $mw['fiscalYear'] ? 'FY ' . $mw['fiscalYear'] : null,
        $mw['division'] ?? null,
        $mw['section'] ?? null,
    ]);
@endphp
<x-page-header
    title="Tasks, to-dos and notes"
    description="Official tasks assigned to you, next to the to-dos and notes only you can see."
    class="mw-header">
    @if($context || $pendingReviewCount > 0)
    <x-slot:meta>
        <ul class="page-meta">
            @foreach($context as $fact)
                <li>{{ $fact }}</li>
            @endforeach
            @if($pendingReviewCount > 0 && \Illuminate\Support\Facades\Route::has('my-work.reviews'))
                <li>
                    <a href="{{ route('my-work.reviews') }}">
                        <strong>{{ $pendingReviewCount }}</strong> {{ \Illuminate\Support\Str::plural('task', $pendingReviewCount) }} waiting on your review
                    </a>
                </li>
            @endif
        </ul>
    </x-slot:meta>
    @endif
</x-page-header>
