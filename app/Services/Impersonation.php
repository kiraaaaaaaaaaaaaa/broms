<?php

namespace App\Services;

use App\Models\ImpersonationLog;
use App\Models\Role;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;

/**
 * "Act as" another user (plan Step 20).
 *
 * Who: administrators (Super / System Administrator) holding
 * users.impersonate. Whom: any active account that is not an administrator
 * and not themselves (a System Administrator cannot act as a Super or
 * System Administrator; a Super Administrator cannot act as another Super
 * Administrator or a System Administrator).
 *
 * How: the session guard logs in as the person (never "remember me", so the
 * administrator's own remember-me cookie and token are not touched) after
 * the session id and CSRF token are renewed. The session keeps
 * SESSION_KEY = {impersonator_id, target_id, log_id, started_at, last_seen,
 * log_seen}. Visits nobody stopped (browser closed) are ended by
 * closeStale().
 * HandleImpersonation re-checks it on every request and stops it when the
 * administrator or the person lost access, or after IDLE_MINUTES without a
 * request. Stopping signs the administrator back in, verified against the
 * open impersonation_logs row.
 *
 * actorId() is the administrator's id while acting (else null); audit rows
 * store it in acting_by (App\Models\Concerns\RecordsActingBy).
 *
 * Collaborators: ImpersonationController (start / stop / history),
 * HandleImpersonation (per-request checks), NotImpersonating (blocks
 * account-level pages while acting), the "impersonate" gate in
 * AppServiceProvider (canTarget), LookupController (user picker) and the
 * acting banner views (banner). Every visit is an impersonation_logs row.
 * Static only; the class cannot be instantiated.
 */
final class Impersonation
{
    public const PERMISSION = 'users.impersonate';

    public const PERMISSION_DESCRIPTION = 'Act as another user to see and do what they can (administrators only; every visit is logged).';

    public const SESSION_KEY = 'impersonation';

    /** Acting stops by itself after this many minutes without a request. */
    public const IDLE_MINUTES = 60;

    /** How often (seconds) a request copies "last seen" to the log row. */
    private const LOG_SEEN_EVERY = 60;

    /**
     * Extra minutes before closeStale() ends a visit nobody stopped, so it
     * never closes a row the session itself still counts as active (the
     * row's last_seen_at can lag the session by LOG_SEEN_EVERY).
     */
    private const STALE_GRACE_MINUTES = 2;

    /** Session key AuthenticateSession keeps the password hash under. */
    private const PASSWORD_HASH_KEY = 'password_hash_web';

    /** Static helpers only. */
    private function __construct() {}

    /* ------------------------------------------------------------------
     | Rules
     * ------------------------------------------------------------------ */

    /**
     * May this account start acting as someone? Needs an active
     * administrator account that also holds users.impersonate.
     */
    public static function canImpersonate(?User $actor): bool
    {
        return $actor !== null
            && $actor->is_active !== false
            && $actor->isAdmin()
            && $actor->hasPermissionTo(self::PERMISSION);
    }

    /**
     * May $actor act as $target? (gate "impersonate") The target must be
     * someone else, active, and not an administrator. Also re-checked on
     * every request while acting (invalidReason()).
     */
    public static function canTarget(?User $actor, ?User $target): bool
    {
        return $actor !== null
            && $target !== null
            && self::canImpersonate($actor)
            && (int) $target->getKey() !== (int) $actor->getKey()
            && $target->is_active !== false
            && ! self::isProtected($target);
    }

    /**
     * Nobody acts as an administrator: System Administrators cannot pick a
     * Super or System Administrator, Super Administrators cannot pick
     * another Super Administrator or a System Administrator. True when the
     * target holds any Roles::ADMIN role.
     */
    public static function isProtected(User $target): bool
    {
        $names = $target->relationLoaded('roles')
            ? $target->roles->pluck('name')->all()
            : $target->roleNames();

        return array_intersect(Roles::ADMIN, $names) !== [];
    }

