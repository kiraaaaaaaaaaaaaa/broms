@php
// "Act as" banner here too (App\Services\Impersonation): this page is
// signed in but does not use layouts/app.
$liaisonActingAs = rescue(fn () => \App\Services\Impersonation::banner(auth()->user()), null, false);
@endphp
<!DOCTYPE html>
<html lang="en" data-theme="{{ $uiTheme ?? 'light' }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $liaisonActingAs ? '[Acting as] ' : '' }}External routing | {{ config('bro360.brand.short') }}</title>
    @if($liaisonActingAs)
    {{-- js/push.js and js/pwa.js stay quiet while acting. --}}
    <meta name="bro360-acting" content="1">
    @endif
    @include('partials.pwa-head')
    <link rel="stylesheet" href="{{ asset('vendor/public-sans/public-sans.css') }}?v={{ @filemtime(public_path('vendor/public-sans/public-sans.css')) }}">
    <link rel="stylesheet" href="{{ asset('vendor/fontawesome/css/fontawesome.min.css') }}?v={{ @filemtime(public_path('vendor/fontawesome/css/fontawesome.min.css')) }}">
    <link rel="stylesheet" href="{{ asset('vendor/fontawesome/css/solid.min.css') }}?v={{ @filemtime(public_path('vendor/fontawesome/css/solid.min.css')) }}">
    @include('partials.core-styles')
    <link rel="stylesheet" href="{{ asset('css/admin-ui.css') }}?v={{ @filemtime(public_path('css/admin-ui.css')) }}">
    {{-- Confirmation dialog before a routing update is saved (js/dialog.js). --}}
    <link rel="stylesheet" href="{{ asset('css/dialog.css') }}?v={{ @filemtime(public_path('css/dialog.css')) }}">
    <script src="{{ asset('js/dialog.js') }}?v={{ @filemtime(public_path('js/dialog.js')) }}" defer></script>
    @if($liaisonActingAs)
    <link rel="stylesheet" href="{{ asset('css/impersonation.css') }}?v={{ @filemtime(public_path('css/impersonation.css')) }}">
    @endif
