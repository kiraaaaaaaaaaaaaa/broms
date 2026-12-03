<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Controllers\PushSubscriptionController;
use App\Models\ImpersonationLog;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\Impersonation;
use Database\Seeders\DemoUserSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Email / password sign-in and sign-out for BROMS.
 *
 * Serves the sign-in page (with the demo account list in Demo mode), checks
 * credentials with a per email + IP rate limit, blocks deactivated
 * accounts, and on sign-out either ends an "act as" impersonation
 * (Impersonation) or logs out fully, removing this browser's push
 * subscriptions and clearing its cache for shared office PCs. Google
 * sign-in is GoogleAuthController.
 */
class AuthenticatedSessionController extends Controller
{
    /**
     * Maximum failed login attempts per email + IP per minute.
     */
    protected const MAX_ATTEMPTS = 5;

    /**
     * Sign-in page. GET /login (login), guests only. Returns the
     * auth.login view with the demo accounts (empty outside Demo mode).
     */
    public function create()
    {
        return view('auth.login', [
            'demoAccounts' => $this->demoAccounts(),
        ]);
    }

    /**
     * The demo accounts that can sign in, listed on the sign-in page only
     * in Demo mode (Settings > System mode). Their password is not shown.
     *
     * @return list<array{email: string, name: string, role: string}>
     */
    protected function demoAccounts(): array
    {
        if (! SystemSetting::isDemo()) {
            return [];
        }

        $active = User::whereIn('email', DemoUserSeeder::emails())
            ->where('is_active', true)
            ->pluck('email')
            ->flip();

        $accounts = [];

        foreach (DemoUserSeeder::USERS as $account) {
            if ($active->has($account['email'])) {
                $accounts[] = [
                    'email' => $account['email'],
                    'name' => $account['name'],
                    'role' => $account['roles'][0] ?? '',
                ];
            }
        }

        return $accounts;
    }

    /**
     * Check the credentials and sign in. POST /login (login.store), guests
     * only. After MAX_ATTEMPTS failures for the same email + IP the form is
     * locked for the rest of the minute. A deactivated account is signed
     * straight back out. On success the session id is regenerated (session
     * fixation) and the user goes to the page they wanted, or /dashboard.
     *
     * @throws ValidationException when rate limited
     */
    public function store(Request $request)
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $throttleKey = $this->throttleKey($request);

        if (RateLimiter::tooManyAttempts($throttleKey, self::MAX_ATTEMPTS)) {
            $seconds = RateLimiter::availableIn($throttleKey);

            throw ValidationException::withMessages([
                'email' => "Too many login attempts. Please try again in {$seconds} seconds.",
            ]);
        }

        if (! Auth::attempt($credentials, $request->boolean('remember'))) {
            RateLimiter::hit($throttleKey, 60);

            return back()
                ->withErrors([
                    'email' => 'The provided credentials do not match our records.',
                ])
                ->onlyInput('email');
        }

        RateLimiter::clear($throttleKey);

        $user = Auth::user();

        // is_active may be null on legacy rows; only an explicit false blocks login.
        if ($user && $user->is_active !== null && ! $user->is_active) {
            Auth::logout();

            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()
                ->route('login')
                ->withErrors([
                    'email' => 'Your account is deactivated. Contact the System Administrator.',
                ])
                ->onlyInput('email');
        }

        $request->session()->regenerate();

        return redirect()->intended('/dashboard');
    }

    /**
     * Sign out. POST /logout (logout), signed-in users. While impersonating,
     * returns to the administrator's own account instead; otherwise deletes
     * this browser's push_subscriptions rows, logs out, invalidates the
     * session and redirects to /login with Clear-Site-Data: "cache".
     */
    public function destroy(Request $request)
    {
        // Signing out while acting as someone returns to the administrator's
        // own account instead (the device's notifications are left alone).
        if (Impersonation::isActive()) {
            $user = Impersonation::stop($request, ImpersonationLog::END_LOGOUT);

            return $user
                ? redirect()->route($user->can('user-management.view') ? 'users.index' : $user->homeRoute())
                    ->with('success', 'You are back in your own account.')
                : redirect('/login');
        }

        // Shared office PCs: this browser stops getting the account's push
        // notifications. public/js/push.js sends the browser's endpoint
        // (push_endpoint) and unsubscribes it; endpoints turned on during
        // this session are removed too, in case the script did not run.
        $this->forgetPushSubscriptions($request);

        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        // Shared office PCs: the browser drops its cached files for BROMS
        // (the service worker never caches pages; see public/sw.js).
        return redirect('/login')->header('Clear-Site-Data', '"cache"');
    }

    /**
     * Remove the signed-in user's push subscriptions for this browser: the
     * endpoint posted as push_endpoint plus any endpoints this session
     * subscribed (PushSubscriptionController::SESSION_KEY). Values that are
     * not plausible endpoint strings (empty, over 500 chars) are ignored.
     */
    protected function forgetPushSubscriptions(Request $request): void
    {
        $user = $request->user();

        if (! $user) {
            return;
        }

        $endpoints = (array) $request->session()->get(PushSubscriptionController::SESSION_KEY, []);
        $endpoints[] = $request->input('push_endpoint');

        foreach (array_unique(array_filter($endpoints, fn ($endpoint) => is_string($endpoint) && $endpoint !== '' && strlen($endpoint) <= 500)) as $endpoint) {
            // Only this account's row for that endpoint.
            $user->deletePushSubscription($endpoint);
        }
    }

    /**
     * Rate-limit key: lower-cased, transliterated email plus client IP, so
     * case or accent variants of one address share the same counter.
     */
    protected function throttleKey(Request $request): string
    {
        return Str::transliterate(Str::lower((string) $request->input('email')).'|'.$request->ip());
    }
}
