<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Creates `workflow_steps` (the table the WorkflowStep model and the
 * task_routings FK use). The filename is kept for migration history.
 *
 * Each row is one ordered stage of a workflow template (step_order is unique
 * per template). The stage's reviewers are stored in
 * workflow_template_assignees.
 */
return new class extends Migration
{
    /**
     * Create workflow_steps unless it already exists.
     */
    public function up(): void
    {
        if (Schema::hasTable('workflow_steps')) {
            return;
        }

        Schema::create('workflow_steps', function (Blueprint $table) {
            $table->id();

            $table->foreignId('workflow_template_id')
                ->constrained('workflow_templates')
                ->cascadeOnDelete();

            // roles is created by an earlier migration (2026_11_02_000140).
            $table->foreignId('role_id')
                ->nullable()
                ->constrained('roles')
                ->nullOnDelete();

            $table->unsignedInteger('step_order');
            $table->string('step_name', 255);

            // Legacy direct assignment: user, role, position, division,
            // organizational_unit or office.
            $table->string('assignment_type', 30)->nullable();
            $table->unsignedBigInteger('assignment_id')->nullable();

            $table->string('action_type', 20)->default('review');   // review | approval
            $table->string('completion_rule', 10)->default('all');  // any | all

            $table->unsignedSmallInteger('due_days')->nullable();

            $table->boolean('allow_return')->default(true);
            $table->boolean('allow_reject')->default(false);
            $table->boolean('allow_not_applicable')->default(false);
            $table->boolean('is_required')->default(true);

            $table->timestamps();

            $table->unique(['workflow_template_id', 'step_order']);
            $table->index(['assignment_type', 'assignment_id']);
        });
    }

    /**
     * Drop workflow_steps.
     */
    public function down(): void
    {
        Schema::dropIfExists('workflow_steps');
    }
};
