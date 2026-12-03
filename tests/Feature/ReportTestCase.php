<?php

namespace Tests\Feature;

use App\Models\BudgetAllocation;
use App\Models\BudgetTransaction;
use App\Models\Pap;
use App\Models\PapActivity;
use App\Models\Role;
use App\Models\Task;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Shared fixtures for report, PAP, activity and reminder tests.
 *
 * Organisation: two offices, ROS (Revenue Operations Sector) with the
 * Revenue Operations Division (ROD) and its Assessment Section, and ODG
 * (Office of the Director General) with the Legal Division (LD). FY2026
 * (Active), fund source GAAB, one program and output category; ids are in
 * $ids (ros, odg, rod, ld, unit, fy, fund, program, output).
 *
 * Users: admin (System Administrator, LD), sectorHead, divisionHead,
 * supervisor and staff (ROD; the last two in the Assessment Section),
 * otherDivisionHead and legalStaff (LD).
 *
 * PAP-T-001 (papRod, ROD, focal: supervisor) has the "Tax Caravan
 * Cotabato" activity, two staff tasks (completedTask and overdueTask, due
 * 5 days ago) and a PHP 1,000,000 MOOE line with a 400,000 obligation and
 * a 100,000 disbursement. PAP-T-002 (papLd, LD) has one legalStaff task
 * and a 500,000 line.
 */
abstract class ReportTestCase extends TestCase
{
    use RefreshDatabase;

    protected array $ids = [];

    protected User $admin;
    protected User $sectorHead;
    protected User $divisionHead;
    protected User $otherDivisionHead;
    protected User $supervisor;
    protected User $staff;
    protected User $legalStaff;

    protected Pap $papRod;
    protected Pap $papLd;
    protected Task $overdueTask;
    protected Task $completedTask;

    /**
     * Seeds permissions and roles, then builds the shared organisation, users,
     * PAPs, tasks and budget described on the class.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([PermissionSeeder::class, RoleSeeder::class]);

        $now = now();

        foreach (['Pending', 'In Progress', 'For Review', 'For Revision', 'On Hold', 'Completed', 'Cancelled'] as $i => $name) {
            DB::table('task_statuses')->updateOrInsert(['name' => $name], [
                'sort_order' => $i + 1,
                'is_active' => true,
                'is_terminal' => in_array($name, ['Completed', 'Cancelled'], true),
            ]);
        }

        $ros = DB::table('offices')->insertGetId(['code' => 'ROS', 'name' => 'Revenue Operations Sector', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        $odg = DB::table('offices')->insertGetId(['code' => 'ODG', 'name' => 'Office of the Director General', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        $rod = DB::table('divisions')->insertGetId(['office_id' => $ros, 'code' => 'ROD', 'name' => 'Revenue Operations Division', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        $ld = DB::table('divisions')->insertGetId(['office_id' => $odg, 'code' => 'LD', 'name' => 'Legal Division', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        $unit = DB::table('organizational_units')->insertGetId(['division_id' => $rod, 'name' => 'Assessment Section', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);

        $fy = DB::table('fiscal_years')->insertGetId(['year' => 2026, 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'status' => 'Active', 'created_at' => $now, 'updated_at' => $now]);
        $fund = DB::table('fund_sources')->insertGetId(['code' => 'GAAB', 'name' => 'General Appropriations Act of the Bangsamoro', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        $program = DB::table('programs')->insertGetId(['name' => 'Revenue Generation Program', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        $output = DB::table('output_categories')->insertGetId(['program_id' => $program, 'name' => 'Taxpayer services', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);

        $this->ids = compact('ros', 'odg', 'rod', 'ld', 'unit', 'fy', 'fund', 'program', 'output');

        $this->admin = $this->makeUser('System Administrator', $odg, $ld, null, 'Aida Admin');
        $this->sectorHead = $this->makeUser('Sector Head', $ros, $rod, null, 'Amina Salik');
        $this->divisionHead = $this->makeUser('Division Head', $ros, $rod, null, 'Faisal Abas');
        $this->otherDivisionHead = $this->makeUser('Division Head', $odg, $ld, null, 'Lina Legal');
        $this->supervisor = $this->makeUser('Supervisor', $ros, $rod, $unit, 'Norhaya Ibrahim');
        $this->staff = $this->makeUser('Staff', $ros, $rod, $unit, 'Jamal Usman');
        $this->legalStaff = $this->makeUser('Staff', $odg, $ld, null, 'Omar Legal');

        $this->papRod = $this->makePap('PAP-T-001', 'Business Tax Mapping', $rod, $this->supervisor);
        $this->papLd = $this->makePap('PAP-T-002', 'Revenue Code IRR Review', $ld, $this->otherDivisionHead);

        $activity = PapActivity::create([
            'pap_id' => $this->papRod->id,
            'title' => 'Tax Caravan Cotabato',
            'location' => 'Cotabato City',
            'start_date' => now()->subDays(20)->toDateString(),
            'end_date' => now()->addDays(5)->toDateString(),
            'status' => 'Ongoing',
        ]);

        $this->completedTask = $this->makeTask($this->papRod, $this->staff, 'Completed', now()->subDays(10), $activity->id, now()->subDays(12));
        $this->overdueTask = $this->makeTask($this->papRod, $this->staff, 'In Progress', now()->subDays(5), $activity->id);
        $this->makeTask($this->papLd, $this->legalStaff, 'In Progress', now()->subDays(2));

        $line = BudgetAllocation::create([
            'pap_id' => $this->papRod->id,
            'fiscal_year_id' => $fy,
            'fund_source_id' => $fund,
            'expense_class' => 'MOOE',
            'object_code' => '5-02-02-010',
            'particulars' => 'Training expenses',
            'allocated_amount' => 1000000,
        ]);
        BudgetTransaction::create(['budget_allocation_id' => $line->id, 'pap_id' => $this->papRod->id, 'type' => 'Obligation', 'transaction_date' => now()->subDays(30)->toDateString(), 'reference_no' => 'ORS-T-0001', 'amount' => 400000]);
        BudgetTransaction::create(['budget_allocation_id' => $line->id, 'pap_id' => $this->papRod->id, 'type' => 'Disbursement', 'transaction_date' => now()->subDays(10)->toDateString(), 'reference_no' => 'DV-T-0001', 'amount' => 100000]);
        $line->recalculateTotals();

        BudgetAllocation::create([
            'pap_id' => $this->papLd->id,
            'fiscal_year_id' => $fy,
            'fund_source_id' => $fund,
            'expense_class' => 'MOOE',
            'particulars' => 'Consultations',
            'allocated_amount' => 500000,
        ]);
    }

    /**
     * Creates a user in the given office/division/unit holding $role (looked
     * up by name) and returns a fresh instance.
     */
    protected function makeUser(string $role, ?int $officeId, ?int $divisionId, ?int $unitId, string $name): User
    {
        $user = User::factory()->create([
            'name' => $name,
            'office_id' => $officeId,
            'division_id' => $divisionId,
            'organizational_unit_id' => $unitId,
        ]);

        $user->roles()->attach(Role::where('name', $role)->value('id'));

        return $user->fresh();
    }

