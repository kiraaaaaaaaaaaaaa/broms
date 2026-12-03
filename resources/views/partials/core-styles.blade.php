{{-- The core stylesheets, in cascade order: tokens and reset, the older
     page rules, then the shared components (which win over the older
     rules). Used by the app layout and the stand-alone pages (sign-in,
     error pages, setup wizard, liaison page). Fonts load before these. --}}
@foreach (['css/base.css', 'css/legacy.css', 'css/components.css'] as $coreCss)
    <link rel="stylesheet" href="{{ asset($coreCss) }}?v={{ @filemtime(public_path($coreCss)) }}">
@endforeach
