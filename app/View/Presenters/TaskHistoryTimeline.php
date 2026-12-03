<?php

namespace App\View\Presenters;

use App\Models\Task;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * The task page's History tab: ONE timeline, newest first, built from the
 * task activity log (status changes, reviews, forwarding, reassignment,
 * uploads) and the external routing logs. Rendered by
 * resources/views/tasks/partials/history-timeline.blade.php.
 *
 * Each entry:
 *   at        Carbon|null   when
 *   kind      "task" | "routing"
 *   who       string        the person the action is recorded for
 *   acting_by string|null   the real person when an administrator acted as
 *                           "who" (see actingBy())
 *   action    string        what happened
 *   context   string|null   e.g. "External routing · Finance Division"
 *   from, to  string|null   status change
 *   remarks   string|null
 *   note      string|null
 *   details   array<string,string>  remaining readable label => value pairs
 *
 * Needs the task's activityLogs.user, activityLogs.actingBy,
 * routings.logs.user, routings.logs.actingBy, routings.destinationDivision
 * and routings.destinationOffice loaded.
 * Called by TaskController@show; reads only loaded relations (no queries).
 */
class TaskHistoryTimeline
{
    /** Readable labels for known log detail keys; other keys are humanised from snake_case. */
    private const DETAIL_LABELS = [
        'reviewer' => 'Reviewer',
        'receiving_name' => 'Received by',
        'photo_uploaded' => 'Photo proof',
        'file_name' => 'File',
        'workflow_name' => 'Workflow',
        'workflow_groups_created' => 'Workflow sequences',
        'internal_review_groups_created' => 'Internal review sequences',
        'external_routing_groups_created' => 'External routing sequences',
        'review_order' => 'Sequence',
        'internal_reviewers' => 'Internal reviewers notified',
        'external_routings' => 'External routings opened',
        'previous_assignee_name' => 'Previous primary assignee',
        'new_assignee_name' => 'New primary assignee',
        'forwarded_by' => 'Forwarded by',
        'submitted_by' => 'Submitted by',
        'resubmitted_by' => 'Resubmitted by',
        'updated_by' => 'Updated by',
    ];

