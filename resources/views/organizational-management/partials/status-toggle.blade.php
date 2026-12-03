{{--
    Activate / Deactivate control for a configuration record row.

    @include('organizational-management.partials.status-toggle', [
        'action'   => route('fund-sources.toggle-status', $fundSource),
        'method'   => 'POST',                  // or PATCH
        'active'   => $fundSource->is_active,
        'name'     => $fundSource->name,       // read out in labels
        'effect'   => 'It will no longer be offered when PAPs are set up.',
        'activateEffect' => 'It will be offered again when PAPs are set up.', // optional
    ])

    Both directions ask first (public/js/dialog.js, data-confirm):
    deactivating goes through <x-confirm> (warning tone), which says what
    will happen; activating asks a short question. Without JavaScript the
    button submits directly (the route is permission-checked).
--}}
@php
    $method = strtoupper($method ?? 'POST');
@endphp
@if($active)
    <x-confirm :action="$action"
               :method="$method"
               label="Deactivate"
               icon="deactivate"
               tone="secondary"
               :confirm-label="'Confirm: deactivate ' . $name"
               :description="$effect ?? null" />
@else
    <form method="POST" action="{{ $action }}" class="inline-form"
          data-confirm
          data-confirm-title="Activate {{ $name }}?"
          data-confirm-text="{{ $activateEffect ?? 'It can be chosen again in lists and forms.' }}"
          data-confirm-tone="question"
          data-confirm-button="Activate">
        @csrf
        @if($method !== 'POST')
            @method($method)
        @endif
        <button type="submit" class="btn btn--secondary btn--sm">
            <x-icon concept="activate" /> Activate<span class="visually-hidden"> {{ $name }}</span>
        </button>
    </form>
@endif
