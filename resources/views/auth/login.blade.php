<!DOCTYPE html>
{{-- The sign-in page is always light (no Dark mode switch); the
     account's own theme applies after signing in. --}}
<html lang="en" data-theme="light">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sign in | {{ config('bro360.brand.short') }}</title>
    @include('partials.pwa-head', ['forceTheme' => 'light'])
    <link rel="stylesheet" href="{{ asset('vendor/public-sans/public-sans.css') }}?v={{ @filemtime(public_path('vendor/public-sans/public-sans.css')) }}">
    <link rel="stylesheet" href="{{ asset('vendor/fontawesome/css/fontawesome.min.css') }}?v={{ @filemtime(public_path('vendor/fontawesome/css/fontawesome.min.css')) }}">
    <link rel="stylesheet" href="{{ asset('vendor/fontawesome/css/solid.min.css') }}?v={{ @filemtime(public_path('vendor/fontawesome/css/solid.min.css')) }}">
    @include('partials.core-styles')
    <link rel="stylesheet" href="{{ asset('css/admin-ui.css') }}?v={{ @filemtime(public_path('css/admin-ui.css')) }}">
    @if(! empty($demoAccounts))
    <link rel="stylesheet" href="{{ asset('css/system.css') }}?v={{ @filemtime(public_path('css/system.css')) }}">
    @endif
</head>
<body class="standalone-body">
<main class="auth-main">
<div class="auth-shell">
    <aside class="auth-brand">
        <div class="auth-brand__top">
            <img class="auth-brand__seal" src="{{ asset('images/mfbm.png') }}" alt="Ministry of Finance, and Budget and Management seal" width="96" height="96">
            <p class="auth-brand__name">{{ config('bro360.brand.short') }}</p>
            <p class="auth-brand__system">{{ config('bro360.brand.name') }}</p>
            <p class="auth-brand__office">{{ config('bro360.brand.office') }}</p>
            <span class="auth-brand__rule" aria-hidden="true"></span>
            <p class="auth-brand__blurb">Track documents, workflows, and deadlines across BRO units in one place.</p>
        </div>
        <p class="auth-brand__credit">
            Developed and maintained by
            <strong>{{ config('bro360.developer') }}</strong>
        </p>
    </aside>

    <div class="auth-card">
        <div class="brand-lockup">
            <img src="{{ asset('images/mfbm.png') }}" alt="" width="44" height="44">
            <span>
                <span class="brand-lockup__name">{{ config('bro360.brand.short') }}</span>
                <span class="brand-lockup__org">{{ config('bro360.brand.name') }}</span>
                <span class="brand-lockup__org">{{ config('bro360.brand.office') }}</span>
            </span>
        </div>

        <h1 class="auth-title">Sign in</h1>
        <p class="auth-lead">Use your BROMS account or your registered Google account.</p>

        @php
            $loginError = $errors->first('email') ?: $errors->first('password') ?: $errors->first();
        @endphp

        <form method="POST" action="{{ route('login.store') }}" class="auth-form">
            @csrf

            @if($loginError)
                <div class="auth-error" id="login-error" role="alert">
                    <x-icon concept="error" />
                    <span>{{ $loginError }}</span>
                </div>
            @endif

            <div class="field">
                <label for="email">Email</label>
                <input type="email"
                       id="email"
                       name="email"
                       value="{{ old('email') }}"
                       autocomplete="username"
                       required
                       autofocus
                       @if($loginError) aria-invalid="true" aria-describedby="login-error" @endif>
            </div>

            <div class="field">
                <label for="password">Password</label>
                <div class="password-wrap">
                    <input type="password"
                           id="password"
                           name="password"
                           autocomplete="current-password"
                           required>
                    <button type="button"
                            class="btn btn--ghost btn--sm password-toggle"
                            aria-controls="password"
                            aria-pressed="false"
                            data-password-toggle>
                        <x-icon concept="view" /> <span data-password-toggle-label>Show</span><span class="visually-hidden"> password</span>
                    </button>
                </div>
            </div>

            <label class="auth-remember">
                <input type="checkbox" name="remember" value="1" @checked(old('remember'))>
                Keep me signed in on this device
            </label>

            <button type="submit" class="btn btn--primary auth-submit">
                <x-icon concept="sign-in" /> Sign in
            </button>

            <div class="auth-divider"><span>or</span></div>

            <a href="{{ route('auth.google') }}" class="btn btn--secondary btn--google">
                <img src="{{ asset('images/google-g.svg') }}?v={{ @filemtime(public_path('images/google-g.svg')) }}" alt="" width="18" height="18">
                <span>Sign in with Google</span>
            </a>
        </form>

        @if(! empty($demoAccounts))
            {{-- Demo mode only (Settings > System mode). --}}
            <section class="auth-demo" aria-labelledby="demoAccountsTitle">
                <h2 class="auth-demo__title" id="demoAccountsTitle">Demo accounts</h2>
                <p class="auth-demo__lead">BROMS is in Demo mode, with practice data only. Every demo account uses the same demo password; ask your administrator for it.</p>
                <ul class="auth-demo__list">
                    @foreach($demoAccounts as $account)
                        <li>
                            <span class="auth-demo__who">
                                <strong>{{ $account['role'] }}</strong>
                                <span>{{ $account['email'] }}</span>
                            </span>
                            <button type="button" class="btn btn--ghost btn--sm" data-demo-email="{{ $account['email'] }}">
                                Use<span class="visually-hidden"> {{ $account['email'] }} ({{ $account['role'] }})</span>
                            </button>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif

        <footer class="auth-meta">
            <p class="auth-meta__credit">Developed and maintained by <strong>{{ config('bro360.developer') }}</strong></p>
            <p>System version {{ config('bro360.version') }}</p>
        </footer>
    </div>
</div>
</main>
<script>
(function () {
    var toggle = document.querySelector('[data-password-toggle]');
    var input = document.getElementById('password');
    if (!toggle || !input) return;
    var label = toggle.querySelector('[data-password-toggle-label]');
    var icon = toggle.querySelector('.fa-solid');

    // Demo mode: "Use" puts that demo account's email in the form.
    document.querySelectorAll('[data-demo-email]').forEach(function (button) {
        button.addEventListener('click', function () {
            var email = document.getElementById('email');
            if (!email) return;
            email.value = button.getAttribute('data-demo-email');
            input.focus();
        });
    });

    toggle.addEventListener('click', function () {
        var show = input.type === 'password';
        input.type = show ? 'text' : 'password';
        toggle.setAttribute('aria-pressed', show ? 'true' : 'false');
        if (label) label.textContent = show ? 'Hide' : 'Show';
        if (icon) {
            icon.classList.toggle('fa-eye', !show);
            icon.classList.toggle('fa-eye-slash', show);
        }
    });
})();
</script>
</body>
</html>