    /**
     * Creates an Ongoing FY2026 PAP in $divisionId with the shared fund,
     * program and output category, and optional focal person.
     */
    protected function makePap(string $code, string $name, int $divisionId, ?User $focal = null): Pap
    {
        return Pap::create([
            'fiscal_year_id' => $this->ids['fy'],
            'division_id' => $divisionId,
            'fund_source_id' => $this->ids['fund'],
            'program_id' => $this->ids['program'],
            'output_category_id' => $this->ids['output'],
            'focal_user_id' => $focal?->id,
            'pap_code' => $code,
            'name' => $name,
            'status_id' => DB::table('pap_statuses')->where('name', 'Ongoing')->value('id'),
            'start_date' => '2026-01-15',
            'end_date' => '2026-12-31',
        ]);
    }

    /**
     * Creates a Normal-priority task on $pap assigned to and created by
     * $assignee, with $status (task status name), due date $due, an optional
     * activity and completion time, plus its Primary task_assignments row.
     */
    protected function makeTask(Pap $pap, User $assignee, string $status, $due, ?int $activityId = null, $completedAt = null): Task
    {
        $task = Task::create([
            'pap_id' => $pap->id,
            'pap_activity_id' => $activityId,
            'title' => 'Output for ' . $pap->pap_code . ' ' . uniqid(),
            'assigned_to' => $assignee->id,
            'created_by' => $assignee->id,
            'status_id' => DB::table('task_statuses')->where('name', $status)->value('id'),
            'priority' => 'Normal',
            'start_date' => now()->subDays(25)->toDateString(),
            'due_date' => $due->toDateString(),
            'completed_at' => $completedAt,
        ]);

        DB::table('task_assignments')->insert([
            'task_id' => $task->id,
            'user_id' => $assignee->id,
            'assignment_role' => 'Primary',
        ]);

        return $task;
    }
}
