<?php

namespace App\Models\Concerns;

use App\Models\User;
use App\Services\Impersonation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Audit / history rows (task_activity_logs, task_routing_logs,
 * document_access_logs, budget_audit_logs, task_comments): while an administrator is
 * acting as another user ("Act as", App\Services\Impersonation), every row
 * created gets acting_by = the administrator, so history shows the real
 * person: "Aida Admin (acting as Jamal Usman)".
 *
 * The row's own user_id stays the account the action was done as, so
 * workflows behave exactly as they do for that person.
 */
trait RecordsActingBy
{
    /**
     * Registered by Eloquent for every model using the trait: on "creating",
     * fill acting_by with the acting administrator's id when an act-as visit
     * is open. Rows outside acting are left with acting_by null.
     */
    public static function bootRecordsActingBy(): void
    {
        static::creating(function (Model $model): void {
            // A value the caller set itself is kept.
            if ($model->getAttribute('acting_by') !== null) {
                return;
            }

            $actorId = Impersonation::actorId();

            if ($actorId !== null) {
                $model->setAttribute('acting_by', $actorId);
            }
        });
    }

    /** The administrator who did this while acting as the row's user. */
    public function actingBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acting_by');
    }

    /**
     * Who did it, in words: "Jamal Usman", or "Aida Admin (acting as Jamal
     * Usman)" for a row written while acting. Expects the model to have a
     * user() relation for the account the action was done as.
     */
    public function actorName(string $fallback = 'Deleted user'): string
    {
        $name = $this->user?->name ?? $fallback;

        $admin = $this->getAttribute('acting_by') ? $this->actingBy : null;

        return $admin ? $admin->name.' (acting as '.$name.')' : $name;
    }
}
