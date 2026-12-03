@props([
    'id' => null,
    'code' => null,
    'copy' => true,
    'general' => false,
])

{{--
    <x-dashboard.pap-code :id="$task->pap_id" :code="$task->pap?->pap_code" />

    A PAP code linked to paps.show only when the viewer may open it
    (paps.view and PapScope::canView, via DashboardMetrics::canViewPap);
    otherwise plain text. Blank codes render "—". Pass :copy="false" inside
    another link. Pass :general="$task->isGeneral()" to show the General
    badge for a task with no PAP.
--}}
@php
    $viewer = auth()->user();
    $href = $viewer && filled($code) && app(\App\Services\DashboardMetrics::class)->canViewPap($viewer, $id)
        ? route('paps.show', $id)
        : null;
@endphp
@if($general && blank($code))
<x-general-badge />
@else
<x-control-no :value="$code" :href="$href" :copy="$copy" label="PAP code" {{ $attributes }} />
@endif
