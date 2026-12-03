<?php

namespace App\Policies;

use App\Models\CalendarEvent;
use App\Models\User;

/**
 * Office calendar entries (plan Step 18).
 *
 *   view                 the entry's visibility (everyone / the user's
 *                        sector / the user's division), or calendar.manage
 *   viewAny, create,
 *   update, delete       calendar.manage
 *
 * Administrators pass every ability through Gate::before
 * (AppServiceProvider), so they see and manage every entry.
 */
class CalendarEventPolicy
{
    /** Open the list of entries to manage: calendar.manage. */
    public function viewAny(User $user): bool
    {
        return $user->hasPermissionTo('calendar.manage');
    }

    /**
     * See one entry: calendar.manage, or the entry is visible to the user
     * (CalendarEvent::isVisibleTo: everyone, the user's sector or division).
     */
    public function view(User $user, CalendarEvent $event): bool
    {
        return $user->hasPermissionTo('calendar.manage') || $event->isVisibleTo($user);
    }

    /** Add an entry: calendar.manage. */
    public function create(User $user): bool
    {
        return $user->hasPermissionTo('calendar.manage');
    }

    /** Edit any entry: calendar.manage (not limited to entries the user created). */
    public function update(User $user, CalendarEvent $event): bool
    {
        return $user->hasPermissionTo('calendar.manage');
    }

    /** Delete any entry: calendar.manage. */
    public function delete(User $user, CalendarEvent $event): bool
    {
        return $user->hasPermissionTo('calendar.manage');
    }
}
