<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Review workflow templates managed in WorkflowTemplateController. process_type
 * is one of pap, activity, task or budget; new templates start inactive at
 * version 1. Stages are stored in workflow_steps. The module column is added
 * later by 2026_11_17_000100.
 */
return new class extends Migration
{
    /**
     * Create the workflow_templates table unless it already exists.
     */
    public function up(): void
    {
        if (! Schema::hasTable('workflow_templates')) Schema::create('workflow_templates', function (Blueprint $table) {
            $table->id();

            $table->string('name', 150);
            $table->string('process_type', 50);
            $table->text('description')->nullable();

            $table->unsignedSmallInteger('version')->default(1);

            $table->boolean('is_active')->default(false);

            $table->foreignId('created_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->timestamps();

            $table->index(['process_type', 'is_active']);
            $table->unique(['name', 'process_type', 'version']);
        });
    }

    /**
     * Drop the workflow_templates table.
     */
    public function down(): void
    {
        Schema::dropIfExists('workflow_templates');
    }
};