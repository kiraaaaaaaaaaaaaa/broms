{{--
    Install-as-an-app (PWA) tags, included in the <head> of layouts/app,
    auth/login, errors/layout, setup/layout and tasks/liaison: web app manifest, theme colour, icons
    (made by `php artisan app:pwa-icons`) and js/pwa.js, which registers
    public/sw.js on secure connections (HTTPS or localhost) only and shows
    the "Install BROMS app" buttons ([data-pwa-install]).
--}}
@php
    $pwaHelpUrl = \Illuminate\Support\Facades\Route::has('help.index') ? route('help.index') : '';
@endphp
<link rel="manifest" href="{{ asset('manifest.webmanifest') }}">
{{-- theme-color meta + the light / dark theme script (before the CSS). --}}
@include('partials.theme-head')
<meta name="application-name" content="BROMS">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="BROMS">
<meta name="apple-mobile-web-app-status-bar-style" content="default">
<link rel="icon" type="image/png" sizes="32x32" href="{{ asset('images/icons/favicon-32.png') }}?v={{ @filemtime(public_path('images/icons/favicon-32.png')) }}">
<link rel="icon" type="image/png" sizes="192x192" href="{{ asset('images/icons/icon-192.png') }}?v={{ @filemtime(public_path('images/icons/icon-192.png')) }}">
<link rel="apple-touch-icon" sizes="180x180" href="{{ asset('images/icons/apple-touch-icon-180.png') }}?v={{ @filemtime(public_path('images/icons/apple-touch-icon-180.png')) }}">
<script src="{{ asset('js/pwa.js') }}?v={{ @filemtime(public_path('js/pwa.js')) }}"
        data-sw-url="{{ asset('sw.js') }}"
        data-help-url="{{ $pwaHelpUrl }}"
        defer></script>
