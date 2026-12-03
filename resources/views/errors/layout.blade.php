@php
    // Back: the page the person came from (same site only), else the dashboard.
    $dashboardUrl = route('dashboard');
    $previous = url()->previous($dashboardUrl);
    $backUrl = $previous
        && $previous !== url()->current()
        && str_starts_with($previous, url('/'))
            ? $previous
            : $dashboardUrl;

    // "Act as" banner here too (App\Services\Impersonation).
    $errorActingAs = rescue(fn () => \App\Services\Impersonation::banner(auth()->user()), null, false);
@endphp
<!DOCTYPE html>
<html lang="en" data-theme="{{ $uiTheme ?? 'light' }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex">
    <title>{{ $errorActingAs ? '[Acting as] ' : '' }}@yield('title', 'Something went wrong') | {{ config('bro360.brand.short') }}</title>
    @include('partials.pwa-head')
    <link rel="stylesheet" href="{{ asset('vendor/public-sans/public-sans.css') }}?v={{ @filemtime(public_path('vendor/public-sans/public-sans.css')) }}">
    <link rel="stylesheet" href="{{ asset('vendor/fontawesome/css/fontawesome.min.css') }}?v={{ @filemtime(public_path('vendor/fontawesome/css/fontawesome.min.css')) }}">
    <link rel="stylesheet" href="{{ asset('vendor/fontawesome/css/solid.min.css') }}?v={{ @filemtime(public_path('vendor/fontawesome/css/solid.min.css')) }}">
    @include('partials.core-styles')
    <link rel="stylesheet" href="{{ asset('css/errors.css') }}?v={{ @filemtime(public_path('css/errors.css')) }}">
    @if($errorActingAs)
    <link rel="stylesheet" href="{{ asset('css/impersonation.css') }}?v={{ @filemtime(public_path('css/impersonation.css')) }}">
    @endif
</head>
<body @if($errorActingAs) class="is-acting" @endif>
@if($errorActingAs)
    @include('partials.acting-banner', ['acting' => $errorActingAs])
@endif
<main class="error-page">
    <div class="error-card">
        <div class="error-brand">
            <img src="{{ asset('images/mfbm.png') }}" alt="" width="40" height="40">
            <span>{{ config('bro360.brand.short') }}</span>
        </div>

        <p class="error-code">Error @yield('code')</p>
        <h1 class="error-title">@yield('title', 'Something went wrong')</h1>
        <div class="error-description">
            @yield('content')
        </div>

        <div class="error-actions">
            @hasSection('primary')
                @yield('primary')
            @else
                <a href="{{ $dashboardUrl }}" class="btn btn--primary"><x-icon concept="dashboard" /> Go to dashboard</a>
            @endif
            <a href="{{ $backUrl }}" class="btn btn--secondary" data-error-back><x-icon concept="back" /> Go back</a>
        </div>

        <p class="error-footer">Bangsamoro Revenue Office</p>
    </div>
</main>
<script>
// Prefer the browser history when there is one; the link's href is the fallback.
(function () {
    var back = document.querySelector('[data-error-back]');
    if (!back) return;
    back.addEventListener('click', function (event) {
        if (window.history.length > 1 && document.referrer && document.referrer.indexOf(window.location.origin) === 0) {
            event.preventDefault();
            window.history.back();
        }
    });
})();
</script>
</body>
</html>