    /**
     * The person's main role (Roles::RANK order) for labels, from the
     * loaded roles when they are loaded; "No role" without one.
     */
    public static function roleLabel(User $user): string
    {
        $names = $user->relationLoaded('roles') ? $user->roles->pluck('name')->all() : $user->roleNames();

        foreach (Roles::RANK as $name) {
            if (in_array($name, $names, true)) {
                return $name;
            }
        }

        return $names[0] ?? 'No role';
    }

    /**
     * Accounts $actor may act as, for the user picker (LookupController).
     * The query form of canTarget(); an empty query when $actor may not act
     * as anyone.
     */
    public static function eligibleTargets(User $actor): Builder
    {
        $query = User::query();

        if (! self::canImpersonate($actor)) {
            return $query->whereRaw('1 = 0');
        }

        // is_active NULL counts as active, matching canTarget()'s "!== false".
        return $query
            ->whereKeyNot($actor->getKey())
            ->where(fn (Builder $w) => $w->where('users.is_active', true)->orWhereNull('users.is_active'))
            ->whereDoesntHave('roles', fn (Builder $r) => $r->whereIn('roles.name', Roles::ADMIN));
    }

    /**
     * Roles held by at least one account $actor may act as, most senior
     * first (Roles::RANK, then by name), for the dialog's role filter
     * (partials/act-as-dialog). Empty when $actor may not act as anyone.
     *
     * @return Collection<int, Role>
     */
    public static function eligibleRoles(User $actor): Collection
    {
        if (! self::canImpersonate($actor)) {
            return collect();
        }

        $rank = array_flip(Roles::RANK);

        return Role::query()
            ->whereNotIn('name', Roles::ADMIN)
            ->whereHas('users', fn (Builder $u) => $u->whereIn('users.id', self::eligibleTargets($actor)->select('users.id')))
            ->orderBy('name')
            ->get(['id', 'name'])
            ->sortBy(fn (Role $role) => $rank[$role->name] ?? PHP_INT_MAX)
            ->values();
    }

    /* ------------------------------------------------------------------
     | State
     * ------------------------------------------------------------------ */

    /**
     * The act-as record kept in the session, or null when not acting. A
     * malformed record (a required key missing or not numeric) counts as not
     * acting. Times are Unix timestamps; log_seen defaults to 0.
     *
     * @return array{impersonator_id: int, target_id: int, log_id: int, started_at: int, last_seen: int, log_seen: int}|null
     */
    public static function state(): ?array
    {
        // Guard for a container without the session service. In console,
        // queue and scheduler runs the session is bound but never started,
        // so the get() below finds nothing and returns null.
        if (! app()->bound('session')) {
            return null;
        }

        $state = session()->get(self::SESSION_KEY);

        if (! is_array($state)) {
            return null;
        }

        foreach (['impersonator_id', 'target_id', 'log_id', 'started_at', 'last_seen'] as $key) {
            if (! isset($state[$key]) || ! is_numeric($state[$key])) {
                return null;
            }
        }

        $state['log_seen'] = is_numeric($state['log_seen'] ?? null) ? $state['log_seen'] : 0;

        return array_map('intval', array_intersect_key($state, array_flip(['impersonator_id', 'target_id', 'log_id', 'started_at', 'last_seen', 'log_seen'])));
    }

    /** True while an administrator is acting as someone in this session. */
    public static function isActive(): bool
    {
        return self::state() !== null;
    }

    /** The administrator's id while acting, else null (stored in acting_by). */
    public static function actorId(): ?int
    {
        return self::state()['impersonator_id'] ?? null;
    }

    /** The administrator who is acting, or null. */
    public static function impersonator(): ?User
    {
        $id = self::actorId();

        return $id ? User::find($id) : null;
    }

