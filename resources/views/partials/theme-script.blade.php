{{-- The "Dark mode" buttons and My profile > Appearance (public/js/theme.js).
     The theme itself is set earlier, by partials/theme-head. --}}
<script src="{{ asset('js/theme.js') }}?v={{ @filemtime(public_path('js/theme.js')) }}"
        data-theme-colors='@json($uiThemeColors ?? \App\Support\Theme::META_COLORS)'
        defer></script>
