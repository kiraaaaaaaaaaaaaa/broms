<?php

namespace App\Notifications\Concerns;

use App\Services\Impersonation;

/**
 * Notifications sent because of something a person did: when an
 * administrator did it while acting as that person ("Act as",
 * App\Services\Impersonation), the stored data also names the
 * administrator (acting_by, acting_by_name), and NotificationPresenter
 * adds "Done by Admin X while acting as Y." to the message and the push.
 *
 * Call captureActingAdmin() in the constructor: it runs during the request,
 * while the session still says who is acting. The device push is sent later
 * by the queue worker, which has no session, so it reads the captured
 * values instead.
 */
trait RecordsActingAdmin
{
    /** Id of the administrator acting as the sender; null when nobody was acting. */
    public ?int $actingBy = null;

    /** Name of that administrator, captured with the id. */
    public ?string $actingByName = null;

    /**
     * Records who is acting, from the current session. Must run in the
     * constructor (during the request), not in toDatabase()/toWebPush(),
     * which may run later in the queue worker with no session.
     */
    protected function captureActingAdmin(): void
    {
        $this->actingBy = Impersonation::actorId();
        $this->actingByName = $this->actingBy ? Impersonation::impersonator()?->name : null;
    }

    /**
     * Adds acting_by and acting_by_name to the stored payload when an
     * administrator was acting; returns the payload unchanged otherwise.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function withActingAdmin(array $data): array
    {
        if ($this->actingBy === null) {
            return $data;
        }

        return $data + [
            'acting_by' => $this->actingBy,
            'acting_by_name' => $this->actingByName,
        ];
    }
}