    /** The impersonation_logs row of the current visit, or null when not acting. */
    public static function log(): ?ImpersonationLog
    {
        $id = self::state()['log_id'] ?? null;

        return $id ? ImpersonationLog::find($id) : null;
    }

    /* ------------------------------------------------------------------
     | Start / stop
     * ------------------------------------------------------------------ */

    /**
     * Sign in as $target. The caller has checked the "impersonate" gate.
     * Opens the impersonation_logs row (reason and user agent cut to 255
     * characters, plus the IP), switches the session to $target and stores the act-as
     * record in the session. Returns the new log row.
     */
    public static function start(Request $request, User $actor, User $target, ?string $reason = null): ImpersonationLog
    {
        // Also ends earlier visits nobody stopped (the scheduler does this
        // too), before the new one is logged.
        self::closeStale();

        $now = now();

        $log = ImpersonationLog::create([
            'impersonator_id' => $actor->getKey(),
            'target_id' => $target->getKey(),
            'reason' => filled($reason) ? mb_substr(trim((string) $reason), 0, 255) : null,
            'ip' => $request->ip(),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 255) ?: null,
            'started_at' => $now,
            'last_seen_at' => $now,
        ]);

        self::switchTo($request, $target);

        $request->session()->put(self::SESSION_KEY, [
            'impersonator_id' => (int) $actor->getKey(),
            'target_id' => (int) $target->getKey(),
            'log_id' => (int) $log->getKey(),
            'started_at' => $now->getTimestamp(),
            'last_seen' => $now->getTimestamp(),
            'log_seen' => $now->getTimestamp(),
        ]);

