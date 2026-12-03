<?php

namespace App\Policies;

use App\Models\PersonalTodo;
use App\Models\User;

/**
 * Personal to-dos and notes are private: only the owner may see or change
 * them. Supervisors and administrators do not get access.
 *
 * Note: AppServiceProvider registers a Gate::before that lets administrators
 * through every ability. MyWorkController therefore calls this policy
 * directly (not through Gate) so that owner-only holds for every role.
 */
class PersonalTodoPolicy
{
    /** See the item: owner only. */
    public function view(User $user, PersonalTodo $item): bool
    {
        return $this->owns($user, $item);
    }

    /** Edit, tick off or reorder the item: owner only. */
    public function update(User $user, PersonalTodo $item): bool
    {
        return $this->owns($user, $item);
    }

    /** Delete the item: owner only. */
    public function delete(User $user, PersonalTodo $item): bool
    {
        return $this->owns($user, $item);
    }

    /** Restore a deleted item: owner only. */
    public function restore(User $user, PersonalTodo $item): bool
    {
        return $this->owns($user, $item);
    }

    /** Compared as integers so a string user_id from the database still matches. */
    private function owns(User $user, PersonalTodo $item): bool
    {
        return (int) $item->user_id === (int) $user->id;
    }
}
