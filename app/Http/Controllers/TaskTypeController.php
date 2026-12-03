<?php

namespace App\Http\Controllers;

use App\Models\TaskType;
use App\Models\WorkflowTemplate;
use App\Services\TaskWorkflowCatalog;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Task types: the catalogue of kinds of task (title, category, description)
 * people pick from when they create a task, each optionally tied to a Task
 * workflow template (WorkflowTemplate, process_type "task") that the task
 * then runs through for review.
 *
 * Index, store, update and destroy (deactivate). Routes check
 * task-types.view (index), task-types.create (store) and task-types.update
 * (update, deactivate) in routes/web.php (docs/PERMISSIONS.md); there is
 * no separate create/edit page, the index uses dialogs. Workflow previews
 * and the "build a workflow" permission come from TaskWorkflowCatalog.
 */
class TaskTypeController extends Controller
{
    /**
     * Task types list (GET /task-types, task-types.index; task-types.view).
     *
     * Reads task_types with their workflow (stages and reviewers), filtered
     * by ?search and ?status, plus the Task workflow templates for the
     * add/edit dialogs and the total/active/inactive counts. Returns the
     * task-types.index view.
     */
    public function index(Request $request, TaskWorkflowCatalog $catalog)
    {
        $status = in_array($request->query('status'), ['active', 'inactive'], true) ? $request->query('status') : null;

        $taskTypes = TaskType::with('workflowTemplate.steps.assignees')
            // Title, category or description; "50%" or "a_b" match literally.
            ->search($request->query('search'))
            // Link contract: ?status=active|inactive
            ->when($status !== null, fn ($query) => $query->where('is_active', $status === 'active'))
            ->orderBy('title')
            ->paginate($this->perPage($request))
            ->withQueryString();

        $workflowTemplates = WorkflowTemplate::where('process_type', 'task')
            ->orderBy('name')
            ->get();

        // Ordered stages and reviewers of each listed type's workflow.
        $previews = $catalog->previews(
            $taskTypes->getCollection()->pluck('workflowTemplate')->filter()
        );

        $counts = [
            'total' => TaskType::count(),
            'active' => TaskType::where('is_active', true)->count(),
            'inactive' => TaskType::where('is_active', false)->count(),
        ];

        return view('task-types.index', [
            'taskTypes' => $taskTypes,
            'workflowTemplates' => $workflowTemplates,
            'counts' => $counts,
            'previews' => $previews,
            'canBuildWorkflows' => TaskWorkflowCatalog::canBuildWorkflows($request->user()),
        ]);
    }

    /**
     * Add a task type from the index dialog (POST /task-types,
     * task-types.store; task-types.create).
     *
     * Titles are unique; new types start active. Writes task_types and
     * redirects back to the list, keeping its search, filters and page.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255', 'unique:task_types,title'],
            'description' => ['nullable', 'string'],
            'category' => ['nullable', 'string', 'max:255'],
            // Optional: without one, people choose a workflow when they
            // create the task (and may keep it for the type).
            'workflow_template_id' => [
                'nullable',
                'exists:workflow_templates,id',
            ],
        ]);

        $validated['is_active'] = true;

        $taskType = TaskType::create($validated);

        return $this->backToList('task-types.index')
            ->with('success', "{$taskType->title} added.");
    }

    /**
     * Save a task type's title, category, description and workflow
     * (PUT/PATCH /task-types/{task_type}, task-types.update;
     * task-types.update). Does not change is_active. Writes task_types and
     * redirects back to the list.
     */
    public function update(Request $request, TaskType $taskType)
    {
        $validated = $request->validate([
            'title' => [
                'required',
                'string',
                'max:255',
                Rule::unique('task_types', 'title')->ignore($taskType->id),
            ],
            'description' => ['nullable', 'string'],
            'category' => ['nullable', 'string', 'max:255'],
            // Optional: without one, people choose a workflow when they
            // create the task (and may keep it for the type).
            'workflow_template_id' => [
                'nullable',
                'exists:workflow_templates,id',
            ],
        ]);

        $taskType->update($validated);

        return $this->backToList('task-types.index')
            ->with('success', "{$taskType->title} saved.");
    }

    /**
     * Deactivate a task type (DELETE /task-types/{task_type},
     * task-types.destroy; task-types.update).
     *
     * The row is kept, only is_active is set to false, so existing tasks of
     * this type keep their type; it is just no longer offered for new tasks.
     * Redirects back to the list (dropping the page when a status filter may
     * now hide the row).
     */
    public function destroy(TaskType $taskType)
    {
        $taskType->update([
            'is_active' => false,
        ]);

        return $this->backToList('task-types.index', statusChanged: true)
            ->with('success', "{$taskType->title} deactivated. It is no longer offered for new tasks.");
    }
}
