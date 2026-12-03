<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\Theme;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;

/**
 * The signed-in user's own account (topbar user menu > My profile).
 *
 * Read-only: email, employee no., roles, Sector / Division / Section and
 * position. Those are managed by the System Administrator in User
 * Management. Editable here: name and phone, and the password (current
 * password required; route is throttled to 6 tries a minute), and the
 * colour theme (light / dark, also from the topbar user menu).
 *
 * Every route is in routes/web.php behind auth and not-impersonating, so an
 * administrator acting as another user can never change that user's
 * account from here. All actions work on $request->user() only.
 */
class ProfileController extends Controller
{
    /**
     * GET /profile (profile.show). The My profile page with the user's
     * roles, organisational placement, position and current theme.
     */
    public function show(Request $request): View
    {
        /** @var User $user */
        $user = $request->user();

        $user->loadMissing([
            'roles:id,name',
            'office:id,name',
            'division:id,name',
            'organizationalUnit:id,name',
            'position:id,title',
        ]);

        return view('profile.show', ['user' => $user, 'theme' => Theme::for($user)]);
    }

    /**
     * PATCH /profile (profile.update). Saves the user's own name and phone
     * (users table); errors use the "profile" bag. An empty phone is stored
     * as null.
     */
    public function update(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $validated = $request->validateWithBag('profile', [
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:40', 'regex:/^[0-9+()\-.\s]*$/'],
        ], [
            'phone.regex' => 'Enter the phone number using digits, spaces, +, -, ( and ) only.',
        ]);

        $user->forceFill([
            'name' => trim($validated['name']),
            'phone' => filled($validated['phone'] ?? null) ? trim($validated['phone']) : null,
        ])->save();

        return redirect()
            ->route('profile.show')
            ->with('success', 'Your profile was updated.');
    }

    /**
     * Light or dark theme for this account (users.theme). Called as JSON by
     * public/js/theme.js (user menu "Dark mode" button) and as a plain form
     * from My profile > Appearance (works without JavaScript).
     *
     * PATCH /profile/theme (profile.theme, throttled 30 a minute). Returns
     * JSON {theme} for fetch calls, otherwise redirects to My profile.
     */
    public function theme(Request $request): JsonResponse|RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $validated = $request->validateWithBag('theme', [
            'theme' => ['required', 'string', Rule::in(Theme::THEMES)],
        ], [
            'theme.required' => 'Choose Light or Dark.',
            'theme.in' => 'Choose Light or Dark.',
        ]);

        // Light is the default, so it is stored as null.
        $user->forceFill([
            'theme' => $validated['theme'] === Theme::DARK ? Theme::DARK : null,
        ])->save();

        if ($request->expectsJson()) {
            return response()->json(['theme' => Theme::for($user)]);
        }

        return redirect()
            ->route('profile.show')
            ->with('success', $validated['theme'] === Theme::DARK ? 'Dark mode is on.' : 'Dark mode is off.');
    }

    /**
     * PUT /profile/password (profile.password, throttled 6 a minute). Changes
     * the user's own password after checking the current one; the new one
     * must be at least 8 characters, confirmed, and different. Errors use
     * the "password" bag.
     */
    public function password(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $validated = $request->validateWithBag('password', [
            'current_password' => ['required', 'string', 'current_password'],
            'password' => ['required', 'string', 'confirmed', Password::min(8), 'different:current_password'],
        ], [
            'current_password.current_password' => 'The current password is incorrect.',
            'password.different' => 'Choose a new password that is different from the current one.',
        ]);

        $user->forceFill([
            'password' => Hash::make($validated['password']),
        ])->save();

        // New session id after a credential change (session fixation).
        $request->session()->regenerate();

        return redirect()
            ->route('profile.show')
            ->with('success', 'Your password was changed.');
    }
}
