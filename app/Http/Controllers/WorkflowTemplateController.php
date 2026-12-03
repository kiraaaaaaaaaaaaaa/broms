<?php

namespace App\Http\Controllers;

use App\Models\Division;
use App\Models\Office;
use App\Models\OrganizationalUnit;
use App\Models\Position;
use App\Models\Role;
use App\Models\TaskType;
use App\Models\User;
use App\Models\WorkflowStep;
use App\Models\WorkflowTemplate;
use App\Models\WorkflowTemplateAssignee;
use App\Services\TaskWorkflowCatalog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Review workflows (Settings > Setup > Review workflows): templates of
 * ordered review / approval stages, each with its reviewers (a person, role,
 * position, sector/office, division or section). A template is tagged with
 * a process type (PAP, activity, task, budget); Task workflows are the ones
 * tasks and task types run through (TaskWorkflowCatalog).
 *
 * The list (index) needs workflow-templates.view; every write route sits in
 * the organization-management.update group in routes/web.php (the same rule
 * TaskWorkflowCatalog::canBuildWorkflows() uses). A template starts inactive;
 * it can only be activated once every stage has a reviewer, and its stages
 * and reviewers are locked while it is active. Tables: workflow_templates,
 * workflow_steps (WorkflowStep) and their assignees in
 * workflow_template_assignees (WorkflowTemplateAssignee); task_types when a
 * new workflow is linked to a type.
 */
class WorkflowTemplateController extends Controller
{
    /** Kinds of record a workflow can review (workflow_templates.process_type). */
    public const PROCESS_TYPES = ['pap', 'activity', 'task', 'budget'];

    /** Reviewer kinds a stage can be assigned to => [model, label column]. */
    public const ASSIGNMENT_TYPES = [
        'user' => [User::class, 'name'],
        'role' => [Role::class, 'name'],
        'position' => [Position::class, 'title'],
        'office' => [Office::class, 'name'],
        'division' => [Division::class, 'name'],
        'organizational_unit' => [OrganizationalUnit::class, 'name'],
    ];

    /**
     * Back to the template list with this template's stages open
     * (?template={id}#template-{id}), keeping the search, filters and page
     * the person had.
     */
    protected function backToTemplate(WorkflowTemplate $template, string $type, string $message)
    {
        $query = [];
        $previous = url()->previous();

        if (str_starts_with($previous, route('workflow-templates.index'))) {
            parse_str((string) parse_url($previous, PHP_URL_QUERY), $query);
        }

        $query['template'] = $template->id;

        return redirect()
            ->to(route('workflow-templates.index', $query).'#template-'.$template->id)
            ->with($type, $message);
    }

    /*
    |--------------------------------------------------------------------------
    | Workflow Template Directory
    |--------------------------------------------------------------------------
    */

