<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * PAP statuses (Draft, Approved, Ongoing, Completed, Cancelled) with their
 * badge colors and display order.
 *
 * Reference data: runs on every `php artisan db:seed` and before the demo
 * data is loaded (SystemModeService::REFERENCE_SEEDERS).
 */
class PapStatusSeeder extends Seeder
{
    /**
     * Insert or update each status by name (sort_order follows the list
     * order, all active). created_at is filled only where it is still empty.
     */
    public function run(): void
    {
        $statuses = [
            ['name' => 'Draft', 'color' => '#64748B', 'description' => 'Being prepared; not yet approved.'],
            ['name' => 'Approved', 'color' => '#2563EB', 'description' => 'Approved for implementation.'],
            ['name' => 'Ongoing', 'color' => '#D97706', 'description' => 'Under implementation.'],
            ['name' => 'Completed', 'color' => '#16A34A', 'description' => 'Implementation completed.'],
            ['name' => 'Cancelled', 'color' => '#DC2626', 'description' => 'Discontinued.'],
        ];

        foreach ($statuses as $order => $status) {
            DB::table('pap_statuses')->updateOrInsert(
                ['name' => $status['name']],
                $status + [
                    'sort_order' => $order + 1,
                    'is_active' => true,
                    'updated_at' => now(),
                ]
            );

            DB::table('pap_statuses')
                ->where('name', $status['name'])
                ->whereNull('created_at')
                ->update(['created_at' => now()]);
        }
    }
}
