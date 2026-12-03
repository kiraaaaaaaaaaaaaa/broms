<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One reviewer target of a workflow stage (table workflow_template_assignees).
 *
 * assignment_type says what assignment_id points at: 'user', 'role',
 * 'position', 'office', 'division' or 'organizational_unit'
 * (WorkflowTemplateController::ASSIGNMENT_TYPES). It is a polymorphic id
 * without a morph map, so only the relation matching assignment_type is
 * meaningful; the others resolve the same id against the wrong table.
 * review_order orders the reviewers within the stage.
 */
class WorkflowTemplateAssignee extends Model
{
    protected $table = 'workflow_template_assignees';

    protected $fillable = [
        'workflow_template_step_id',
        'assignment_type',
        'assignment_id',
        'review_order',
    ];

    protected $casts = [
        'assignment_id' => 'integer',
        'review_order' => 'integer',
    ];

    /** Stage this reviewer target belongs to. */
    public function workflowStep(): BelongsTo
    {
        return $this->belongsTo(
            WorkflowStep::class,
            'workflow_template_step_id'
        );
    }

    /** Target user, when assignment_type is 'user'. */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assignment_id');
    }

    /** Target role, when assignment_type is 'role'. */
    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class, 'assignment_id');
    }

    /** Target position, when assignment_type is 'position'. */
    public function position(): BelongsTo
    {
        return $this->belongsTo(Position::class, 'assignment_id');
    }

    /** Target division, when assignment_type is 'division'. */
    public function division(): BelongsTo
    {
        return $this->belongsTo(Division::class, 'assignment_id');
    }

    /** Target section, when assignment_type is 'organizational_unit'. */
    public function organizationalUnit(): BelongsTo
    {
        return $this->belongsTo(
            OrganizationalUnit::class,
            'assignment_id'
        );
    }

    /** Target sector (office), when assignment_type is 'office'. */
    public function office(): BelongsTo
    {
        return $this->belongsTo(Office::class, 'assignment_id');
    }
}