    /**
     * Workflow template list (GET /workflow-templates,
     * workflow-templates.index; workflow-templates.view).
     *
     * Reads templates newest first with their stages, reviewers, creator and
     * the task types that use them, filtered by ?search, ?process_type and
     * ?status, plus the counts and the reviewer options for the "add
     * reviewer" picker. Also carries the "build a workflow for a task type"
     * context (buildingFor()). Returns the workflow-templates.index view.
     */
    public function index(Request $request)
    {
        $query = WorkflowTemplate::withCount('steps')
            ->with([
                'creator',
                'steps.assignees',
                // "Used by task types" on each template.
                'taskTypes' => fn ($q) => $q->orderBy('title'),
            ])
            ->latest();

        // Name or description; "50%" or "a_b" match literally.
        $query->search($request->query('search'));

        if (in_array($request->query('process_type'), self::PROCESS_TYPES, true)) {
            $query->where('process_type', $request->query('process_type'));
        }

        // Link contract: ?status=active|inactive
        if (in_array($request->query('status'), ['active', 'inactive'], true)) {
            $query->where('is_active', $request->query('status') === 'active');
        }

        $templates = $query->paginate($this->perPage($request))->withQueryString();

        $offices = Office::where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name']);

        $counts = [
            'total' => WorkflowTemplate::count(),
            'active' => WorkflowTemplate::where('is_active', true)->count(),
            'inactive' => WorkflowTemplate::where('is_active', false)->count(),
        ];

        // Only the people the page shows: reviewers already on these
        // templates, plus a person picked before a failed save (people are
        // found by typing, lookup.users, so the whole staff list is not
        // needed).
        $userIds = $templates->getCollection()
            ->flatMap(fn (WorkflowTemplate $template) => $template->steps->flatMap->assignees)
            ->where('assignment_type', 'user')
            ->pluck('assignment_id');

        $oldPerson = $request->old('assignment_type') === 'user' ? $request->old('assignment_id') : null;
        if (is_scalar($oldPerson) && ctype_digit((string) $oldPerson)) {
            $userIds->push((int) $oldPerson);
        }

        $users = User::where('is_active', true)
            ->whereIn('id', $userIds->unique()->values()->all())
            ->orderBy('name')
            ->get(['id', 'name']);

        $roles = Role::orderBy('name')->get(['id', 'name']);

        $positions = Position::where('is_active', true)
            ->orderBy('title')
            ->get(['id', 'title']);

        $divisions = Division::where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name']);

        $organizationalUnits = OrganizationalUnit::where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name']);

        return view('workflow-templates.index', array_merge(compact(
            'templates',
            'counts',
            'users',
            'roles',
            'positions',
            'divisions',
            'organizationalUnits',
            'offices'
        ), [
            'building' => $this->buildingFor($request),
            // Links to the Task types list need its own permission (route can:task-types.view).
            'canViewTaskTypes' => (bool) $request->user()?->can('task-types.view'),
        ]));
    }

    /**
     * "Build a workflow for a task type" context, from the query string or
     * the add form:
     *   ?for_type={task type}&link=1      Task types › Create workflow for
     *                                      this type: the new workflow is
     *                                      linked to the type on save
     *   ?for_type={task type}&return=task the task form (opened in a new
     *                                      tab): the person goes back to it
     *                                      and refreshes the workflow list
     *
     * @return array{type:?TaskType, link:bool, return:bool}|null
     */
    private function buildingFor(Request $request): ?array
    {
        $typeId = $request->input('for_type');
        $type = is_scalar($typeId) && ctype_digit((string) $typeId) ? TaskType::find((int) $typeId) : null;
        $return = $request->input('return') === 'task';
        $link = $type !== null && $request->boolean('link') && TaskWorkflowCatalog::canEditTaskTypes($request->user());

        if (! $return && ! $link) {
            return null;
        }

        return ['type' => $type, 'link' => $link, 'return' => $return];
    }

