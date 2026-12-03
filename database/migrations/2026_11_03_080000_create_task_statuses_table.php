<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Task status lookup, seeded with the statuses the app looks up by name.
 * The seed runs even when the table already exists and only adds missing
 * names.
 */
return new class extends Migration
{
    /**
     * Create the table when missing, then add any missing default statuses.
     */
    public function up(): void
    {
        if (! Schema::hasTable('task_statuses')) {
            // TaskStatus model sets $timestamps = false.
            Schema::create('task_statuses', function (Blueprint $table) {
                $table->id();

                $table->string('name', 50)->unique();
                $table->string('color', 20)->nullable();
                $table->string('description', 255)->nullable();

                $table->boolean('is_terminal')->default(false);
                $table->unsignedSmallInteger('sort_order')->default(0);
                $table->boolean('is_active')->default(true);

                $table->index(['is_active', 'sort_order']);
            });
        }

        // Lookup values the application resolves by name (TaskController,
        // DashboardController). Without "Pending" no task can be created.
        $defaults = [
            ['name' => 'Pending',      'color' => '#6c757d', 'description' => 'Task created, not yet started.',             'is_terminal' => false, 'sort_order' => 1],
            ['name' => 'In Progress',  'color' => '#0d6efd', 'description' => 'Task is being worked on by the assignee.',   'is_terminal' => false, 'sort_order' => 2],
            ['name' => 'For Review',   'color' => '#fd7e14', 'description' => 'Document forwarded to the review workflow.', 'is_terminal' => false, 'sort_order' => 3],
            ['name' => 'For Revision', 'color' => '#dc3545', 'description' => 'Document returned by a reviewer.',           'is_terminal' => false, 'sort_order' => 4],
            ['name' => 'On Hold',      'color' => '#ffc107', 'description' => 'Task temporarily paused.',                   'is_terminal' => false, 'sort_order' => 5],
            ['name' => 'Completed',    'color' => '#198754', 'description' => 'All reviews and routings are finalized.',    'is_terminal' => true,  'sort_order' => 6],
            ['name' => 'Cancelled',    'color' => '#343a40', 'description' => 'Task was cancelled.',                        'is_terminal' => true,  'sort_order' => 7],
        ];

        foreach ($defaults as $status) {
            // insertOrIgnore relies on the unique index on name, so this is
            // safe to run against a hand-made table that already has rows.
            DB::table('task_statuses')->insertOrIgnore($status + ['is_active' => true]);
        }
    }

    /**
     * Drop the task_statuses table, including the seeded statuses.
     */
    public function down(): void
    {
        Schema::dropIfExists('task_statuses');
    }
};
