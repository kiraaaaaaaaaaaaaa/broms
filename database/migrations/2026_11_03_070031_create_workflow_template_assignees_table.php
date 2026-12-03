<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Reviewers assigned to a workflow stage. Each row names one user, role,
 * position, division, organizational unit or office through assignment_type +
 * assignment_id (no foreign key, since the target table varies). review_order
 * is added by 2026_11_04_092007.
 */
return new class extends Migration
{
    /**
     * Create workflow_template_assignees unless it already exists.
     */
    public function up(): void
    {
        if (Schema::hasTable('workflow_template_assignees')) {
            return;
        }

        Schema::create('workflow_template_assignees', function (Blueprint $table) {
            $table->id();

            // Column name kept for code compatibility; it stores workflow_steps.id.
            $table->foreignId('workflow_template_step_id')
                ->constrained('workflow_steps')
                ->cascadeOnDelete();

            // user, role, position, division, organizational_unit, office
            $table->string('assignment_type', 30);

            // References the ID of the selected user, role, position,
            // division, organizational unit or office.
            $table->unsignedBigInteger('assignment_id');

            $table->timestamps();

            $table->unique(
                ['workflow_template_step_id', 'assignment_type', 'assignment_id'],
                'wta_step_type_assignment_unique'
            );
        });
    }

    /**
     * Drop workflow_template_assignees.
     */
    public function down(): void
    {
        Schema::dropIfExists('workflow_template_assignees');
    }
};
