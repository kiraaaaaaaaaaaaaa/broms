<?php

namespace App\Services;

use App\Models\Division;
use App\Models\Office;
use App\Models\OrganizationalUnit;
use App\Models\Position;
use App\Models\Role;
use App\Models\TaskType;
use App\Models\User;
use App\Models\WorkflowStep;
use App\Models\WorkflowTemplate;
use Illuminate\Support\Collection;

/**
 * Review workflows offered on the task form (plan Step 15).
 *
 *   usableWorkflow($type)  the type's own workflow when it can be used
 *                          (active, process Task, at least one stage)
 *   choosable()            every workflow a task can use when its type has
 *                          none: active Task templates with stages
 *   preview($template)     the ordered stages with reviewer names / roles,
 *                          for the form, the task types screen and the
 *                          JSON endpoints
 *
 * Who may do what:
 *   canEditTaskTypes   tag a type with a workflow ("Use this workflow for
 *                      all future … tasks"); the task types screen
 *   canBuildWorkflows  open the workflow builder ("Create a custom workflow")
 *
 * Used by TaskController (create, store, show, update, and the
 * workflow-options / task-type preview JSON endpoints), TaskTypeController
 * and WorkflowTemplateController. Reads workflow_templates, workflow_steps
 * and their assignees, plus the reviewer tables in KINDS (users, roles,
 * positions, offices, divisions, organizational_units) for names; writes
 * nothing.
 */
class TaskWorkflowCatalog
{
    /** Reviewer kinds => [model, label column, plain kind label]. */
    private const KINDS = [
        'user' => [User::class, 'name', 'Person'],
        'role' => [Role::class, 'name', 'Role'],
        'position' => [Position::class, 'title', 'Position'],
        'office' => [Office::class, 'name', 'Sector'],
        'division' => [Division::class, 'name', 'Division'],
        'organizational_unit' => [OrganizationalUnit::class, 'name', 'Section'],
    ];

    /** Whether the user may tag a task type with a workflow; false for guests. */
    public static function canEditTaskTypes(?User $user): bool
    {
        // Same permission as the task-types edit route (docs/PERMISSIONS.md).
        return $user !== null && $user->can('task-types.update');
    }

    /** Whether to offer the "Create a custom workflow" link to the builder; false for guests. */
    public static function canBuildWorkflows(?User $user): bool
    {
        // Every workflow-template write route sits behind organization-management.update.
        return $user !== null
            && $user->can('workflow-templates.view')
            && $user->can('organization-management.update');
    }

    /** Whether a template can run a task: active, process Task, at least one stage. */
    public function isUsable(?WorkflowTemplate $template): bool
    {
        if (! $template || ! $template->is_active || $template->process_type !== 'task') {
            return false;
        }

        // Use eager-loaded steps when present to avoid a query per template.
        return $template->relationLoaded('steps')
            ? $template->steps->isNotEmpty()
            : $template->steps()->exists();
    }

    /**
     * The workflow tagged on a task type, or null when it has none or the
     * tagged one is not usable (inactive, not a Task process, or no stages),
     * in which case the form lets the person choose one.
     */
    public function usableWorkflow(TaskType $type): ?WorkflowTemplate
    {
        $template = $type->workflowTemplate;

        return $this->isUsable($template) ? $template : null;
    }

    /**
     * Every usable Task workflow, by name, with stages and assignees loaded
     * for previews. store() also checks a submitted workflow id against this
     * list, so only these can be picked.
     *
     * @return Collection<int, WorkflowTemplate>
     */
    public function choosable(): Collection
    {
        return WorkflowTemplate::query()
            ->where('process_type', 'task')
            ->where('is_active', true)
            ->whereHas('steps')
            ->with('steps.assignees')
            ->orderBy('name')
            ->get();
    }

    /**
     * Ordered stages of a workflow with plain reviewer labels.
     *
     * @return array{id:int, name:string, description:?string, steps: array<int, array{order:int, name:string, action:string, rule:string, reviewers: array<int, array{name:string, kind:string}>}>}
     */
    public function preview(WorkflowTemplate $template): array
    {
        return $this->previews(collect([$template]))[$template->id];
    }

    /**
     * Previews for several templates with one query per reviewer kind.
     * Nulls and duplicates in $templates are ignored. A reviewer whose
     * record no longer exists shows as "Inactive or removed record". The
     * result is keyed by template id, each entry shaped as preview() returns.
     *
     * @param  Collection<int, WorkflowTemplate>  $templates
     * @return array<int, array<string, mixed>>
     */
    public function previews(Collection $templates): array
    {
        $templates = $templates->filter()->unique('id')->values();

        if ($templates->isEmpty()) {
            return [];
        }

        // loadMissing() lives on the Eloquent collection; wrapping lets a
        // plain support collection be eager-loaded in one go.
        (new \Illuminate\Database\Eloquent\Collection($templates->all()))
            ->loadMissing('steps.assignees');

        // Reviewer targets per kind: [kind => [ids]].
        $targets = [];

        foreach ($templates as $template) {
            foreach ($template->steps as $step) {
                foreach ($this->stepTargets($step) as [$kind, $id]) {
                    $targets[$kind][$id] = true;
                }
            }
        }

        $names = [];

        foreach ($targets as $kind => $ids) {
            // Unknown kinds get no lookup; they fall back to a generic label below.
            if (! isset(self::KINDS[$kind])) {
                continue;
            }

            [$model, $column] = self::KINDS[$kind];
            $names[$kind] = $model::query()->whereKey(array_keys($ids))->pluck($column, 'id')->all();
        }

        $previews = [];

        foreach ($templates as $template) {
            $previews[$template->id] = [
                'id' => (int) $template->id,
                'name' => (string) $template->name,
                'description' => $template->description,
                // Stages are renumbered 1..n so gaps in step_order do not show.
                'steps' => $template->steps->sortBy('step_order')->values()->map(fn (WorkflowStep $step, int $i) => [
                    'order' => $i + 1,
                    'name' => (string) $step->step_name,
                    'action' => $step->action_type === 'approval' ? 'Approval' : 'Review',
                    'rule' => $step->completion_rule === 'any' ? 'Any one reviewer completes it' : 'All reviewers must act',
                    'reviewers' => collect($this->stepTargets($step))->map(fn ($target) => [
                        'name' => $names[$target[0]][$target[1]] ?? 'Inactive or removed record',
                        'kind' => self::KINDS[$target[0]][2] ?? ucwords(str_replace('_', ' ', $target[0])),
                    ])->values()->all(),
                ])->all(),
            ];
        }

        return $previews;
    }

    /**
     * [kind, id] pairs a stage is assigned to: its assignees, else the
     * legacy assignment_type / assignment_id, else role_id (same order as
     * TaskController::store builds reviewers).
     *
     * @return array<int, array{0:string, 1:int}>
     */
    private function stepTargets(WorkflowStep $step): array
    {
        if ($step->assignees->isNotEmpty()) {
            return $step->assignees
                ->map(fn ($assignee) => [(string) $assignee->assignment_type, (int) $assignee->assignment_id])
                ->all();
        }

        if ($step->assignment_type && $step->assignment_id) {
            return [[(string) $step->assignment_type, (int) $step->assignment_id]];
        }

        if ($step->role_id) {
            return [['role', (int) $step->role_id]];
        }

        return [];
    }
}
