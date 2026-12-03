{{--
    Who did a logged action, for history lists:

        @include('partials.acting-by', ['log' => $entry])
        @include('partials.acting-by', ['log' => $entry, 'fallback' => 'System'])

    Prints the person's name, or for a row written while an administrator
    was acting as them (acting_by, App\Models\Concerns\RecordsActingBy):
    "Aida Admin (acting as Jamal Usman)". Eager-load actingBy:id,name.
--}}
@php
    $actingByName = ($log->acting_by ?? null) ? $log->actingBy?->name : null;
    $actingFor = $log->user?->name ?? ($fallback ?? 'Deleted user');
@endphp
@if($actingByName)<span class="acting-by">{{ $actingByName }} <span class="acting-by__note">(acting as {{ $actingFor }})</span></span>@else{{ $actingFor }}@endif
