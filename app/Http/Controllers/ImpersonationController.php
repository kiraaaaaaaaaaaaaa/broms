<?php

namespace App\Http\Controllers;

use App\Models\ImpersonationLog;
use App\Models\User;
use App\Services\Impersonation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * "Act as" another user (App\Services\Impersonation):
 *
 *   POST /impersonate        start (users.impersonate, not while acting)
 *   POST /impersonate/stop   Return to my account (the borrowed account
 *                            may call it; works only while acting)
 *   GET  /act-as-history     Settings > Access > Act-as history
 *
 * Lets an administrator holding users.impersonate sign in as another
 * account to see or do what that person sees, for support. The session
 * switch and the impersonation_logs audit trail are handled by
 * App\Services\Impersonation; who may be picked is decided by the
 * "impersonate" gate (Impersonation::canTarget: active, not themselves,
 * never an administrator).
 */
class ImpersonationController extends Controller
{
    /**
     * Start acting as the chosen user (POST impersonate.start, form in
     * partials/act-as-dialog). Route requires users.impersonate and that the
     * caller is not already acting; the "impersonate" gate then checks the
     * target. Writes an impersonation_logs row and swaps the signed-in
     * account, then redirects to the target's home page.
     */
    public function start(Request $request): RedirectResponse
    {
        $actor = $request->user();

        $validated = $request->validate([
            'user_id' => ['required', 'integer'],
            'reason' => ['nullable', 'string', 'max:255'],
        ], [
            'user_id.required' => 'Choose the person you want to act as.',
        ]);

        $target = User::find((int) $validated['user_id']);

        if (! $target) {
            return back()->withErrors(['user_id' => 'That account no longer exists.'])->withInput();
        }

        // Checked against the real actor explicitly, before the session is
        // switched to the target.
        Gate::forUser($actor)->authorize('impersonate', $target);

        Impersonation::start($request, $actor, $target, $validated['reason'] ?? null);

        return redirect()->route($target->homeRoute())
            ->with('info', 'You are now acting as '.$target->name.'. Everything you do is recorded as done by you on their behalf. Use "Return to my account" at the top when you are finished.');
    }

    /**
     * "Return to my account" (POST impersonate.stop). Has no permission
     * middleware because the signed-in account at this point is the borrowed
     * one; it only does something while acting. Closes the open
     * impersonation_logs row as a manual end and signs the administrator
     * back in. Redirects to the user list (or their home page), or to login
     * when the original account cannot be restored.
     */
    public function stop(Request $request): RedirectResponse
    {
        // Not acting (e.g. a second click or a stale tab): nothing to undo.
        if (! Impersonation::isActive()) {
            $user = $request->user();

            return redirect()->route($user ? $user->homeRoute() : 'login')
                ->with('info', 'You are already using your own account.');
        }

        $user = Impersonation::stop($request, ImpersonationLog::END_MANUAL);

        if (! $user) {
            return redirect()->route('login')
                ->with('warning', 'Your own account could not be restored. Please sign in again.');
        }

        return redirect()->route($user->can('user-management.view') ? 'users.index' : $user->homeRoute())
            ->with('success', 'You are back in your own account.');
    }

    /**
     * Settings > Access > Act-as history (GET impersonate.index). Route
     * requires users.impersonate and not acting. Lists impersonation_logs,
     * newest first, filterable by administrator (?who=), target (?target=)
     * and start date range (?from=, ?to= as Y-m-d). Returns the
     * impersonation.index view.
     */
    public function index(Request $request): View
    {
        // Visits whose browser was closed are shown as ended, not "Still acting".
        Impersonation::closeStale();

        $query = ImpersonationLog::query()->with([
            'impersonator:id,name,email',
            'target:id,name,email',
        ]);

        $who = $request->query('who');
        $who = is_numeric($who) ? (int) $who : null;
        $target = $request->query('target');
        $target = is_numeric($target) ? (int) $target : null;

        if ($who) {
            $query->where('impersonator_id', $who);
        }

        if ($target) {
            $query->where('target_id', $target);
        }

        $from = $this->date($request->query('from'));
        $to = $this->date($request->query('to'));

        if ($from) {
            $query->where('started_at', '>=', $from->copy()->startOfDay());
        }

        if ($to) {
            $query->where('started_at', '<=', $to->copy()->endOfDay());
        }

        $logs = $query->orderByDesc('started_at')
            ->orderByDesc('id')
            ->paginate($this->perPage($request))
            ->withQueryString();

        // Only people who appear in the history, for the two filters.
        $admins = User::whereIn('id', ImpersonationLog::query()->select('impersonator_id')->whereNotNull('impersonator_id'))
            ->orderBy('name')->get(['id', 'name']);
        $targets = User::whereIn('id', ImpersonationLog::query()->select('target_id')->whereNotNull('target_id'))
            ->orderBy('name')->get(['id', 'name']);

        return view('impersonation.index', [
            'logs' => $logs,
            'admins' => $admins,
            'targets' => $targets,
            'filters' => [
                'who' => $who ? (string) $who : null,
                'target' => $target ? (string) $target : null,
                'from' => $from?->toDateString(),
                'to' => $to?->toDateString(),
            ],
        ]);
    }

    /**
     * Parse a Y-m-d query value; anything else (missing, malformed or an
     * impossible date) is ignored as a filter rather than causing an error.
     */
    private function date(mixed $value): ?Carbon
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        try {
            return Carbon::createFromFormat('Y-m-d', $value)->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }
}
