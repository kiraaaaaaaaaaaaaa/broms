<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Routing Slip {{ $document->controlNumber() }} | {{ config('bro360.brand.short') }}</title>
    <link rel="stylesheet" href="{{ asset('vendor/public-sans/public-sans.css') }}?v={{ @filemtime(public_path('vendor/public-sans/public-sans.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/documents.css') }}?v={{ @filemtime(public_path('css/documents.css')) }}">
    <style>@page { size: A5 portrait; margin: 10mm; }</style>
    <script src="{{ asset('js/documents.js') }}?v={{ @filemtime(public_path('js/documents.js')) }}" defer></script>
</head>
<body class="slip-body">

<div class="slip-toolbar">
    <a href="{{ route('documents.show', $document) }}" class="slip-back">Back to {{ $document->controlNumber() }}</a>
    <button type="button" class="slip-print" data-print>Print slip (A5)</button>
</div>

<main class="slip" aria-label="Document routing slip">
    <header class="slip-head">
        <div>
            <p class="slip-org">Bangsamoro Revenue Office</p>
            <h1 class="slip-title">Document Routing Slip</h1>
            <p class="slip-sub">{{ $document->classification ?? 'Document' }} · {{ $document->category->name ?? 'Uncategorized' }}</p>
        </div>
        <figure class="slip-qr">
            <img src="{{ $qrDataUri }}" alt="QR code linking to the tracking page of {{ $document->controlNumber() }}" width="110" height="110">
            <figcaption>Scan to track</figcaption>
        </figure>
    </header>

    <div class="slip-control">
        <span class="slip-label">Control no.</span>
        <span class="slip-control-no">{{ $document->controlNumber() }}</span>
    </div>

    <table class="slip-fields">
        <tbody>
            <tr>
                <th scope="row">Subject</th>
                <td><div class="slip-subject">{{ $document->displaySubject() }}</div></td>
            </tr>
            @if($document->classification === 'Outgoing')
            <tr>
                <th scope="row">To</th>
                <td>{{ $document->recipient ?: '—' }}</td>
            </tr>
            <tr>
                <th scope="row">From</th>
                <td>{{ $document->ownerLabel() }}</td>
            </tr>
            @else
            <tr>
                <th scope="row">From</th>
                <td>{{ $document->sender ?: $document->ownerLabel() }}</td>
            </tr>
            <tr>
                <th scope="row">Received by</th>
                <td>{{ $document->ownerLabel() }}</td>
            </tr>
            @endif
            <tr>
                <th scope="row">Reference no.</th>
                <td>{{ $document->document_number ?: '—' }}</td>
            </tr>
            <tr>
                <th scope="row">{{ $document->classification === 'Incoming' ? 'Date received' : 'Date registered' }}</th>
                @php
                    $loggedAt = $document->created_at;
                    $receivedOn = $document->date_received ?? $loggedAt;
                    $backDated = $document->date_received && $loggedAt && ! $document->date_received->isSameDay($loggedAt);
                @endphp
                <td>{{ $receivedOn?->format('d M Y') }}@if($backDated) (logged {{ $loggedAt->format('d M, g:i A') }})@elseif($loggedAt), {{ $loggedAt->format('g:i A') }}@endif · {{ \App\Models\DocumentRouting::initials($document->uploader) }}</td>
            </tr>
        </tbody>
    </table>

    <table class="slip-routing">
        <caption>Routing</caption>
        <thead>
            <tr>
                <th scope="col" class="slip-col-to">To</th>
                <th scope="col" class="slip-col-action">Action</th>
                <th scope="col" class="slip-col-dt">Date / time received</th>
                <th scope="col" class="slip-col-init">Initials</th>
            </tr>
        </thead>
        <tbody>
            @for($i = 0; $i < $blankRows; $i++)
            <tr><td>&nbsp;</td><td></td><td></td><td></td></tr>
            @endfor
        </tbody>
    </table>

    <p class="slip-legend">
        Action: <b>I</b> For information · <b>A</b> For action · <b>S</b> For signature · <b>C</b> For comment · <b>F</b> For filing
    </p>

    <footer class="slip-foot">
        <span>Track online: {{ $detailUrl }}</span>
        <span>Printed {{ now()->format('d M Y, g:i A') }}</span>
    </footer>
</main>

</body>
</html>
