<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adds review_order to stage reviewers. TaskController groups a stage's
 * reviewers by review_order when it creates task reviews;
 * WorkflowTemplateController gives each new reviewer the stage's highest
 * value + 1.
 */
return new class extends Migration
{
    /**
     * Add review_order (default 1) unless the column already exists.
     */
    public function up(): void
    {
        if (Schema::hasColumn('workflow_template_assignees', 'review_order')) {
            return;
        }

        Schema::table('workflow_template_assignees', function (Blueprint $table) {
            $table->unsignedSmallInteger('review_order')
                ->default(1)
                ->after('assignment_id');
        });
    }

    /**
     * Drop review_order when present.
     */
    public function down(): void
    {
        if (Schema::hasColumn('workflow_template_assignees', 'review_order')) {
            Schema::table('workflow_template_assignees', function (Blueprint $table) {
                $table->dropColumn('review_order');
            });
        }
    }
};
