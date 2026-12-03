{{-- Standalone page for the setup wizard and the "being set up" page
     (no sidebar: nothing else can be opened until the setup is done). --}}
<!DOCTYPE html>
<html lang="en" data-theme="{{ $uiTheme ?? 'light' }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="robots" content="noindex">
    <title>@yield('title') | {{ config('bro360.brand.short') }}</title>
    @include('partials.pwa-head')
    <link rel="stylesheet" href="{{ asset('vendor/public-sans/public-sans.css') }}?v={{ @filemtime(public_path('vendor/public-sans/public-sans.css')) }}">
    <link rel="stylesheet" href="{{ asset('vendor/fontawesome/css/fontawesome.min.css') }}?v={{ @filemtime(public_path('vendor/fontawesome/css/fontawesome.min.css')) }}">
    <link rel="stylesheet" href="{{ asset('vendor/fontawesome/css/solid.min.css') }}?v={{ @filemtime(public_path('vendor/fontawesome/css/solid.min.css')) }}">
    @include('partials.core-styles')
    <link rel="stylesheet" href="{{ asset('css/admin-ui.css') }}?v={{ @filemtime(public_path('css/admin-ui.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/dialog.css') }}?v={{ @filemtime(public_path('css/dialog.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/system.css') }}?v={{ @filemtime(public_path('css/system.css')) }}">
</head>
<body class="standalone-body">
<a href="#setupMain" class="skip-link">Skip to main content</a>

<main class="setup-main" id="setupMain" tabindex="-1">
    <div class="setup-card">
        <div class="setup-top">
            <div class="brand-lockup">
                <img src="{{ asset('images/mfbm.png') }}" alt="" width="40" height="40">
                <span>
                    <span class="brand-lockup__name">{{ config('bro360.brand.short') }}</span>
                    <span class="brand-lockup__org">{{ config('bro360.brand.name') }}</span>
                    <span class="brand-lockup__org">{{ config('bro360.brand.office') }}</span>
                </span>
            </div>

            <form method="POST" data-logout-form action="{{ route('logout') }}">
                @csrf
                <button type="submit" class="btn btn--ghost btn--sm">
                    <x-icon concept="sign-out" /> Sign out
                </button>
            </form>
        </div>

        @auth
            @if(\App\Models\SystemSetting::isProduction() && app(\App\Services\SystemModeService::class)->usesSharedDemoPassword(auth()->user()))
                <p class="system-note" id="sharedPasswordNote">
                    <x-icon concept="warning" />
                    <span>You are signed in with a demo account whose password other people know.
                        <a href="{{ route('profile.show') }}#change-password">Change your password now</a>, then come back to the setup.</span>
                </p>
            @endif
        @endauth

        @yield('content')
    </div>
</main>

<script src="{{ asset('js/dialog.js') }}?v={{ @filemtime(public_path('js/dialog.js')) }}" defer></script>
</body>
</html>
