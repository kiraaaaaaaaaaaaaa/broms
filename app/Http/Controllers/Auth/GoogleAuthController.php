<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Laravel\Socialite\Facades\Socialite;
use Throwable;

/**
 * "Sign in with Google" through Laravel Socialite.
 *
 * Google only proves the email address: it never creates accounts. The
 * email must match an existing, not deactivated BROMS user, who is then
 * signed in with "remember me". Both routes are blocked while an
 * administrator is acting as someone (not-impersonating middleware).
 */
class GoogleAuthController extends Controller
{
    /**
     * Redirect the user to Google login.
     * GET /auth/google (auth.google).
     */
    public function redirect()
    {

        return Socialite::driver('google')->redirect();
    }

    /**
     * Handle Google's authentication callback.
     * GET /auth/google/callback (auth.google.callback). Signs in the
     * matching BROMS account and redirects to the intended page or
     * /dashboard; any failure goes back to the sign-in page with a message.
     */
    public function callback()
    {
        // A cancelled consent screen or an expired state comes back as an
        // exception; send the person back to the sign-in page with a message
        // instead of an error page.
        try {
            $googleUser = Socialite::driver('google')->user();
        } catch (Throwable $e) {
            report($e);

            return redirect()
                ->route('login')
                ->withErrors([
                    'email' => 'Google sign-in was cancelled or could not be completed. Try again, or sign in with your email and password.',
                ]);
        }

        $email = $googleUser->getEmail();

        if (! $email) {
            return redirect()
                ->route('login')
                ->withErrors([
                    'email' => 'Google did not provide an email address.',
                ]);
        }

        // Only allow existing BROMS accounts.
        $user = User::where('email', $email)->first();

        if (! $user) {
            return redirect()
                ->route('login')
                ->withErrors([
                    'email' => 'Your Google account is not registered in BROMS.',
                ]);
        }

        // is_active may be null on legacy rows; only an explicit false blocks login.
        if ($user->is_active !== null && ! $user->is_active) {
            return redirect()
                ->route('login')
                ->withErrors([
                    'email' => 'Your account is deactivated. Contact the System Administrator.',
                ]);
        }

        Auth::login($user, true);

        request()->session()->regenerate();

        return redirect()->intended('/dashboard');
    }
}
