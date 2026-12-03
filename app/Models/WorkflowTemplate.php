<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A reusable review workflow (table workflow_templates): an ordered list of
 * stages (WorkflowStep). process_type names the record kind it is for, one
 * of WorkflowTemplateController::PROCESS_TYPES ('pap', 'activity', 'task',
 * 'budget').
 *
 * Managed under Settings > Workflow templates by users with the
 * workflow-templates.* permissions. New templates start inactive at
 * version 1. The task form offers only active 'task' templates that have
 * at least one stage (TaskWorkflowCatalog::choosable()). Task types link to
 * a template through task_types.workflow_template_id.
 */
class WorkflowTemplate extends Model
{
    // WorkflowTemplate::query()->search($term): admin list search (escaped LIKE).
    use Concerns\Searchable;

    /** @var array<int, string> columns for scopeSearch() */
    protected array $searchColumns = ['name', 'description'];

    protected $table = 'workflow_templates';

    protected $fillable = [
        'name',
        'module',
        'process_type',
        'description',
        'version',
        'is_active',
        'created_by',
    ];

    protected $casts = [
        'version' => 'string',
        'is_active' => 'boolean',
    ];

    /** Review stages of this template, in step_order. */
    public function steps(): HasMany
    {
        return $this->hasMany(
            WorkflowStep::class,
            'workflow_template_id'
        )->orderBy('step_order');
    }

    /** User who created the template. */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Task types that use this template as their default review workflow. */
    public function taskTypes(): HasMany
    {
        return $this->hasMany(TaskType::class, 'workflow_template_id');
    }
}
