<?php

namespace App\View\Presenters;

use App\Models\Task;
use Illuminate\Support\Collection;

/**
 * The task page's review workflow stepper: the workflow sequences in
 * order, each with its internal reviewers and external routings and one
 * state:
 *   done      every reviewer / routing is Completed or Not Applicable
 *   returned  someone in the step returned the task for revision
 *   current   the step the task is at now (WorkflowProgressService::activeGroupSummary)
 *   pending   not reached yet
 *
 * Needs reviews.reviewer, reviews.workflowStep, routings.workflowStep,
 * routings.destinationDivision and routings.destinationOffice loaded.
 * Called by TaskController@show for the Review tab; reads only loaded
 * relations (no queries).
 */
class TaskReviewSteps
{
    /** Review / routing statuses that count as finished for a step. */
    public const DONE_STATUSES = ['Completed', 'Not Applicable'];

    /** Badge text per step state. */
    public const STATE_LABELS = [
        'done' => 'Done',
        'returned' => 'Returned for revision',
        'current' => 'Current step',
        'pending' => 'Not reached yet',
    ];

    /**
     * Group the task's reviews and routings by review_order into numbered
     * steps and give each its state. "any_one" marks a step with several
     * reviewers whose workflow step completes when any one of them acts
     * (completion_rule "any").
     *
     * @param  int|null  $activeOrder  review_order of the active group from
     *                                 WorkflowProgressService::activeGroupSummary(); null when none
     * @param  bool  $forwarded  whether the assignee has already forwarded the task to that group
     * @return list<array{
     *     number: int, order: int, title: string, state: string, state_label: string,
     *     forwarded: bool, any_one: bool, reviews: Collection, routings: Collection
     * }>
     */
    public static function for(Task $task, ?int $activeOrder, bool $forwarded): array
    {
        $reviews = $task->reviews->groupBy(fn ($review) => (int) $review->review_order);
        $routings = $task->routings->groupBy(fn ($routing) => (int) $routing->review_order);

        $orders = $reviews->keys()->merge($routings->keys())->unique()->sort()->values();

        $steps = [];

        foreach ($orders as $index => $order) {
            $stepReviews = ($reviews->get($order) ?? collect())->values();
            $stepRoutings = ($routings->get($order) ?? collect())->values();
            $items = $stepReviews->concat($stepRoutings);

            $returned = $items->contains(fn ($item) => in_array($item->status, ['Returned', 'For Revision'], true));
            $done = $items->isNotEmpty() && $items->every(fn ($item) => in_array($item->status, self::DONE_STATUSES, true));
            $current = $activeOrder !== null && (int) $order === (int) $activeOrder;

            // Precedence: a return wins over everything so the step that sent
            // the task back stays flagged even if it is also the active one.
            $state = match (true) {
                $returned => 'returned',
                $done => 'done',
                $current => 'current',
                default => 'pending',
            };

            $named = $items->first(fn ($item) => filled($item->workflowStep?->step_name));

            $steps[] = [
                'number' => $index + 1,
                'order' => (int) $order,
                'title' => $named?->workflowStep?->step_name
                    ?? ($stepReviews->isNotEmpty() ? 'Review' : 'External routing'),
                'state' => $state,
                'state_label' => $state === 'current' && ! $forwarded
                    ? 'Next: waiting to be forwarded'
                    : self::STATE_LABELS[$state],
                'forwarded' => $current && $forwarded,
                'any_one' => $stepReviews->count() > 1
                    && $stepReviews->contains(fn ($review) => $review->workflowStep?->completion_rule === 'any'),
                'reviews' => $stepReviews,
                'routings' => $stepRoutings,
            ];
        }

        return $steps;
    }
}