        return $log;
    }

    /**
     * Stop acting: close the log row and sign the administrator back in.
     * Returns the account signed in afterwards, or null when nobody is
     * (the administrator's account was deactivated or could not be
     * verified against the open log row).
     */
    public static function stop(Request $request, string $endReason = ImpersonationLog::END_MANUAL): ?User
    {
        $state = self::state();
        $request->session()->forget(self::SESSION_KEY);

        if ($state === null) {
            return $request->user();
        }

        // Only sign the administrator back in when the session record agrees
        // with a still-open log row; a tampered or stale record must not be
        // a way into an administrator account.
        $log = ImpersonationLog::find($state['log_id']);
        $verified = $log !== null
            && $log->ended_at === null
            && (int) $log->impersonator_id === $state['impersonator_id']
            && (int) $log->target_id === $state['target_id'];

        if ($log && $log->ended_at === null) {
            $log->forceFill(['ended_at' => now(), 'last_seen_at' => now(), 'end_reason' => $endReason])->save();
        }

        $currentId = Auth::guard('web')->id();

        // Someone else signed in on this session in the meantime: leave them be.
        if ($currentId !== null && (int) $currentId !== $state['target_id']) {
            return $request->user();
        }

        $admin = $verified ? User::find($state['impersonator_id']) : null;

        if ($admin && $admin->is_active !== false) {
            self::switchTo($request, $admin);

            return $admin;
        }

        // No account to go back to: sign out of the borrowed one. The
        // remember-me token of the person is not cycled.
        Auth::guard('web')->logoutCurrentDevice();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return null;
    }

    /**
     * Why acting must stop now (an ImpersonationLog::END_* reason), or null
     * while everything still holds. Checked by HandleImpersonation.
     */
    public static function invalidReason(Request $request): ?string
    {
        $state = self::state();

        if ($state === null) {
            return null;
        }

        $user = $request->user();

        if (! $user || (int) $user->getKey() !== $state['target_id']) {
            return ImpersonationLog::END_REVOKED;
        }

        // Checked before the log row: closeStale() may already have closed
        // the row of an idle visit, and that is still "no activity".
        if (now()->getTimestamp() - $state['last_seen'] > self::IDLE_MINUTES * 60) {
            return ImpersonationLog::END_IDLE;
        }

        $log = ImpersonationLog::find($state['log_id']);

        if (! $log || $log->ended_at !== null
            || (int) $log->impersonator_id !== $state['impersonator_id']
            || (int) $log->target_id !== $state['target_id']) {
            return ImpersonationLog::END_REVOKED;
        }

        // Both accounts as they are now (the signed-in model may have been
        // loaded before an administrator changed it).
        $admin = User::find($state['impersonator_id']);
        $target = User::find($state['target_id']);

        if (! self::canTarget($admin, $target)) {
            return ImpersonationLog::END_REVOKED;
        }

        return null;
    }

    /**
     * Record activity (for the idle timeout), and about once a minute copy
     * it to the log row so closeStale() knows when an abandoned visit ended.
     */
    public static function touch(Request $request): void
    {
        $state = self::state();

        if ($state === null) {
            return;
        }

        $now = now()->getTimestamp();
        $state['last_seen'] = $now;

        if ($now - ($state['log_seen'] ?? 0) >= self::LOG_SEEN_EVERY) {
            $state['log_seen'] = $now;
            ImpersonationLog::whereKey($state['log_id'])
                ->whereNull('ended_at')
                ->update(['last_seen_at' => now()]);
        }

        $request->session()->put(self::SESSION_KEY, $state);
    }

    /**
     * End visits nobody stopped: the browser was closed, or the session
     * expired, so no later request ever reached HandleImpersonation. A visit
     * with no request for IDLE_MINUTES (plus a short grace) is ended as
     * "idle" at last activity + IDLE_MINUTES, the moment it would have
     * stopped by itself. Run by the scheduler (routes/console.php), when
     * acting starts, and before Act-as history is listed.
     *
     * @return int visits closed
     */
    public static function closeStale(): int
    {
        $cutoff = now()->subMinutes(self::IDLE_MINUTES + self::STALE_GRACE_MINUTES);
        $closed = 0;

        ImpersonationLog::query()
            ->whereNull('ended_at')
            ->where(fn (Builder $q) => $q
                ->where('last_seen_at', '<', $cutoff)
                ->orWhere(fn (Builder $w) => $w->whereNull('last_seen_at')->where('started_at', '<', $cutoff)))
            ->orderBy('id')
            ->chunkById(200, function ($logs) use (&$closed) {
                foreach ($logs as $log) {
                    $lastSeen = $log->last_seen_at ?? $log->started_at;
                    $endedAt = $lastSeen->copy()->addMinutes(self::IDLE_MINUTES);

                    $closed += ImpersonationLog::whereKey($log->getKey())
                        ->whereNull('ended_at')
                        ->update([
                            'ended_at' => $endedAt->isFuture() ? now() : $endedAt,
                            'end_reason' => ImpersonationLog::END_IDLE,
                        ]);
                }
            });

        return $closed;
    }

    /**
     * What the "You are acting as" banner shows, or null when not acting.
     *
     * @return array{name: string, role: string, unit: string|null, admin: string|null}|null
     */
    public static function banner(?User $target): ?array
    {
        if (! $target || ! self::isActive()) {
            return null;
        }

        $target->loadMissing(['division:id,name', 'office:id,name', 'organizationalUnit:id,name']);

        return [
            'name' => (string) $target->name,
            'role' => $target->primaryRole() ?? 'No role assigned',
            'unit' => $target->division?->name ?? $target->organizationalUnit?->name ?? $target->office?->name,
            'admin' => self::impersonator()?->name,
        ];
    }

    /**
     * Sign in as $user on the session guard without "remember me", with a
     * new session id and CSRF token. The stored password hash (used by
     * AuthenticateSession, when enabled) is dropped so it is stored again
     * for the new account instead of signing it out.
     */
    private static function switchTo(Request $request, User $user): void
    {
        Auth::guard('web')->login($user);

        $request->session()->forget(self::PASSWORD_HASH_KEY);
        $request->session()->regenerate();
        $request->session()->regenerateToken();
    }
}