    /** Query string that keeps the building context across redirects. */
    private function buildingQuery(?array $building): array
    {
        if (! $building) {
            return [];
        }

        return array_filter([
            'for_type' => $building['type']?->id,
            'link' => $building['link'] ? 1 : null,
            'return' => $building['return'] ? 'task' : null,
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Create Workflow Template
    |--------------------------------------------------------------------------
    */

    /**
     * Create a workflow template (POST /workflow-templates,
     * workflow-templates.store; organization-management.update).
     *
     * Name must be unique within its process type. The template starts
     * inactive at version 1 with no stages. When opened from "Create
     * workflow for this type" by someone who may edit task types, a new Task
     * workflow is also linked to that type if the type has none yet. Writes
     * workflow_templates (and possibly task_types.workflow_template_id) and
     * redirects to the list with the new template open, keeping the building
     * context.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:150',
            ],
            'process_type' => [
                'required',
                Rule::in(['pap', 'activity', 'task', 'budget']),
            ],
            'description' => [
                'nullable',
                'string',
            ],
        ]);

        $duplicate = WorkflowTemplate::where('name', $validated['name'])
            ->where('process_type', $validated['process_type'])
            ->exists();

        if ($duplicate) {
            return back()
                ->withInput()
                ->withErrors([
                    'name' => 'A workflow template with this name and process type already exists.',
                ]);
        }

        $template = WorkflowTemplate::create([
            'name' => $validated['name'],
            'process_type' => $validated['process_type'],
            'description' => $validated['description'] ?? null,
            'version' => 1,
            'is_active' => false,
            'created_by' => Auth::id(),
        ]);

        $message = "{$template->name} created. Add its stages and reviewers, then activate it.";

        // Task types › "Create workflow for this type": link the new Task
        // workflow to a type that has none (needs task-type edit rights,
        // checked in buildingFor()).
        $building = $this->buildingFor($request);
        $type = $building['type'] ?? null;

        if ($building && $building['link'] && $type && $template->process_type === 'task' && ! $type->workflow_template_id) {
            $type->update(['workflow_template_id' => $template->id]);
            $message = "{$template->name} created and linked to {$type->title}. Add its stages and reviewers, then activate it.";
        }

        return redirect()
            ->to(route('workflow-templates.index', array_merge(['template' => $template->id], $this->buildingQuery($building))).'#template-'.$template->id)
            ->with('success', $message);
    }

    /*
    |--------------------------------------------------------------------------
    | Update Workflow Template
    |--------------------------------------------------------------------------
    */

    /**
     * Save a template's name, process type and description
     * (PUT /workflow-templates/{workflowTemplate}, workflow-templates.update;
     * organization-management.update). Name must stay unique within its
     * process type. Allowed while active, since it does not touch the
     * stages. Redirects back to the template.
     */
    public function update(Request $request, WorkflowTemplate $workflowTemplate)
    {
        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:150',
            ],
            'process_type' => [
                'required',
                Rule::in(['pap', 'activity', 'task', 'budget']),
            ],
            'description' => [
                'nullable',
                'string',
            ],
        ]);

        $duplicate = WorkflowTemplate::where('name', $validated['name'])
            ->where('process_type', $validated['process_type'])
            ->where('id', '!=', $workflowTemplate->id)
            ->exists();

        if ($duplicate) {
            return back()
                ->withInput()
                ->withErrors([
                    'name' => 'A workflow template with this name and process type already exists.',
                ]);
        }

        $workflowTemplate->update($validated);

        return $this->backToTemplate($workflowTemplate, 'success', "{$workflowTemplate->name} saved.");
    }

    /*
    |--------------------------------------------------------------------------
    | Activate / Deactivate Workflow Template
    |--------------------------------------------------------------------------
    */

