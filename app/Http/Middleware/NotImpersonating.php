<?php

namespace App\Http\Middleware;

use App\Services\Impersonation;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route middleware "not-impersonating": things an administrator may not do
 * while acting as someone else (the person's password, profile and Google
 * account, the tour, notifications' read state, device notifications,
 * System settings, users and roles, starting another act-as). Answers 403
 * with a plain page that offers "Return to my account".
 *
 * App\Support\Navigation hides links to these routes while acting.
 */
class NotImpersonating
{
    /** Route middleware alias registered in bootstrap/app.php. */
    public const ALIAS = 'not-impersonating';

    /** Shown on the 403 page and in JSON responses. */
    public const MESSAGE = 'You are acting as another user, so this is turned off. Return to your own account to do it.';

    /**
     * Pass through when nobody is acting; otherwise refuse with 403 (JSON
     * message, or the errors.acting-blocked page).
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! Impersonation::isActive()) {
            return $next($request);
        }

        if ($request->expectsJson()) {
            return response()->json(['message' => self::MESSAGE], 403);
        }

        return response()->view('errors.acting-blocked', ['message' => self::MESSAGE], 403);
    }
}
