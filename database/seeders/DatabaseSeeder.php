<?php

namespace Database\Seeders;

use App\Models\SystemSetting;
use App\Services\SystemModeService;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

/**
 * Entry point for `php artisan db:seed`. Always seeds reference data and
 * access control (permissions, roles, task and PAP statuses, document
 * categories). Seeds the demo organization, accounts and sample work
 * (SystemModeService::DEMO_SEEDERS) only when seedsDemoData() allows it
 * and no real records would be mixed in. Model events are muted while it
 * runs (WithoutModelEvents).
 */
class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database. The permission seeders run before
     * RoleSeeder, which grants those permissions by role. After demo data is
     * loaded the system is switched to Demo mode (and setup marked done).
     */
    public function run(): void
    {
        // Reference data and access control (safe for every environment).
        $this->call([
            UserManagementPermissionSeeder::class,
            RoleManagementPermissionSeeder::class,
            OrganizationalManagementPermissionSeeder::class,
            TaskTypePermissionSeeder::class,
            FiscalYearManagementPermissionSeeder::class,
            WorkflowTemplatePermissionSeeder::class,
            FundSourceManagementPermissionSeeder::class,
            ProgramManagementPermissionSeeder::class,
            OutputManagementPermissionSeeder::class,
            SystemManagementPermissionSeeder::class,
            CalendarPermissionSeeder::class,
            PermissionSeeder::class,
            RoleSeeder::class,
            TaskStatusSeeder::class,
            PapStatusSeeder::class,
            DocumentCategorySeeder::class,
        ]);

        // Demo organization, accounts and sample work data.
        if ($this->seedsDemoData()) {
            // Never mix demo records into real work (same rule as the
            // "Load demo data" button).
            $blocked = app(SystemModeService::class)->demoBlockedReason();

            if ($blocked !== null) {
                $this->command?->warn('Demo data skipped: '.$blocked);

                return;
            }

            $this->call(SystemModeService::DEMO_SEEDERS);

            // Demo data means Demo mode (strip, demo accounts on sign-in).
            if (! SystemSetting::isDemo()) {
                SystemSetting::set(SystemSetting::MODE, SystemSetting::MODE_DEMO);
                SystemSetting::set(SystemSetting::SETUP_COMPLETED_AT, now()->toIso8601String());
            }
        }
    }

    /**
     * Production never seeds demo data, whatever SEED_DEMO_DATA says.
     * Otherwise SEED_DEMO_DATA (true/false) wins when it is set; without it
     * Demo mode seeds demo data and a system with no mode chosen yet follows
     * APP_ENV (local, development and testing get demo data). Either way
     * demoBlockedReason() still refuses over real work or set-up records.
     */
    protected function seedsDemoData(): bool
    {
        if (SystemSetting::isProduction()) {
            return false;
        }

        $flag = config('bro360.seed_demo_data');

        if ($flag !== null && $flag !== '') {
            return filter_var($flag, FILTER_VALIDATE_BOOLEAN);
        }

        return SystemSetting::isDemo()
            || app()->environment(['local', 'development', 'testing']);
    }
}
