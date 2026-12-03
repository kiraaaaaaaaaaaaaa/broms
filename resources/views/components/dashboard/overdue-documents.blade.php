@props([
    'counts' => [],
])

{{--
    <x-dashboard.overdue-documents :counts="$overdueDocuments" />

    Overdue documents the viewer can open, one link per logbook:
    /documents?classification=Incoming&status=overdue (link contract).
    $counts comes from DashboardMetrics::overdueDocumentsByClassification,
    which is empty without documents.view, so nothing links to a 403.
--}}
@if(!empty($counts))
<ul {{ $attributes->class(['dash-inline-links']) }}>
    @foreach($counts as $classification => $count)
        <li>
            <a href="{{ route('documents.index', ['classification' => $classification, 'status' => 'overdue']) }}">
                {{ number_format($count) }} {{ strtolower($classification) }}
            </a>
        </li>
    @endforeach
</ul>
@endif