</head>
<body @class(['standalone-body', 'is-acting'=> $liaisonActingAs])>
    @if($liaisonActingAs)
    @include('partials.acting-banner', ['acting' => $liaisonActingAs])
    @endif
    <main class="liaison" id="mainContent" tabindex="-1">
        <header class="liaison__header">
            <div>
                <h1 class="liaison__title">External routing</h1>
                <p class="liaison__lead">Record each office you deliver this document to.</p>
            </div>
            <div class="brand-lockup">
                <img src="{{ asset('images/mfbm.png') }}" alt="" width="44" height="44">
                <span>
                    <span class="brand-lockup__name">{{ config('bro360.brand.short') }}</span>
                    <span class="brand-lockup__org">{{ config('bro360.brand.name') }}</span>
                    <span class="brand-lockup__org">{{ config('bro360.brand.office') }}</span>
                </span>
            </div>
        </header>

        {{-- No app layout here, so the page renders the shared flash itself.
         Field errors are shown on the card that was submitted. --}}
        <x-flash :summary="false" />

        <x-panel title="Task" level="2">
            <p class="liaison-task__title">{{ $task->title }}</p>
            <ul class="page-meta">
                <li>
                    <x-control-no :value="$task->controlNumber()" label="Task control number" />
                </li>
                <li>
                    @if($task->pap)
                    PAP: <strong>{{ $task->pap->pap_code ? $task->pap->pap_code . ' · ' : '' }}{{ $task->pap->name }}</strong>
                    @else
                    General task (not linked to a PAP)
                    @endif
                </li>
                @if($organizationalUnits->isNotEmpty())

                @endif
            </ul>
        </x-panel>

        <x-panel title="Routing destinations" level="2" :description="$task->routings->count() . ' ' . \Illuminate\Support\Str::plural('destination', $task->routings->count()) . '. The current route is marked.'">
            @php
            // old() input belongs only to the routing whose form was submitted.
            $submittedRoutingId = (int) old('routing_id');
            @endphp

            @if($task->routings->isEmpty())
            <x-empty compact icon="route" title="No external destinations" body="This task has no external routing to record. Ask the task owner if you expected one." />
            @else
            <ol class="liaison-destinations">
                @foreach($task->routings as $routing)
                @php
                $isCurrentRoute = in_array($routing->status, ['Pending', 'Dispatched', 'On Hold', 'For Revision'], true);

                $destinationName = match ($routing->destination_type) {
                'division' => $routing->destinationDivision->name ?? 'Unknown division',
                'office' => $routing->destinationOffice->name ?? 'Unknown office',
                'organizational_unit' => $routing->destinationSection->name ?? 'Unknown section',
                default => 'Unknown destination',
                };

                // Every id on the card carries the routing id, so several
                // destinations on one page never share an id.
                $rid = $routing->id;
                $isSubmitted = $submittedRoutingId === (int) $rid;
                $fieldError = fn (string $field) => $isSubmitted ? $errors->first($field) : null;
                @endphp
                <li class="liaison-destination {{ $isCurrentRoute ? 'is-current' : '' }}" data-routing-card="{{ $rid }}">
                    <div class="liaison-destination__head">
                        <div>
                            @if($isCurrentRoute)
                            <span class="liaison-destination__current">
                                <x-icon concept="route" /> Current route</span>
                            @endif
                            <h3 class="liaison-destination__name" id="destination_{{ $rid }}">{{ $destinationName }}</h3>
                        </div>
                        <x-status :status="$routing->status" />
                    </div>

                    <form action="{{ route('liaison.routing.update', [$task->qr_review_token, $routing->id]) }}" method="POST" enctype="multipart/form-data" class="liaison-form" aria-labelledby="destination_{{ $rid }}" data-confirm data-confirm-tone="question" data-confirm-title="Save the update for {{ $destinationName }}?" data-confirm-text="The new status, the name of the person who received it, the photo and your remarks are recorded in the task history. The office can see it right away." data-confirm-button="Save routing update">
                        @csrf
                        <input type="hidden" name="routing_id" value="{{ $rid }}">

                        <div class="field">
                            <label for="status_{{ $rid }}">New status<span class="req" aria-hidden="true">*</span></label>
                            <select name="status" id="status_{{ $rid }}" required @if($fieldError('status')) aria-invalid="true" aria-describedby="status_{{ $rid }}_error" @endif>
                                @foreach(array_values(array_unique(array_filter([
                                $routing->status,
                                'Received',
                                'Completed',
                                'Returned',
                                'For Revision',
                                'On Hold',
                                ]))) as $status)
                                <option value="{{ $status }}" @selected(($isSubmitted ? old('status', $routing->status) : $routing->status) === $status)>
                                    {{ $status }}
                                </option>
                                @endforeach
                            </select>
                            @if($fieldError('status'))
                            <p class="field-error" id="status_{{ $rid }}_error">
                                <x-icon concept="error" /> {{ $fieldError('status') }}</p>
                            @endif
                        </div>

                        <div class="field">
                            <label for="receiving_name_{{ $rid }}">Received by<span class="req" aria-hidden="true">*</span></label>
                            <input type="text" name="receiving_name" id="receiving_name_{{ $rid }}" value="{{ $isSubmitted ? old('receiving_name', $routing->receiving_name) : $routing->receiving_name }}" autocomplete="off" required aria-describedby="receiving_name_{{ $rid }}_help{{ $fieldError('receiving_name') ? ' receiving_name_' . $rid . '_error' : '' }}" @if($fieldError('receiving_name')) aria-invalid="true" @endif>
                            <p class="field-help" id="receiving_name_{{ $rid }}_help">Full name of the person at {{ $destinationName }} who received the document.</p>
                            @if($fieldError('receiving_name'))
                            <p class="field-error" id="receiving_name_{{ $rid }}_error">
                                <x-icon concept="error" /> {{ $fieldError('receiving_name') }}</p>
                            @endif
                        </div>

                        <div class="field">
                            <span class="field__label" id="photoProof_{{ $rid }}_label">Photo proof</span>
                            <input type="file" name="photo" id="photoProof_{{ $rid }}" accept="image/*" capture="environment" class="camera-file-input" tabindex="-1" aria-hidden="true" data-photo-input>
                            <button type="button" class="btn btn--secondary" id="photoTrigger_{{ $rid }}" data-photo-trigger aria-controls="photoProof_{{ $rid }}" aria-labelledby="photoProof_{{ $rid }}_label photoTrigger_{{ $rid }}" aria-describedby="photoProof_{{ $rid }}_help{{ $fieldError('photo') ? ' photoProof_' . $rid . '_error' : '' }}">
                                <x-icon name="camera" /> <span data-photo-trigger-text>Take photo</span>
                            </button>
                            <p class="field-help" id="photoProof_{{ $rid }}_help">Optional. A photo of the received copy or logbook.</p>
                            <div class="photo-preview" id="photoPreview_{{ $rid }}" data-photo-preview hidden>
                                <img id="previewImage_{{ $rid }}" data-photo-image src="" alt="Photo proof for {{ $destinationName }}">
                                <span id="photoName_{{ $rid }}" data-photo-name></span>
                            </div>
                            @if($fieldError('photo'))
                            <p class="field-error" id="photoProof_{{ $rid }}_error">
                                <x-icon concept="error" /> {{ $fieldError('photo') }}</p>
                            @endif
                        </div>

                        <div class="field">
                            <label for="remarks_{{ $rid }}">Remarks</label>
                            <textarea name="remarks" id="remarks_{{ $rid }}" rows="3" maxlength="2000" aria-describedby="remarks_{{ $rid }}_help">{{ $isSubmitted ? old('remarks') : '' }}</textarea>
                            <p class="field-help" id="remarks_{{ $rid }}_help">Optional: who signed, copies furnished, anything the office should know.</p>
                        </div>

                        <button type="submit" class="btn btn--primary">
                            <x-icon concept="save" /> Save routing update
                        </button>
                    </form>
                </li>
                @endforeach
            </ol>
            @endif
        </x-panel>

        <p class="liaison__footer">Bangsamoro Revenue Office</p>
    </main>

    <script>
        // Each destination card handles its own photo input; nothing is looked up
        // by a page-wide id.
        document.querySelectorAll('[data-routing-card]').forEach(function(card) {
            var input = card.querySelector('[data-photo-input]');
            var trigger = card.querySelector('[data-photo-trigger]');
            var preview = card.querySelector('[data-photo-preview]');
            var image = card.querySelector('[data-photo-image]');
            var name = card.querySelector('[data-photo-name]');
            var triggerText = card.querySelector('[data-photo-trigger-text]');

            if (!input || !trigger) {
                return;
            }

            trigger.addEventListener('click', function() {
                input.click();
            });

            input.addEventListener('change', function() {
                var file = input.files[0];

                if (!file) {
                    preview.hidden = true;
                    if (triggerText) {
                        triggerText.textContent = 'Take photo';
                    }
                    return;
                }

                if (image.dataset.url) {
                    URL.revokeObjectURL(image.dataset.url);
                }

                image.dataset.url = URL.createObjectURL(file);
                image.src = image.dataset.url;
                name.textContent = file.name;
                preview.hidden = false;
                if (triggerText) {
                    triggerText.textContent = 'Retake photo';
                }
            });
        });

    </script>
</body>
</html>