    /**
     * Merge the task's activity log and every routing log into one list of
     * entries (shape in the class docblock), newest first; entries without
     * a timestamp sort last.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public static function for(Task $task): Collection
    {
        $entries = collect();

        foreach ($task->activityLogs as $log) {
            $details = is_array($log->details) ? $log->details : [];

            // updateRoutingStatus() writes the same change to the routing log,
            // which renders it with the destination; skip the mirror entry.
            if (
                $log->action === 'External Routing Status Updated'
                && isset($details['routing_id'])
                && $task->routings->contains('id', (int) $details['routing_id'])
            ) {
                continue;
            }

            $entries->push([
                'at' => $log->created_at,
                'kind' => 'task',
                'who' => $log->user->name ?? 'System',
                'acting_by' => self::actingBy($log),
                'action' => $log->action,
                'context' => null,
                'from' => $details['previous_status'] ?? null,
                'to' => $details['new_status'] ?? null,
                'remarks' => $details['remarks'] ?? null,
                'note' => $details['message'] ?? null,
                'details' => self::details($details, [
                    'previous_status',
                    'new_status',
                    'remarks',
                    'message',
                ], $log->user->name ?? null),
            ]);
        }

        foreach ($task->routings as $routing) {
            $destination = $routing->destination_type === 'division'
                ? ($routing->destinationDivision->name ?? 'Division')
                : ($routing->destinationOffice->name ?? 'Office');

            foreach ($routing->logs as $log) {
                $details = is_array($log->details) ? $log->details : [];
                $receiver = $details['receiving_name'] ?? null;

                // A routing log without a user is normally a liaison update made
                // through the QR link (no sign-in); it can also be a row whose
                // user account was deleted (user_id is nullOnDelete).
                // receiving_name is used for "who" when present in details
                // (older rows); the current liaison writer stores the name on
                // the routing, not the log, so these show "Liaison, via QR link".
                $who = $log->user->name
                    ?? ($receiver ? $receiver.' (liaison, via QR link)' : 'Liaison, via QR link');

                $skip = ['previous_status', 'new_status', 'remarks'];

                // When present (older liaison rows) the name is already in "who".
                if (! $log->user) {
                    $skip[] = 'receiving_name';
                }

                $entries->push([
                    'at' => $log->created_at,
                    'kind' => 'routing',
                    'who' => $who,
                    'acting_by' => self::actingBy($log),
                    'action' => $log->action,
                    'context' => 'External routing · '.$destination,
                    'from' => $log->previous_status ?? ($details['previous_status'] ?? null),
                    'to' => $log->new_status ?? ($details['new_status'] ?? null),
                    'remarks' => $log->remarks ?? ($details['remarks'] ?? null),
                    'note' => null,
                    'details' => self::details($details, $skip, $log->user->name ?? null),
                ]);
            }
        }

        return $entries
            ->sortByDesc(fn ($entry) => $entry['at']?->getTimestamp() ?? 0)
            ->values();
    }

    /**
     * The real person behind an entry recorded while an administrator was
     * acting as another user ("by Admin X (acting as Y)"). acting_by is set
     * by RecordsActingBy while an administrator acts as the row's user; null
     * otherwise or when the actingBy relation is not loaded.
     * Reads only an eager-loaded "actingBy" relation (no query per entry).
     */
    private static function actingBy(Model $log): ?string
    {
        if (! $log->getAttribute('acting_by') || ! $log->relationLoaded('actingBy')) {
            return null;
        }

        return $log->getRelation('actingBy')?->name;
    }

    /**
     * Turn a log's details array into label => value strings. Internal ids,
     * timestamps already shown as "when", and the actor's own name are left out.
     *
     * @param  array<string, mixed>  $details  the log's details JSON
     * @param  array<int, string>  $skip  keys already shown elsewhere in the entry
     * @param  string|null  $actorName  the entry's "who", to avoid repeating it
     * @return array<string, string>
     */
    private static function details(array $details, array $skip, ?string $actorName): array
    {
        $out = [];

        foreach ($details as $key => $value) {
            if (
                in_array($key, $skip, true) ||
                $key === 'id' ||
                str_ends_with((string) $key, '_id') ||
                str_ends_with((string) $key, '_ids') ||
                str_ends_with((string) $key, '_at') ||
                $value === null ||
                $value === ''
            ) {
                continue;
            }

            // The actor is already shown as "who".
            if (
                str_ends_with((string) $key, '_by') &&
                $actorName !== null &&
                $value === $actorName
            ) {
                continue;
            }

            if ($key === 'photo_uploaded') {
                $value = filter_var($value, FILTER_VALIDATE_BOOLEAN) ? 'Uploaded' : 'Not uploaded';
            } elseif (is_bool($value)) {
                $value = $value ? 'Yes' : 'No';
            } elseif (is_array($value)) {
                // Lists of ids (and the reviewer / routing lists) mean nothing
                // to a reader, so only their size is shown; nested arrays are dropped.
                $isIdList = $value !== [] && collect($value)->every(fn ($v) => is_int($v) || (is_string($v) && ctype_digit($v)));

                if ($isIdList || in_array($key, ['internal_reviewers', 'external_routings'], true)) {
                    $value = (string) count($value);
                } elseif (collect($value)->every(fn ($v) => is_scalar($v))) {
                    $value = implode(', ', $value);
                } else {
                    continue;
                }
            } elseif (! is_scalar($value)) {
                continue;
            }

            $label = self::DETAIL_LABELS[$key] ?? Str::of((string) $key)->replace('_', ' ')->ucfirst()->toString();

            $out[$label] = (string) $value;
        }

        return $out;
    }
}
