<?php

namespace App\Http\Middleware;

use App\Models\ImpersonationLog;
use App\Services\Impersonation;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * "Act as" (App\Services\Impersonation), re-checked on every request while
 * an administrator is acting as someone. Acting stops by itself, with a
 * plain message, when:
 *   - the administrator was deactivated or no longer holds users.impersonate,
 *   - the person was deactivated or became an administrator,
 *   - the session no longer matches the open log row,
 *   - nothing happened for Impersonation::IDLE_MINUTES.
 *
 * Appended to the "web" group (bootstrap/app.php).
 */
class HandleImpersonation
{
    /**
     * While acting, re-validate the visit: if still valid, refresh its
     * last-activity time and continue; otherwise stop acting (the log row is
     * closed with the reason) and send the administrator back to their own
     * account with a warning (users list when they may view it, else their
     * home page), or to sign-in when they could not be restored. JSON
     * callers get a 409 with the same message.
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasSession() || ! Impersonation::isActive()) {
            return $next($request);
        }

        $reason = Impersonation::invalidReason($request);

        if ($reason === null) {
            Impersonation::touch($request);

            return $next($request);
        }

        $user = Impersonation::stop($request, $reason);

        $message = $reason === ImpersonationLog::END_IDLE
            ? 'Acting as another user stopped after '.Impersonation::IDLE_MINUTES.' minutes without activity. You are back in your own account.'
            : 'Acting as another user stopped because access changed. You are back in your own account.';

        if (! $user) {
            $message = 'Acting as another user stopped and you were signed out. Please sign in again.';
        }

        if ($request->expectsJson()) {
            return response()->json(['message' => $message], 409);
        }

        if (! $user) {
            return redirect()->route('login')->with('warning', $message);
        }

        return redirect()->route($user->can('user-management.view') ? 'users.index' : $user->homeRoute())
            ->with('warning', $message);
    }
}