    /**
     * Activate or deactivate a template
     * (POST /workflow-templates/{workflowTemplate}/toggle-status,
     * workflow-templates.toggle-status; organization-management.update).
     *
     * Activating requires at least one stage and a reviewer on every stage.
     * Writes workflow_templates.is_active and redirects back to the template.
     */
    public function toggleStatus(WorkflowTemplate $workflowTemplate)
    {
        // Only activation is checked: an active workflow must be able to
        // route every stage to someone.
        if (! $workflowTemplate->is_active) {
            $workflowTemplate->load('steps.assignees');

            if ($workflowTemplate->steps->isEmpty()) {
                return $this->backToTemplate($workflowTemplate, 'error', "Add at least one stage to {$workflowTemplate->name} before activating it.");
            }

            foreach ($workflowTemplate->steps as $step) {
                if ($step->assignees->isEmpty()) {
                    return $this->backToTemplate(
                        $workflowTemplate,
                        'error',
                        "The stage {$step->step_name} has no reviewer yet. Add one before activating."
                    );
                }
            }
        }

        $workflowTemplate->update([
            'is_active' => ! $workflowTemplate->is_active,
        ]);

        return $this->backToTemplate(
            $workflowTemplate,
            'success',
            $workflowTemplate->is_active
                ? "{$workflowTemplate->name} activated. Its stages are locked while it is active."
                : "{$workflowTemplate->name} deactivated. Its stages can be changed."
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Delete Workflow Template
    |--------------------------------------------------------------------------
    */

    /**
     * Delete a template (DELETE /workflow-templates/{workflowTemplate},
     * workflow-templates.destroy; organization-management.update).
     *
     * Only an inactive template that no task has used can be deleted;
     * otherwise it should be deactivated. Redirects to the plain list.
     */
    public function destroy(WorkflowTemplate $workflowTemplate)
    {
        if ($workflowTemplate->is_active) {
            return $this->backToTemplate($workflowTemplate, 'error', "Deactivate {$workflowTemplate->name} before deleting it.");
        }
        // Prevent deletion if tasks (including soft-deleted ones) already use
        // this template, so their workflow history stays intact.
        if (
            DB::table('tasks')
                ->where('workflow_template_id', $workflowTemplate->id)
                ->exists()
        ) {
            return $this->backToTemplate(
                $workflowTemplate,
                'error',
                "{$workflowTemplate->name} cannot be deleted because tasks already use it. Deactivate it instead."
            );
        }

        $name = $workflowTemplate->name;
        $workflowTemplate->delete();

        return redirect()
            ->route('workflow-templates.index')
            ->with('success', "{$name} deleted.");
    }

    /*
    |--------------------------------------------------------------------------
    | Add Workflow Stage
    |--------------------------------------------------------------------------
    */

    /**
     * Add a stage at the end of an inactive template
     * (POST /workflow-templates/{workflowTemplate}/steps,
     * workflow-templates.steps.store; organization-management.update).
     *
     * Stores the stage's action (review or approval), completion rule (any
     * or all reviewers), optional due days and which outcomes reviewers may
     * choose (return, reject, not applicable). Writes workflow_steps and
     * redirects back to the template.
     */
    public function storeStep(Request $request, WorkflowTemplate $workflowTemplate)
    {
        if ($workflowTemplate->is_active) {
            return $this->backToTemplate($workflowTemplate, 'error', "Deactivate {$workflowTemplate->name} before changing its stages.");
        }

        $validated = $request->validate([
            'step_name' => ['required', 'string', 'max:150'],
            'action_type' => [
                'required',
                Rule::in(['review', 'approval']),
            ],
            'completion_rule' => [
                'required',
                Rule::in(['any', 'all']),
            ],
            'due_days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'allow_return' => ['nullable', 'boolean'],
            'allow_reject' => ['nullable', 'boolean'],
            'allow_not_applicable' => ['nullable', 'boolean'],
        ]);

        $nextOrder = ((int) $workflowTemplate->steps()->max('step_order')) + 1;

        $step = $workflowTemplate->steps()->create([
            'step_order' => $nextOrder,
            'step_name' => $validated['step_name'],
            'action_type' => $validated['action_type'],
            'completion_rule' => $validated['completion_rule'],
            'due_days' => $validated['due_days'] ?? null,
            'allow_return' => $request->boolean('allow_return'),
            'allow_reject' => $request->boolean('allow_reject'),
            'allow_not_applicable' => $request->boolean('allow_not_applicable'),
        ]);

        return $this->backToTemplate($workflowTemplate, 'success', "Stage {$step->step_name} added. Assign its reviewers next.");
    }

    /*
    |--------------------------------------------------------------------------
    | Update Workflow Stage
    |--------------------------------------------------------------------------
    */

    /**
     * Save a stage of an inactive template
     * (PUT /workflow-templates/{workflowTemplate}/steps/{workflowStep},
     * workflow-templates.steps.update; organization-management.update).
     *
     * Same fields as storeStep(), plus the optional role_id column of the
     * stage. Writes workflow_steps and redirects back to the template; 404
     * when the stage belongs to another template.
     */
    public function updateStep(
        Request $request,
        WorkflowTemplate $workflowTemplate,
        WorkflowStep $workflowStep
    ) {
        if ($workflowTemplate->is_active) {
            return $this->backToTemplate($workflowTemplate, 'error', "Deactivate {$workflowTemplate->name} before changing its stages.");
        }

        // The stage is bound separately from the template, so make sure the
        // URL does not pair a stage with someone else's template.
        abort_unless(
            $workflowStep->workflow_template_id === $workflowTemplate->id,
            404
        );

        $validated = $request->validate([
            'step_name' => ['required', 'string', 'max:255'],
            'role_id' => ['nullable', 'exists:roles,id'],
            'action_type' => ['required', 'in:review,approval'],
            'completion_rule' => ['required', 'in:all,any'],
            'due_days' => ['nullable', 'integer', 'min:1'],
            'allow_return' => ['nullable', 'boolean'],
            'allow_reject' => ['nullable', 'boolean'],
            'allow_not_applicable' => ['nullable', 'boolean'],
        ]);

        $workflowStep->update([
            'step_name' => $validated['step_name'],
            'role_id' => $validated['role_id'] ?? null,
            'action_type' => $validated['action_type'],
            'completion_rule' => $validated['completion_rule'],
            'due_days' => $validated['due_days'] ?? null,
            'allow_return' => $request->boolean('allow_return'),
            'allow_reject' => $request->boolean('allow_reject'),
            'allow_not_applicable' => $request->boolean('allow_not_applicable'),
        ]);

        return $this->backToTemplate($workflowTemplate, 'success', "Stage {$workflowStep->step_name} saved.");
    }

    /*
    |--------------------------------------------------------------------------
    | Delete Workflow Stage
    |--------------------------------------------------------------------------
    */

    /**
     * Delete a stage of an inactive template and renumber the rest
     * (DELETE /workflow-templates/{workflowTemplate}/steps/{workflowStep},
     * workflow-templates.steps.destroy; organization-management.update).
     * Redirects back to the template; 404 when the stage belongs to another
     * template.
     */
    public function destroyStep(
        WorkflowTemplate $workflowTemplate,
        WorkflowStep $workflowStep
    ) {
        if ($workflowTemplate->is_active) {
            return $this->backToTemplate($workflowTemplate, 'error', "Deactivate {$workflowTemplate->name} before deleting its stages.");
        }

        abort_unless(
            $workflowStep->workflow_template_id === $workflowTemplate->id,
            404
        );

        DB::transaction(function () use ($workflowTemplate, $workflowStep) {
            $workflowStep->delete();

            // Close the gap so step_order stays 1..n. Walking upwards never
            // collides with the unique (workflow_template_id, step_order)
            // index, since each stage only moves down into a freed number.

            $remainingSteps = $workflowTemplate->steps()
                ->orderBy('step_order')
                ->get();

            foreach ($remainingSteps as $index => $step) {
                $step->update(['step_order' => $index + 1]);
            }
        });

        return $this->backToTemplate($workflowTemplate, 'success', "Stage {$workflowStep->step_name} deleted.");
    }

    /*
    |--------------------------------------------------------------------------
    | Reorder Workflow Stages
    |--------------------------------------------------------------------------
    */

    /**
     * Save a new stage order for an inactive template
     * (PUT /workflow-templates/{workflowTemplate}/reorder-steps,
     * workflow-templates.steps.reorder; organization-management.update).
     *
     * steps[] must list exactly this template's stage ids, in the new order;
     * a stale or foreign list is refused. Writes step_order in a transaction
     * and redirects back to the template.
     */
    public function reorderSteps(Request $request, WorkflowTemplate $workflowTemplate)
    {
        if ($workflowTemplate->is_active) {
            return $this->backToTemplate($workflowTemplate, 'error', "Deactivate {$workflowTemplate->name} before reordering its stages.");
        }

        $validated = $request->validate([
            'steps' => ['required', 'array', 'min:1'],
            'steps.*' => ['required', 'integer', 'distinct'],
        ]);

        $existingIds = $workflowTemplate->steps()
            ->pluck('id')
            ->sort()
            ->values()
            ->all();

        $submittedIds = collect($validated['steps'])
            ->sort()
            ->values()
            ->all();

        if ($existingIds !== $submittedIds) {
            return $this->backToTemplate($workflowTemplate, 'error', 'The stage order was out of date. Reload the page and try again.');
        }

        DB::transaction(function () use ($validated, $workflowTemplate) {

            $maxOrder = (int) $workflowTemplate->steps()->max('step_order');
            $offset = $maxOrder + count($validated['steps']) + 1;

            // Move all stages to temporary positions first: step_order is
            // unique per template, so swapping in place would collide.
            foreach ($validated['steps'] as $index => $stepId) {
                WorkflowStep::whereKey($stepId)->update([
                    'step_order' => $offset + $index + 1,
                ]);
            }

            // Apply the new order.
            foreach ($validated['steps'] as $index => $stepId) {
                WorkflowStep::whereKey($stepId)->update([
                    'step_order' => $index + 1,
                ]);
            }
        });

        return $this->backToTemplate($workflowTemplate, 'success', 'Stage order saved.');
    }

    /*
    |--------------------------------------------------------------------------
    | Add Reviewer Assignment
    |--------------------------------------------------------------------------
    */

    /**
     * Add a reviewer to a stage of an inactive template
     * (POST /workflow-templates/{workflowTemplate}/steps/{workflowStep}/assignees,
     * workflow-templates.assignees.store; organization-management.update).
     *
     * The reviewer is one of ASSIGNMENT_TYPES plus an id that must exist. A
     * reviewer already on the stage is not added twice; new reviewers get
     * the next review_order. Writes the stage's assignees and redirects back
     * to the template.
     *
     * @param  string  $template  workflow template id from the URL
     * @param  string  $step  stage id from the URL, looked up within $template
     */
    public function storeAssignee(Request $request, string $template, string $step)
    {
        // The page sends one select, "type:id" (for example "role:3"); older
        // forms send assignment_type + assignment_id. Both are accepted.
        $assignee = $request->input('assignee');
        if (is_string($assignee) && str_contains($assignee, ':')) {
            [$type, $id] = explode(':', $assignee, 2);
            $request->merge(['assignment_type' => $type, 'assignment_id' => $id]);
        }

        $validated = $request->validate([
            'assignment_type' => [
                'required',
                Rule::in(array_keys(self::ASSIGNMENT_TYPES)),
            ],
            'assignment_id' => ['required', 'integer'],
        ], [
            'assignment_type.required' => 'Pick a reviewer.',
            'assignment_id.required' => 'Pick a reviewer.',
        ]);

        // Find the workflow template and its corresponding stage
        $workflowTemplate = WorkflowTemplate::findOrFail($template);

        $workflowStep = $workflowTemplate->steps()->findOrFail($step);

        if ($workflowTemplate->is_active) {
            return $this->backToTemplate($workflowTemplate, 'error', "Deactivate {$workflowTemplate->name} before changing its reviewers.");
        }

        [$model] = self::ASSIGNMENT_TYPES[$validated['assignment_type']];

        if (! $model::whereKey($validated['assignment_id'])->exists()) {
            return $this->backToTemplate($workflowTemplate, 'error', 'That reviewer no longer exists. Pick another one.');
        }

        // Check if the reviewer is already assigned
        $alreadyAssigned = $workflowStep->assignees()
            ->where('assignment_type', $validated['assignment_type'])
            ->where('assignment_id', $validated['assignment_id'])
            ->exists();

        if ($alreadyAssigned) {
            return $this->backToTemplate($workflowTemplate, 'info', "That reviewer is already on {$workflowStep->step_name}.");
        }

        // Get the next review order within this stage
        $nextReviewOrder = (int) $workflowStep->assignees()
            ->max('review_order') + 1;

        $workflowStep->assignees()->create([
            'assignment_type' => $validated['assignment_type'],
            'assignment_id' => $validated['assignment_id'],
            'review_order' => $nextReviewOrder,
        ]);

        return $this->backToTemplate($workflowTemplate, 'success', "Reviewer added to {$workflowStep->step_name}.");
    }

    /*
    |--------------------------------------------------------------------------
    | Remove Reviewer Assignment
    |--------------------------------------------------------------------------
    */

    /**
     * Remove a reviewer from a stage of an inactive template
     * (DELETE /workflow-templates/{workflowTemplate}/steps/{workflowStep}/assignees/{assignee},
     * workflow-templates.assignees.destroy; organization-management.update).
     * Redirects back to the template.
     */
    public function destroyAssignee(
        WorkflowTemplate $workflowTemplate,
        WorkflowStep $workflowStep,
        WorkflowTemplateAssignee $assignee
    ) {
        if ($workflowTemplate->is_active) {
            return $this->backToTemplate($workflowTemplate, 'error', "Deactivate {$workflowTemplate->name} before changing its reviewers.");
        }

        // 404 unless the URL's template, stage and reviewer belong together.
        abort_unless(
            $workflowStep->workflow_template_id === $workflowTemplate->id &&
            $assignee->workflow_template_step_id === $workflowStep->id,
            404
        );

        $assignee->delete();

        return $this->backToTemplate($workflowTemplate, 'success', "Reviewer removed from {$workflowStep->step_name}.");
    }
}
