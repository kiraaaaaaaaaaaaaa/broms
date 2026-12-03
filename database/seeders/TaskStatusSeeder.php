<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Task statuses looked up by name in TaskController / DashboardController,
 * with badge colors and display order. is_terminal marks the statuses that
 * end a task (Completed, Cancelled).
 *
 * Reference data: runs on every `php artisan db:seed` and before the demo
 * data is loaded (SystemModeService::REFERENCE_SEEDERS).
 */
class TaskStatusSeeder extends Seeder
{
    /**
     * Insert or update each status by name; sort_order follows the list
     * order and every status is active.
     */
    public function run(): void
    {
        $statuses = [
            ['name' => 'Pending', 'color' => '#64748B', 'description' => 'Created and waiting to be started.', 'is_terminal' => false],
            ['name' => 'In Progress', 'color' => '#2563EB', 'description' => 'Being worked on by the assignee.', 'is_terminal' => false],
            ['name' => 'For Review', 'color' => '#7C3AED', 'description' => 'Submitted and waiting for reviewers.', 'is_terminal' => false],
            ['name' => 'For Revision', 'color' => '#D97706', 'description' => 'Returned by a reviewer for changes.', 'is_terminal' => false],
            ['name' => 'Completed', 'color' => '#16A34A', 'description' => 'All review steps completed.', 'is_terminal' => true],
            ['name' => 'On Hold', 'color' => '#9CA3AF', 'description' => 'Temporarily paused.', 'is_terminal' => false],
            ['name' => 'Cancelled', 'color' => '#DC2626', 'description' => 'Stopped and will not continue.', 'is_terminal' => true],
        ];

        foreach ($statuses as $order => $status) {
            DB::table('task_statuses')->updateOrInsert(
                ['name' => $status['name']],
                $status + ['sort_order' => $order + 1, 'is_active' => true]
            );
        }
    }
}
