<?php

namespace App\Http\Middleware;

use App\Models\SystemSetting;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/**
 * After "Switch to Production", until the setup wizard is finished:
 *   - people who can manage the system (system.manage) are sent to the
 *     wizard (Settings > System mode stays open to them);
 *   - everyone else sees a friendly "BROMS is being set up" page;
 *   - signing out and the own profile (change password) always work;
 *     guests are not affected.
 *
 * Appended to the "web" group (bootstrap/app.php). In Demo mode, in an
 * unconfigured system or without the settings table, nothing changes.
 */
class EnsureSystemReady
{
    /**
     * Let the request through when the system is ready (or the route is
     * always allowed); otherwise redirect system managers to setup.index and
     * answer everyone else with the setup.pending page. JSON callers get a
     * 503 with a message instead of a page or redirect.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        // The profile stays open so a kept demo account can change its
        // shared password before anything else. "Stop acting" stays open so
        // an administrator acting as someone can always get back.
        if (! $user || ! SystemSetting::needsSetup() || $request->routeIs('logout', 'profile.*', 'impersonate.stop')) {
            return $next($request);
        }

        $message = 'BROMS is being set up. Please try again later.';

        if (Gate::forUser($user)->allows('system.manage')) {
            // The wizard (setup.*) must stay reachable or the redirect below
            // would loop; System mode (system.*) stays open so a manager can
            // still switch modes (e.g. back to Demo).
            if ($request->routeIs('setup.*', 'system.*')) {
                return $next($request);
            }

            if ($request->expectsJson()) {
                return response()->json(['message' => 'Finish the BROMS setup first.'], 503);
            }

            return redirect()->route('setup.index');
        }

        if ($request->expectsJson()) {
            return response()->json(['message' => $message], 503);
        }

        return response()->view('setup.pending', ['user' => $user], 503);
    }
}
