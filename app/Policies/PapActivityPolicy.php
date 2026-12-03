<?php

namespace App\Policies;

use App\Models\Pap;
use App\Models\PapActivity;
use App\Models\User;
use App\Services\PapScope;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Builder;

/**
 * PAP activities follow the scope of their parent PAP (PapScope):
 *
 *   view    activities.view, and the activity is visible to the user
 *           (PapActivity::scopeVisibleTo: parent PAP in the user's sector /
 *           division / section / own PAPs, or the user is the activity's
 *           focal person or creator).
 *   create  activities.create. The PAP picked must be one the user manages.
 *   update  activities.update, and the parent PAP is one the user manages.
 *   delete  activities.delete, and the parent PAP is one the user manages.
 *           ActivityController::destroy also refuses while tasks exist.
 *
 * "Manages" = visible PAP that is in the user's division (admins: all;
 * Sector Heads: their sector). Same organisational rule as
 * PapScope::canManage, narrowed to PAPs the user can see.
 *
 * Administrators pass every check through Gate::before.
 */
class PapActivityPolicy
{
    public function __construct(private PapScope $scope)
    {
    }

    /** Open the activities list: activities.view. Rows are filtered by PapActivity::visibleTo(). */
    public function viewAny(User $user): bool
    {
        return $user->hasPermissionTo('activities.view');
    }

    /**
     * Open one activity: activities.view and the activity is in
     * PapActivity::visibleTo(). Denials carry a message saying which rule failed.
     */
    public function view(User $user, PapActivity $activity): Response
    {
        if (!$user->hasPermissionTo('activities.view')) {
            return Response::deny('Your role cannot view PAP activities.');
        }

        return PapActivity::query()->visibleTo($user)->whereKey($activity->getKey())->exists()
            ? Response::allow()
            : Response::deny('This activity belongs to a PAP outside your sector, division or section.');
    }

    /**
     * Open the new-activity form: activities.create. Which PAP may be picked
     * is checked against manageablePaps() by ActivityController.
     */
    public function create(User $user): bool
    {
        return $user->hasPermissionTo('activities.create');
    }

    /** Edit an activity: activities.update and the parent PAP is one the user manages. */
    public function update(User $user, PapActivity $activity): Response
    {
        if (!$user->hasPermissionTo('activities.update')) {
            return Response::deny('Your role cannot edit PAP activities.');
        }

        return $this->managesPapOf($user, $activity)
            ? Response::allow()
            : Response::deny('You can only change activities of PAPs in your own division (Sector Heads: your sector).');
    }

    /**
     * Delete an activity: activities.delete and the parent PAP is one the
     * user manages. The "no tasks yet" rule is ActivityController::destroy's.
     */
    public function delete(User $user, PapActivity $activity): Response
    {
        if (!$user->hasPermissionTo('activities.delete')) {
            return Response::deny('Your role cannot delete PAP activities.');
        }

        return $this->managesPapOf($user, $activity)
            ? Response::allow()
            : Response::deny('You can only delete activities of PAPs in your own division (Sector Heads: your sector).');
    }

    /**
     * PAPs the user may attach activities to, edit or delete them under.
     *
     * @return Builder<Pap>
     */
    public function manageablePaps(User $user): Builder
    {
        $query = $this->scope->paps($user);

        // Admins and Sector Heads manage every PAP they can see. Everyone
        // else is narrowed to visible PAPs of their own division; a user
        // with no division manages none.
        return match ($this->scope->level($user)) {
            'all', 'sector' => $query,
            default => $user->division_id
                ? $query->where('paps.division_id', $user->division_id)
                : $query->whereRaw('1 = 0'),
        };
    }

    /** The activity has a parent PAP and it is in manageablePaps(). */
    private function managesPapOf(User $user, PapActivity $activity): bool
    {
        return $activity->pap_id !== null
            && $this->manageablePaps($user)->whereKey($activity->pap_id)->exists();
    }
}
