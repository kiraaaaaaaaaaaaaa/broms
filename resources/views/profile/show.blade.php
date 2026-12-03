@extends('layouts.app')

@section('title', 'My profile')
@section('page-title', 'My profile')

{{-- Each form shows its own errors next to the fields (named error bags),
     so the layout's flash shows only the success message. --}}
@section('flash_summary', 'off')

@php
    $profileErrors = $errors->getBag('profile');
    $passwordErrors = $errors->getBag('password');
    $roleNames = $user->roles->pluck('name');
@endphp

@section('content')
<div class="profile-page">

    <x-page-header :title="$user->name" :description="$user->email" />

    <div class="profile-grid">

        <x-panel title="Account details"
                 description="Set by the System Administrator in User management. Ask them to correct anything here."
                 class="profile-facts-panel">
            <dl class="profile-facts">
                <div>
                    <dt>Email</dt>
                    <dd>{{ $user->email }}</dd>
                </div>
                <div>
                    <dt>Employee no.</dt>
                    <dd>@if(filled($user->employee_no)){{ $user->employee_no }}@else<span class="nil">—</span>@endif</dd>
                </div>
                <div>
                    <dt>{{ $roleNames->count() === 1 ? 'Role' : 'Roles' }}</dt>
                    <dd>
                        @forelse($roleNames as $roleName)
                            <span class="tag">{{ $roleName }}</span>
                        @empty
                            <span class="nil">No role assigned</span>
                        @endforelse
                    </dd>
                </div>
                <div>
                    <dt>Sector</dt>
                    <dd>@if($user->office){{ $user->office->name }}@else<span class="nil">—</span>@endif</dd>
                </div>
                <div>
                    <dt>Division</dt>
                    <dd>@if($user->division){{ $user->division->name }}@else<span class="nil">—</span>@endif</dd>
                </div>
                <div>
                    <dt>Section</dt>
                    <dd>@if($user->organizationalUnit){{ $user->organizationalUnit->name }}@else<span class="nil">—</span>@endif</dd>
                </div>
                <div>
                    <dt>Position</dt>
                    <dd>@if($user->position?->title){{ $user->position->title }}@else<span class="nil">—</span>@endif</dd>
                </div>
                <div>
                    <dt>Phone</dt>
                    <dd>@if(filled($user->phone)){{ $user->phone }}@else<span class="nil">—</span>@endif</dd>
                </div>
            </dl>
        </x-panel>

        <div class="profile-forms">

            <x-panel title="Edit profile" description="Your name appears on tasks, reviews and routing slips.">
                <form method="POST" action="{{ route('profile.update') }}" class="profile-form" novalidate>
                    @csrf
                    @method('PATCH')

                    <div class="field">
                        <label for="profileName">Name <span class="req" aria-hidden="true">*</span></label>
                        <input type="text"
                               id="profileName"
                               name="name"
                               value="{{ old('name', $user->name) }}"
                               maxlength="255"
                               autocomplete="name"
                               required
                               @if($profileErrors->has('name')) aria-invalid="true" aria-describedby="profileNameError" @endif>
                        @if($profileErrors->has('name'))
                            <p class="field-error" id="profileNameError"><x-icon concept="error" />{{ $profileErrors->first('name') }}</p>
                        @endif
                    </div>

                    <div class="field">
                        <label for="profilePhone">Phone</label>
                        <input type="tel"
                               id="profilePhone"
                               name="phone"
                               value="{{ old('phone', $user->phone) }}"
                               maxlength="40"
                               autocomplete="tel"
                               aria-describedby="profilePhoneHelp{{ $profileErrors->has('phone') ? ' profilePhoneError' : '' }}"
                               @if($profileErrors->has('phone')) aria-invalid="true" @endif>
                        <p class="field-help" id="profilePhoneHelp">Optional. Mobile or office landline, e.g. 0917 123 4567.</p>
                        @if($profileErrors->has('phone'))
                            <p class="field-error" id="profilePhoneError"><x-icon concept="error" />{{ $profileErrors->first('phone') }}</p>
                        @endif
                    </div>

                    <div class="form-actions">
                        <button type="submit" class="btn btn--primary">
                            <x-icon concept="save" />
                            <span>Save changes</span>
                        </button>
                    </div>
                </form>
            </x-panel>

            <x-panel id="change-password" title="Change password" description="Use at least 8 characters. You stay signed in on this device.">
                <form method="POST" action="{{ route('profile.password') }}" class="profile-form" novalidate>
                    @csrf
                    @method('PUT')

                    <div class="field">
                        <label for="currentPassword">Current password <span class="req" aria-hidden="true">*</span></label>
                        <input type="password"
                               id="currentPassword"
                               name="current_password"
                               autocomplete="current-password"
                               required
                               @if($passwordErrors->has('current_password')) aria-invalid="true" aria-describedby="currentPasswordError" @endif>
                        @if($passwordErrors->has('current_password'))
                            <p class="field-error" id="currentPasswordError"><x-icon concept="error" />{{ $passwordErrors->first('current_password') }}</p>
                        @endif
                    </div>

                    <div class="field">
                        <label for="newPassword">New password <span class="req" aria-hidden="true">*</span></label>
                        <input type="password"
                               id="newPassword"
                               name="password"
                               minlength="8"
                               autocomplete="new-password"
                               required
                               aria-describedby="newPasswordHelp{{ $passwordErrors->has('password') ? ' newPasswordError' : '' }}"
                               @if($passwordErrors->has('password')) aria-invalid="true" @endif>
                        <p class="field-help" id="newPasswordHelp">At least 8 characters, different from the current one.</p>
                        @if($passwordErrors->has('password'))
                            <p class="field-error" id="newPasswordError"><x-icon concept="error" />{{ $passwordErrors->first('password') }}</p>
                        @endif
                    </div>

                    <div class="field">
                        <label for="newPasswordConfirmation">Confirm new password <span class="req" aria-hidden="true">*</span></label>
                        <input type="password"
                               id="newPasswordConfirmation"
                               name="password_confirmation"
                               minlength="8"
                               autocomplete="new-password"
                               required>
                    </div>

                    <div class="form-actions">
                        <button type="submit" class="btn btn--primary">
                            <x-icon concept="password" />
                            <span>Change password</span>
                        </button>
                    </div>
                </form>
            </x-panel>

            <x-panel id="appearance" title="Appearance" description="Light is the standard look. Dark mode uses dark backgrounds, which some people find easier on the eyes. Your choice is saved to your account.">
                {{-- ProfileController@theme. js/theme.js applies and saves a
                     choice at once; the Save button works without JavaScript. --}}
                <form method="POST" action="{{ route('profile.theme') }}" class="profile-form" data-theme-form novalidate>
                    @csrf
                    @method('PATCH')

                    <fieldset class="theme-choice" @if($errors->getBag('theme')->has('theme')) aria-describedby="themeError" @endif>
                        <legend>Colour theme</legend>
                        <label class="theme-choice__option">
                            <input type="radio" name="theme" value="light" @checked($theme !== 'dark')>
                            <x-icon name="sun" />
                            <span>Light</span>
                        </label>
                        <label class="theme-choice__option">
                            <input type="radio" name="theme" value="dark" @checked($theme === 'dark')>
                            <x-icon name="moon" />
                            <span>Dark</span>
                        </label>
                    </fieldset>
                    @if($errors->getBag('theme')->has('theme'))
                        <p class="field-error" id="themeError"><x-icon concept="error" />{{ $errors->getBag('theme')->first('theme') }}</p>
                    @endif
                    <p class="field-help" data-theme-status role="status" aria-live="polite"></p>

                    <div class="form-actions theme-choice__save">
                        <button type="submit" class="btn btn--secondary">
                            <x-icon concept="save" />
                            <span>Save theme</span>
                        </button>
                    </div>
                </form>
            </x-panel>

            <x-panel title="Help" description="A short tour of the screen and a guide to every part of BROMS.">
                <div class="form-actions">
                    {{-- HelpController@resetTour: the tour starts again on the dashboard. --}}
                    <form method="POST" action="{{ route('help.tour.reset') }}">
                        @csrf
                        <button type="submit" class="btn btn--secondary">
                            <x-icon name="signs-post" />
                            <span>Show me the tour again</span>
                        </button>
                    </form>
                    <a href="{{ route('help.index') }}" class="btn btn--ghost">
                        <x-icon name="book-open" />
                        <span>Open the User's Guide</span>
                    </a>
                </div>
            </x-panel>

        </div>
    </div>
</div>

@if($profileErrors->any() || $passwordErrors->any())
@push('scripts')
<script>
(function () {
    // Put the keyboard on the first field with a problem.
    var invalid = document.querySelector('.profile-form [aria-invalid="true"]');
    if (invalid) invalid.focus();
})();
</script>
@endpush
@endif
@endsection
