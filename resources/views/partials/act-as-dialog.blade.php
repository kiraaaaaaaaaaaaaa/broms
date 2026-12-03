{{--
    "Act as…" dialog (App\Services\Impersonation), included by layouts/app
    for administrators who may act as someone ($canActAs). Opened by the
    user menu item and by the "Act as" button on each row of Users
    (data-modal-open="act-as-dialog" data-act-as-user / -name / -role).

    Pick a role (only roles held by people you may act as), then a person:
    the live search (lookup.users?impersonatable=1&role=…) lists only
    accounts you may act as. public/js/act-as.js adds the role to the
    search, preselects the person from a Users row and words the
    confirmation ("You will see and act as Juan Dela Cruz (Staff)").
--}}
@php
    $actAsRoles = \App\Services\Impersonation::eligibleRoles($currentUser);
    $actAsLookup = route('lookup.users', ['impersonatable' => 1]);
    $actAsSubmitted = old('_dialog') === 'act-as-dialog';
    $actAsDetails = json_encode([
        'Everything you do is recorded with your name.',
        'Their password, profile, notifications on their devices and the settings stay off.',
        'Use "Return to my account" at the top of the page when you are finished.',
    ]);
@endphp
<x-modal id="act-as-dialog" title="Act as another user" size="md" :open="$actAsSubmitted && $errors->any()"
         description="See BROMS exactly as they do and work on their behalf, for example to help or to check a problem.">
    <form method="POST" action="{{ route('impersonate.start') }}" id="act-as-form" class="dialog-form act-as-form"
          data-act-as-form
          data-confirm
          data-confirm-title="Act as this person?"
          data-confirm-text="You will see and act as the person you chose."
          data-confirm-tone="warning"
          data-confirm-button="Yes, act as them"
          data-confirm-details="{{ $actAsDetails }}">
        @csrf
        <input type="hidden" name="_dialog" value="act-as-dialog">

        <div class="field">
            <label for="act-as-role">Role</label>
            <select id="act-as-role" data-act-as-role data-native aria-describedby="act-as-role-help">
                <option value="">All roles</option>
                @foreach($actAsRoles as $actAsRole)
                    <option value="{{ $actAsRole->id }}">{{ $actAsRole->name }}</option>
                @endforeach
            </select>
            <p class="field-help" id="act-as-role-help">Narrows the list of people below.</p>
        </div>

        <div class="field">
            <label for="act-as-user">Person<span class="req" aria-hidden="true">*</span></label>
            {{-- Required (checked by act-as.js and the server; a native
                 "required" would block the hidden select silently). --}}
            <select id="act-as-user" name="user_id" aria-required="true"
                    data-act-as-user
                    data-remote="{{ $actAsLookup }}"
                    data-remote-base="{{ $actAsLookup }}"
                    placeholder="Type a name or employee no."
                    aria-describedby="act-as-user-help @error('user_id') act-as-user-error @enderror"
                    @error('user_id') aria-invalid="true" @enderror>
                <option value="">Type a name or employee no.</option>
            </select>
            <p class="field-help" id="act-as-user-help">Only active accounts that are not administrators are listed.</p>
            @error('user_id')
                <p class="field-error" id="act-as-user-error"><x-icon concept="error" /> {{ $message }}</p>
            @enderror
        </div>

        <div class="field">
            <label for="act-as-reason">Reason (optional)</label>
            <textarea id="act-as-reason" name="reason" rows="2" maxlength="255"
                      aria-describedby="act-as-reason-help @error('reason') act-as-reason-error @enderror"
                      @error('reason') aria-invalid="true" @enderror>{{ $actAsSubmitted ? old('reason') : '' }}</textarea>
            <p class="field-help" id="act-as-reason-help">Kept in the Act-as history, e.g. "Checking why a task is missing from their list".</p>
            @error('reason')
                <p class="field-error" id="act-as-reason-error"><x-icon concept="error" /> {{ $message }}</p>
            @enderror
        </div>
    </form>
    <x-slot:footer>
        <button type="button" class="btn btn--secondary" data-modal-close>Cancel</button>
        <button type="submit" class="btn btn--primary" form="act-as-form"><x-icon name="people-arrows" /> Act as this person</button>
    </x-slot:footer>
</x-modal>
