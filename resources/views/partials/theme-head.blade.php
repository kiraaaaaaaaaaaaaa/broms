{{--
    Light / dark theme, set before any stylesheet paints (no flash of the
    wrong theme). Included by partials/pwa-head, so it is in the <head> of
    layouts/app, auth/login, errors/layout, setup/layout and tasks/liaison.
    $uiTheme / $uiThemeSaved / $uiThemeColors come from ShellComposer::theme().

    Light is the default; the computer's own light/dark setting is not
    used. A signed-in user's saved choice wins and is copied to
    localStorage['bro360.theme']; guests (sign-in and error pages) use what
    this browser last chose. public/js/theme.js runs the "Dark mode" buttons.

    $forceTheme (optional, e.g. the sign-in page passes 'light'): always use
    that theme and leave localStorage alone, so the saved choice still
    applies after signing in.
--}}
<meta name="theme-color" content="{{ ($uiThemeColors ?? \App\Support\Theme::META_COLORS)[$forceTheme ?? $uiTheme ?? 'light'] }}">
<script>
(function (root, saved, colors, forced) {
    var theme = saved;
    if (forced) {
        theme = forced;
    } else try {
        if (saved) {
            localStorage.setItem('bro360.theme', saved);
        } else {
            theme = localStorage.getItem('bro360.theme');
        }
    } catch (e) {}
    theme = theme === 'dark' ? 'dark' : 'light';
    root.setAttribute('data-theme', theme);
    var meta = document.querySelector('meta[name="theme-color"]');
    if (meta) meta.setAttribute('content', colors[theme]);
})(document.documentElement, @json($uiThemeSaved ?? null), @json($uiThemeColors ?? \App\Support\Theme::META_COLORS), @json($forceTheme ?? null));
</script>
