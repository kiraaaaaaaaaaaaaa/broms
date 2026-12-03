{{--
    "You are acting as …" strip, fixed at the top of every page while an
    administrator acts as another user (App\Services\Impersonation::banner()).
    Included by layouts/app and errors/layout. Styles: public/css/impersonation.css
    (hidden in print).

    $acting  array{name, role, unit, admin}
--}}
<div class="acting-banner" role="status" aria-label="Acting as another user" data-acting-banner>
    <x-icon name="people-arrows" class="acting-banner__icon" />
    <p class="acting-banner__text">
        <span class="acting-banner__line">You are acting as <b>{{ $acting['name'] }}</b></span>
        <span class="acting-banner__line acting-banner__meta">
            <span class="acting-banner__sep" aria-hidden="true">·</span>
            {{ $acting['role'] }}@if(filled($acting['unit']))<span aria-hidden="true"> · </span><span class="visually-hidden">, </span>{{ $acting['unit'] }}@endif
        </span>
    </p>
    <form method="POST" action="{{ route('impersonate.stop') }}" class="acting-banner__form">
        @csrf
        <button type="submit" class="acting-banner__button">
            <x-icon concept="back" />
            <span>Return to my account</span>
        </button>
    </form>
</div>
