<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One review stage of a workflow template (table workflow_steps), managed
 * under Settings > Workflow templates (WorkflowTemplateController). When a
 * task is created from a task type linked to the template, each stage
 * becomes the task's review chain in step_order.
 *
 * Key columns:
 *   action_type          'review' or 'approval'
 *   completion_rule      'all' (every reviewer must act) or 'any' (one
 *                        reviewer completes the stage); read by
 *                        WorkflowProgressService and TaskReviewSteps
 *   due_days             days a reviewer has to act (nullable)
 *   allow_return / allow_reject / allow_not_applicable / is_required
 *                        which reviewer actions the stage offers
 *
 * Who reviews a stage is resolved by TaskWorkflowCatalog::stepTargets():
 * the assignees() rows first, else the legacy single assignment_type /
 * assignment_id pair, else role_id.
 */
class WorkflowStep extends Model
{
    protected $table = 'workflow_steps';

    protected $fillable = [
        'workflow_template_id',
        'role_id',
        'step_order',
        'step_name',
        'assignment_type',
        'assignment_id',
        'action_type',
        'completion_rule',
        'due_days',
        'allow_return',
        'allow_reject',
        'allow_not_applicable',
        'is_required',
    ];

    protected $casts = [
        'step_order' => 'integer',
        'due_days' => 'integer',
        'assignment_id' => 'integer',
        'role_id' => 'integer',
        'allow_return' => 'boolean',
        'allow_reject' => 'boolean',
        'allow_not_applicable' => 'boolean',
        'is_required' => 'boolean',
    ];

    /** Template this stage belongs to. */
    public function workflowTemplate(): BelongsTo
    {
        return $this->belongsTo(
            WorkflowTemplate::class,
            'workflow_template_id'
        );
    }

    /**
     * Reviewers assigned to this stage (user, role, position, office,
     * division or section), in review_order.
     */
    public function assignees(): HasMany
    {
        return $this->hasMany(
            WorkflowTemplateAssignee::class,
            'workflow_template_step_id'
        )->orderBy('review_order');
    }

    /** Legacy role-based reviewer, used only when the stage has no assignees or assignment pair. */
    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class, 'role_id');
    }
}