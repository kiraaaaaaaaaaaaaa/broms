<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A kind of task (table task_types), grouped by `category`, that links to
 * the review workflow template it uses. On the task form, picking a type
 * selects its workflow (TaskController, TaskWorkflowCatalog). Maintained in
 * TaskTypeController behind the task-types.* permissions.
 */
class TaskType extends Model
{
    // TaskType::query()->search($term): admin list search (escaped LIKE).
    use Concerns\Searchable;

    /** @var array<int, string> columns for scopeSearch() */
    protected array $searchColumns = ['title', 'category', 'description'];

    protected $table = 'task_types';

    protected $fillable = [
        'title',
        'description',
        'category',
        'workflow_template_id',
        'is_active',
    ];

    /**
     * Attribute casts.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    /** Review workflow template used for tasks of this type. */
    public function workflowTemplate(): BelongsTo
    {
        return $this->belongsTo(
            WorkflowTemplate::class,
            'workflow_template_id'
        );
    }

    /** Tasks created with this type. */
    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class, 'task_type_id');
    }
}
