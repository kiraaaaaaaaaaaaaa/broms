<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\SystemModeException;
use App\Services\SystemModeService;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoUserSeeder;
use Database\Seeders\SystemManagementPermissionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;

/**
 * Plan step 10: System mode (Demo / Production), the setup wizard,
 * EnsureSystemReady, the DEMO MODE strip, demo accounts on the sign-in
 * page and `php artisan bro360:mode`.
 *
 * Fixtures: ReportTestCase (real work data created by non-demo accounts;
 * the user factory's password is "password").
 */
class SystemModeTest extends ReportTestCase
{
    /**
     * Sets a known shared demo password (bro360.demo_password) for the demo accounts.
     */
    protected function setUp(): void
    {
        parent::setUp();

        config(['bro360.demo_password' => 'demo-pass-123']);
    }

    /* ------------------------------------------------------------------
     | Settings, permission, page access
     * ------------------------------------------------------------------ */

    /**
     * SystemSetting: unknown modes read as unconfigured, and Production needs
     * setup until SETUP_COMPLETED_AT is set.
     */
    public function test_settings_are_read_and_written_through_the_cache(): void
    {
        $this->assertSame(SystemSetting::MODE_UNCONFIGURED, SystemSetting::mode());
        $this->assertSame('fallback', SystemSetting::get('missing', 'fallback'));
        $this->assertFalse(SystemSetting::needsSetup());

        SystemSetting::set(SystemSetting::MODE, 'something-else');
        $this->assertSame(SystemSetting::MODE_UNCONFIGURED, SystemSetting::mode());

        SystemSetting::set(SystemSetting::MODE, SystemSetting::MODE_PRODUCTION);
        $this->assertTrue(SystemSetting::isProduction());
        $this->assertTrue(SystemSetting::needsSetup());
        $this->assertDatabaseHas('system_settings', ['key' => 'app_mode', 'value' => 'production']);

        SystemSetting::set(SystemSetting::SETUP_COMPLETED_AT, now()->toIso8601String());
        $this->assertFalse(SystemSetting::needsSetup());
        $this->assertNotNull(SystemSetting::setupCompletedAt());
    }

    public function test_system_manage_permission_is_granted_to_both_administrator_roles(): void
    {
        $this->assertDatabaseHas('permissions', ['name' => 'system.manage', 'module' => 'System']);

        foreach (['Super Administrator', 'System Administrator'] as $name) {
            $this->assertTrue(
                Role::where('name', $name)->first()->permissions()->where('name', 'system.manage')->exists(),
                $name,
            );
        }

        $this->assertFalse(Role::where('name', 'Division Head')->first()->permissions()->where('name', 'system.manage')->exists());
    }

    public function test_only_people_who_can_manage_the_system_open_the_page(): void
    {
        foreach ([$this->staff, $this->supervisor, $this->divisionHead, $this->sectorHead] as $user) {
            $this->actingAs($user)->get(route('system.index'))->assertForbidden();
            $this->actingAs($user)->post(route('system.demo'))->assertForbidden();
            $this->actingAs($user)->post(route('system.production'), ['confirmation' => 'RESET', 'password' => 'password'])->assertForbidden();
            $this->actingAs($user)->get(route('setup.index'))->assertForbidden();
        }

        $this->assertSame(2, DB::table('paps')->count());

        // A role given system.manage in Roles & permissions gets the page.
        $this->seed(SystemManagementPermissionSeeder::class);
        Role::where('name', 'Supervisor')->first()->permissions()->attach(Permission::where('name', 'system.manage')->value('id'));

        $this->actingAs($this->supervisor->fresh())->get(route('system.index'))->assertOk();
    }

    /**
     * The System mode page for an administrator on an unconfigured system with real work.
     */
    public function test_system_page_shows_the_mode_counts_and_both_actions(): void
    {
        $html = $this->actingAs($this->admin)
            ->get(route('system.index'))
            ->assertOk()
            ->assertSee('Not set yet')
            ->assertSee('What is stored now')
            ->assertSee('Load demo data')
            ->assertSee('Switch to Production')
            ->assertSee('name="confirmation"', false)
            ->assertSee('autocomplete="current-password"', false)
            ->assertSee('data-confirm-tone="danger"', false)
            ->assertSee('Google Drive are not touched', false)
            ->getContent();

        // Real work exists: the demo button is disabled and says why.
        $this->assertStringContainsString('real records', $html);
        $this->assertMatchesRegularExpression('/<button type="button" class="btn btn--secondary" disabled aria-describedby="demoBlocked">/', $html);

        // SQLite: the backup is automatic, so no "I have a backup" box.
        $this->assertStringNotContainsString('name="backup_confirmed"', $html);

        // Two sections (System mode, Numbering): the tab strip links both.
        $this->assertStringContainsString('System settings sections', $html);
        $this->assertStringContainsString('href="'.route('system.index', ['tab' => 'numbering']).'"', $html);
        $this->assertStringContainsString('href="'.route('system.index').'"', $html);
    }

    /* ------------------------------------------------------------------
     | Demo
     * ------------------------------------------------------------------ */

    public function test_demo_data_is_refused_while_real_work_exists(): void
    {
        $this->actingAs($this->admin)
            ->post(route('system.demo'))
            ->assertRedirect(route('system.index'))
            ->assertSessionHas('error');

        $this->assertSame(SystemSetting::MODE_UNCONFIGURED, SystemSetting::mode());
        $this->assertDatabaseMissing('users', ['email' => 'admin@broms.test']);
        $this->assertGreaterThan(0, app(SystemModeService::class)->realWorkCount());
    }

    public function test_demo_data_loads_into_a_system_without_real_work(): void
    {
        // Only fixture org data left: no PAPs, activities, tasks or documents.
        foreach (['budget_transactions', 'budget_allocations', 'task_assignments', 'tasks', 'pap_activities', 'paps'] as $table) {
            DB::table($table)->delete();
        }

        $this->assertNull(app(SystemModeService::class)->demoBlockedReason());

        $this->actingAs($this->admin)
            ->post(route('system.demo'))
            ->assertRedirect(route('system.index'))
            ->assertSessionHas('success');

        $this->assertTrue(SystemSetting::isDemo());
        $this->assertFalse(SystemSetting::needsSetup());

        foreach (DemoUserSeeder::emails() as $email) {
            $this->assertDatabaseHas('users', ['email' => $email]);
        }

        $this->assertDatabaseHas('paps', ['pap_code' => 'PAP-2026-001']);
        $this->assertGreaterThan(0, DB::table('tasks')->count());
        $this->assertGreaterThan(0, DB::table('documents')->count());
        $this->assertSame(0, app(SystemModeService::class)->realWorkCount());
    }

    public function test_demo_mode_shows_the_strip_and_lists_demo_accounts_on_sign_in(): void
    {
        // Not in demo mode: no strip, no demo accounts.
        $this->actingAs($this->staff)->get(route('dashboard'))->assertOk()->assertDontSee('demo-strip', false);
        auth()->logout();
        $this->get(route('login'))->assertOk()->assertDontSee('Demo accounts');

        $this->clearRealWork();
        app(SystemModeService::class)->enableDemo($this->admin);

        $this->actingAs($this->admin->fresh())
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('class="demo-strip" role="note"', false)
            ->assertSee('DEMO MODE')
            ->assertSee(asset('css/system.css'), false)
            ->assertSee('href="'.route('system.index').'" class="demo-strip__link"', false);

        auth()->logout();

        $html = $this->get(route('login'))
            ->assertOk()
            ->assertSee('Demo accounts')
            ->assertSee('data-demo-email="staff@broms.test"', false)
            ->assertSee('Division Head')
            ->getContent();

        // The demo password is never printed.
        $this->assertStringNotContainsString('demo-pass-123', $html);

        // And the accounts work with it.
        $this->post(route('login.store'), ['email' => 'staff@broms.test', 'password' => 'demo-pass-123'])
            ->assertRedirect('/dashboard');
        $this->assertAuthenticated();

        // Demo mode hides the "Load demo data" panel.
        $this->actingAs($this->admin->fresh())->get(route('system.index'))->assertOk()->assertDontSee('Load demo data</h2>', false);
    }

    /* ------------------------------------------------------------------
     | Production
     * ------------------------------------------------------------------ */

    public function test_switch_to_production_needs_reset_and_the_current_password(): void
    {
        $users = DB::table('users')->count();

        foreach ([
            [['confirmation' => 'reset', 'password' => 'password'], 'confirmation'],
            [['confirmation' => '', 'password' => 'password'], 'confirmation'],
            [['confirmation' => 'RESET', 'password' => 'wrong-password'], 'password'],
            [['confirmation' => 'RESET'], 'password'],
        ] as [$input, $field]) {
            $this->actingAs($this->admin)
                ->from(route('system.index'))
                ->post(route('system.production'), $input)
                ->assertRedirect(route('system.index'))
                ->assertSessionHasErrorsIn('production', $field);
        }

        $this->assertSame(SystemSetting::MODE_UNCONFIGURED, SystemSetting::mode());
        $this->assertSame(2, DB::table('paps')->count());
        $this->assertSame($users, DB::table('users')->count());

        // The error is shown next to its field.
        $this->actingAs($this->admin)
            ->from(route('system.index'))
            ->followingRedirects()
            ->post(route('system.production'), ['confirmation' => 'RESET', 'password' => 'nope'])
            ->assertSee('id="resetPasswordError"', false)
            ->assertSee('That is not your current password.');
    }

    /**
     * Production wipes every table outside SystemModeService::KEEP_TABLES and
     * all uploaded files, keeping only the acting administrator and their roles.
     */
    public function test_switch_to_production_keeps_the_allowlist_and_only_the_acting_admin(): void
    {
        // Uploads, other storage, a document sequence, a Drive connection
        // and another user's session, then the allowlisted tables' row counts.
        Storage::fake('local');
        Storage::fake('public');
        Storage::disk('local')->put('documents/2026/11/letter.pdf', 'pdf');
        Storage::disk('public')->put('task-attachments/proof.jpg', 'jpg');
        Storage::disk('local')->put('keep-me.txt', 'not an upload');

        DB::table('document_sequences')->insert(['prefix' => 'I', 'year' => 2026, 'last_number' => 41]);
        DB::table('google_drive_settings')->insert(['connected_by' => $this->divisionHead->id, 'google_email' => 'drive@example.org', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('sessions')->insert(['id' => 'other-session', 'user_id' => $this->staff->id, 'payload' => '', 'last_activity' => time()]);

        $kept = [];
        foreach (SystemModeService::KEEP_TABLES as $table) {
            if (Schema::hasTable($table) && $table !== 'sessions' && $table !== 'system_settings') {
                $kept[$table] = DB::table($table)->count();
            }
        }

        $adminRoles = $this->admin->roles()->pluck('roles.id')->all();

        $this->actingAs($this->admin)
            ->post(route('system.production'), ['confirmation' => 'RESET', 'password' => 'password'])
            ->assertRedirect(route('setup.index'))
            ->assertSessionHas('success');

        // The message survives the hop to the first wizard step.
        $this->actingAs($this->admin->fresh())
            ->followingRedirects()
            ->get(route('setup.index'))
            ->assertOk()
            ->assertSee('BROMS is now in Production mode.');

        $this->assertTrue(SystemSetting::isProduction());
        $this->assertTrue(SystemSetting::needsSetup());

        // Only the acting administrator is left, with their roles but no
        // links to the removed organization.
        $this->assertSame([$this->admin->id], DB::table('users')->pluck('id')->all());
        $this->assertEqualsCanonicalizing($adminRoles, DB::table('role_user')->pluck('role_id')->all());
        $this->assertSame([$this->admin->id], DB::table('role_user')->distinct()->pluck('user_id')->all());
        $admin = DB::table('users')->find($this->admin->id);
        $this->assertNull($admin->office_id);
        $this->assertNull($admin->division_id);

        // Every table outside the allowlist is empty (new tables included).
        $wiped = app(SystemModeService::class)->tablesToWipe();
        foreach (['paps', 'tasks', 'offices', 'divisions', 'fiscal_years', 'fund_sources', 'budget_allocations', 'document_sequences', 'notifications', 'workflow_templates'] as $table) {
            $this->assertContains($table, $wiped);
        }
        foreach ($wiped as $table) {
            $this->assertSame(0, DB::table($table)->count(), $table);
        }

        // Allowlisted tables are untouched.
        foreach ($kept as $table => $count) {
            $this->assertSame($count, DB::table($table)->count(), $table);
        }
        $this->assertNull(DB::table('google_drive_settings')->value('connected_by'));
        $this->assertDatabaseMissing('sessions', ['id' => 'other-session']);

        // Uploaded files are gone; other storage is left alone.
        Storage::disk('local')->assertMissing('documents/2026/11/letter.pdf');
        Storage::disk('public')->assertMissing('task-attachments/proof.jpg');
        Storage::disk('local')->assertExists('keep-me.txt');

        // Production hides the switch and never offers demo data, not even
        // while it is still empty.
        $this->actingAs($this->admin->fresh())
            ->get(route('system.index'))
            ->assertOk()
            ->assertDontSee('name="confirmation"', false)
            ->assertDontSee('Load demo data')
            ->assertSee('Continue the setup');
        $this->assertStringContainsString('Production mode', (string) app(SystemModeService::class)->demoBlockedReason());
        $this->actingAs($this->admin->fresh())
            ->post(route('system.demo'))
            ->assertSessionHas('error');
        $this->assertTrue(SystemSetting::isProduction());
        $this->assertDatabaseMissing('users', ['email' => 'staff@broms.test']);

        // A second switch is refused while already in Production.
        $this->actingAs($this->admin->fresh())
            ->post(route('system.production'), ['confirmation' => 'RESET', 'password' => 'password'])
            ->assertSessionHas('info');
    }

    /**
     * needsManualBackup() is mocked to true, as on MySQL, so the form asks for a backup confirmation.
     */
    public function test_mysql_needs_a_confirmed_backup_first(): void
    {
        $this->partialMock(SystemModeService::class, function (MockInterface $mock) {
            $mock->shouldReceive('needsManualBackup')->andReturn(true);
        });

        $this->actingAs($this->admin)
            ->get(route('system.index'))
            ->assertSee('name="backup_confirmed"', false)
            ->assertSee('I have a backup of the database.');

        $this->actingAs($this->admin)
            ->from(route('system.index'))
            ->post(route('system.production'), ['confirmation' => 'RESET', 'password' => 'password'])
            ->assertSessionHasErrorsIn('production', 'backup_confirmed');

        $this->assertSame(2, DB::table('paps')->count());

        $this->actingAs($this->admin)
            ->post(route('system.production'), ['confirmation' => 'RESET', 'password' => 'password', 'backup_confirmed' => '1'])
            ->assertRedirect(route('setup.index'));

        $this->assertSame(0, DB::table('paps')->count());
    }

    /**
     * The service itself refuses, without the confirmation the controller passes.
     */
    public function test_service_refuses_production_without_backup_on_mysql(): void
    {
        $service = \Mockery::mock(SystemModeService::class)->makePartial();
        $service->shouldReceive('needsManualBackup')->andReturn(true);

        try {
            $service->switchToProduction($this->admin);
            $this->fail('Expected the switch to be refused.');
        } catch (SystemModeException $e) {
            $this->assertStringContainsString('backup', $e->getMessage());
        }

        $this->assertSame(2, DB::table('paps')->count());
    }

    /**
     * backupDatabase() copies the SQLite file into storage/backups and returns its path.
     */
    public function test_sqlite_database_file_is_backed_up_first(): void
    {
        $source = storage_path('framework/testing/system-mode-backup.sqlite');
        File::ensureDirectoryExists(dirname($source));
        File::put($source, 'sqlite-bytes');

        config(['database.connections.'.DB::connection()->getName().'.database' => $source]);

        $backup = app(SystemModeService::class)->backupDatabase();

        try {
            $this->assertNotNull($backup);
            $this->assertStringStartsWith(storage_path('backups'), $backup);
            $this->assertSame('sqlite-bytes', File::get($backup));
        } finally {
            File::delete($source);
            if ($backup) {
                File::delete($backup);
            }
        }

        // In-memory test databases have nothing to copy.
        config(['database.connections.'.DB::connection()->getName().'.database' => ':memory:']);
        $this->assertNull(app(SystemModeService::class)->backupDatabase());
    }

    /* ------------------------------------------------------------------
     | Setup wizard and EnsureSystemReady
     * ------------------------------------------------------------------ */

    /**
     * EnsureSystemReady lets everyone through, and the wizard sends administrators to System mode.
     */
    public function test_unconfigured_and_demo_systems_need_no_setup(): void
    {
        $this->actingAs($this->staff)->get(route('dashboard'))->assertOk();
        $this->actingAs($this->admin)->get(route('setup.index'))->assertRedirect(route('system.index'));

        SystemSetting::set(SystemSetting::MODE, SystemSetting::MODE_DEMO);
        $this->actingAs($this->staff)->get(route('dashboard'))->assertOk();
    }

    /**
     * Non-administrators get a 503 "being set up" page (JSON for JSON requests) until setup is finished.
     */
    public function test_others_see_the_setup_page_until_setup_is_finished(): void
    {
        $this->switchToProduction();

        $staff = User::factory()->create(['name' => 'New Staff']);
        $staff->roles()->attach(Role::where('name', 'Staff')->value('id'));

        $this->actingAs($staff)
            ->get(route('dashboard'))
            ->assertStatus(503)
            ->assertSee('BROMS is being set up')
            ->assertSee('action="'.route('logout').'"', false);

        $this->actingAs($staff)->get(route('paps.index'))->assertStatus(503);
        $this->actingAs($staff)->getJson(route('lookup.users', ['q' => 'a']))->assertStatus(503)->assertJsonStructure(['message']);

        // Signing out still works.
        $this->actingAs($staff)->post(route('logout'))->assertRedirect();
        $this->assertGuest();

        // Guests are not affected.
        $this->get(route('login'))->assertOk();
    }

    /**
     * Walks the whole wizard: sectors, divisions and sections, fiscal year, optional extras, finish.
     */
    public function test_administrators_are_sent_through_the_wizard_until_it_is_finished(): void
    {
        $this->switchToProduction();
        $admin = $this->admin->fresh();

        $this->actingAs($admin)->get(route('dashboard'))->assertRedirect(route('setup.index'));
        $this->actingAs($admin)->get(route('setup.index'))->assertRedirect(route('setup.step', 'sectors'));
        $this->actingAs($admin)->getJson(route('lookup.users', ['q' => 'a']))->assertStatus(503);

        // System mode stays reachable during setup.
        $this->actingAs($admin)->get(route('system.index'))->assertOk();

        // Later steps stay closed until the required ones are done.
        $this->actingAs($admin)->get(route('setup.step', 'divisions'))->assertRedirect(route('setup.step', 'sectors'));
        $this->actingAs($admin)->get(route('setup.step', 'done'))->assertRedirect(route('setup.step', 'sectors'));
        $this->actingAs($admin)->post(route('setup.finish'))->assertRedirect(route('setup.step', 'sectors'));

        $this->actingAs($admin)
            ->get(route('setup.step', 'sectors'))
            ->assertOk()
            ->assertSee('Step 1 of 6')
            ->assertSee('Add your sectors')
            ->assertSee('aria-current="step"', false)
            ->assertSee('Add at least one sector to continue.');

        // 1. Sectors (same validation as Offices & divisions).
        $this->actingAs($admin)->post(route('setup.sectors.store'), ['name' => ''])
            ->assertSessionHasErrorsIn('sector', 'name');
        $this->actingAs($admin)->post(route('setup.sectors.store'), ['name' => 'Revenue Operations Sector', 'code' => 'ROS'])
            ->assertRedirect(route('setup.step', 'sectors'));
        $this->actingAs($admin)->post(route('setup.sectors.store'), ['name' => 'Another', 'code' => 'ROS'])
            ->assertSessionHasErrorsIn('sector', 'code');
        $officeId = DB::table('offices')->where('code', 'ROS')->value('id');

        // 2. Divisions with optional sections.
        $this->actingAs($admin)->get(route('setup.step', 'divisions'))->assertOk()->assertSee('Revenue Operations Sector');
        $this->actingAs($admin)->post(route('setup.divisions.store'), ['name' => 'No sector'])
            ->assertSessionHasErrorsIn('division', 'office_id');
        $this->actingAs($admin)->post(route('setup.divisions.store'), [
            'office_id' => $officeId,
            'name' => 'Revenue Operations Division',
            'code' => 'ROD',
            'sections' => "Assessment Section\r\n\r\nCollection Section\nAssessment Section",
        ])->assertRedirect(route('setup.step', 'divisions'));
        $divisionId = DB::table('divisions')->where('code', 'ROD')->value('id');
        $this->assertSame(['Assessment Section', 'Collection Section'], DB::table('organizational_units')->where('division_id', $divisionId)->orderBy('name')->pluck('name')->all());

        $this->actingAs($admin)->post(route('setup.sections.store'), ['section_division_id' => $divisionId, 'section_name' => 'Taxpayer Assistance Section'])
            ->assertRedirect(route('setup.step', 'divisions'));
        $this->assertSame(3, DB::table('organizational_units')->count());

        // 3. Fiscal year becomes the active one.
        $this->actingAs($admin)->post(route('setup.fiscal-year.store'), ['year' => 2026, 'start_date' => '2026-12-31', 'end_date' => '2026-01-01'])
            ->assertSessionHasErrorsIn('fiscalYear', 'end_date');
        $this->actingAs($admin)->post(route('setup.fiscal-year.store'), ['year' => 2026, 'start_date' => '2026-01-01', 'end_date' => '2026-12-31'])
            ->assertRedirect(route('setup.step', 'fiscal-year'));
        $this->assertSame('Active', DB::table('fiscal_years')->where('year', 2026)->value('status'));

        // 4. Optional extras.
        $this->actingAs($admin)->get(route('setup.step', 'extras'))->assertOk()->assertSee('Optional: positions, fund sources and programs');
        $this->actingAs($admin)->post(route('setup.extras.store', 'positions'), ['title' => 'Revenue Officer II', 'salary_grade' => 'SG 15'])
            ->assertRedirect(route('setup.step', 'extras'));
        $this->actingAs($admin)->post(route('setup.extras.store', 'fund-sources'), ['fund_name' => 'GAAB', 'fund_code' => 'GAAB'])
            ->assertRedirect(route('setup.step', 'extras'));
        $this->actingAs($admin)->post(route('setup.extras.store', 'programs'), ['program_name' => ''])
            ->assertSessionHasErrorsIn('program', 'program_name');
        $this->assertDatabaseHas('positions', ['title' => 'Revenue Officer II']);
        $this->assertDatabaseHas('fund_sources', ['code' => 'GAAB', 'name' => 'GAAB']);

        // 5. Done: summary, then the dashboard with the tour.
        $this->actingAs($admin)->get(route('setup.step', 'done'))->assertOk()->assertSee('FY 2026')->assertSee('Finish and open BROMS');
        $this->actingAs($admin)->post(route('setup.finish'))->assertRedirect(route('dashboard', ['tour' => 1]));

        $this->assertFalse(SystemSetting::needsSetup());
        $this->actingAs($admin)->get(route('dashboard'))->assertOk();
        $this->actingAs($admin)->get(route('setup.index'))->assertRedirect(route('system.index'));
    }

    public function test_an_existing_draft_fiscal_year_can_be_made_active(): void
    {
        $this->switchToProduction();
        $admin = $this->admin->fresh();

        $office = DB::table('offices')->insertGetId(['name' => 'Sector', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('divisions')->insert(['office_id' => $office, 'name' => 'Division', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $draft = DB::table('fiscal_years')->insertGetId(['year' => 2027, 'start_date' => '2027-01-01', 'end_date' => '2027-12-31', 'status' => 'Draft', 'created_at' => now(), 'updated_at' => now()]);

        $this->actingAs($admin)->get(route('setup.step', 'fiscal-year'))->assertOk()->assertSee('Make active');
        $this->actingAs($admin)->patch(route('setup.fiscal-year.activate', $draft))->assertRedirect(route('setup.step', 'fiscal-year'));

        $this->assertSame('Active', DB::table('fiscal_years')->where('id', $draft)->value('status'));
    }

    /**
     * The Make active form asks for confirmation, naming the active year it will close.
     */
    public function test_making_a_year_active_in_the_wizard_warns_that_the_active_year_closes(): void
    {
        $this->switchToProduction();
        $admin = $this->admin->fresh();

        $office = DB::table('offices')->insertGetId(['name' => 'Sector', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('divisions')->insert(['office_id' => $office, 'name' => 'Division', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('fiscal_years')->insert(['year' => 2026, 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'status' => 'Active', 'created_at' => now(), 'updated_at' => now()]);
        $draft = DB::table('fiscal_years')->insertGetId(['year' => 2027, 'start_date' => '2027-01-01', 'end_date' => '2027-12-31', 'status' => 'Draft', 'created_at' => now(), 'updated_at' => now()]);

        $html = $this->actingAs($admin)->get(route('setup.step', 'fiscal-year'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression(
            '/<form method="POST" action="'.preg_quote(route('setup.fiscal-year.activate', $draft), '/').'"[^>]*data-confirm\s[^>]*data-confirm-tone="warning"[^>]*data-confirm-text="FY 2026 will be closed\. A closed fiscal year cannot be made active again\./s',
            $html
        );
    }

    /* ------------------------------------------------------------------
     | Artisan and seeding
     * ------------------------------------------------------------------ */

    /**
     * Production needs --keep naming an administrator and asks for confirmation unless --force is given.
     */
    public function test_artisan_command_shows_and_changes_the_mode(): void
    {
        $this->artisan('bro360:mode')->expectsOutputToContain('Not set yet')->assertSuccessful();

        // Demo is refused while real work exists.
        $this->artisan('bro360:mode', ['mode' => 'demo', '--force' => true])->assertFailed();

        // Production needs an administrator account to keep.
        $this->artisan('bro360:mode', ['mode' => 'production', '--force' => true])->assertFailed();
        $this->artisan('bro360:mode', ['mode' => 'production', '--keep' => $this->staff->email, '--force' => true])->assertFailed();
        $this->artisan('bro360:mode', ['mode' => 'banana'])->assertFailed();
        $this->assertSame(2, DB::table('paps')->count());

        $this->artisan('bro360:mode', ['mode' => 'production', '--keep' => $this->admin->email])
            ->expectsConfirmation('Switch to Production?', 'no')
            ->assertFailed();
        $this->assertSame(2, DB::table('paps')->count());

        $this->artisan('bro360:mode', ['mode' => 'production', '--keep' => $this->admin->email, '--force' => true])->assertSuccessful();
        $this->assertTrue(SystemSetting::isProduction());
        $this->assertSame(1, DB::table('users')->count());
        $this->assertSame(0, DB::table('paps')->count());

        // Demo data is never loaded into Production, not even when empty.
        $this->artisan('bro360:mode', ['mode' => 'demo', '--force' => true])->assertFailed();
        $this->assertTrue(SystemSetting::isProduction());
        $this->assertDatabaseMissing('users', ['email' => 'staff@broms.test']);
    }

    public function test_artisan_command_loads_demo_into_an_empty_unconfigured_system(): void
    {
        $this->clearRealWork();

        $this->artisan('bro360:mode', ['mode' => 'demo', '--force' => true])->assertSuccessful();
        $this->assertTrue(SystemSetting::isDemo());
        $this->assertDatabaseHas('users', ['email' => 'staff@broms.test']);
    }

    /**
     * DatabaseSeeder still seeds permissions but skips demo data in Production or over real work.
     */
    public function test_database_seeder_follows_the_mode_and_never_mixes_demo_into_real_work(): void
    {
        // Production never seeds demo data.
        SystemSetting::set(SystemSetting::MODE, SystemSetting::MODE_PRODUCTION);
        SystemSetting::set(SystemSetting::SETUP_COMPLETED_AT, now()->toIso8601String());
        $this->seed(DatabaseSeeder::class);
        $this->assertDatabaseMissing('users', ['email' => 'admin@broms.test']);
        $this->assertDatabaseHas('permissions', ['name' => 'system.manage']);

        // SEED_DEMO_DATA=true is still refused over real work.
        SystemSetting::set(SystemSetting::MODE, SystemSetting::MODE_UNCONFIGURED);
        config(['bro360.seed_demo_data' => 'true']);
        $this->seed(DatabaseSeeder::class);
        $this->assertDatabaseMissing('users', ['email' => 'admin@broms.test']);
        $this->assertSame(SystemSetting::MODE_UNCONFIGURED, SystemSetting::mode());
    }

    public function test_database_seeder_never_seeds_demo_into_production_even_when_forced(): void
    {
        $this->switchToProduction();
        config(['bro360.seed_demo_data' => 'true']);

        $this->seed(DatabaseSeeder::class);

        $this->assertTrue(SystemSetting::isProduction());
        $this->assertDatabaseMissing('users', ['email' => 'staff@broms.test']);
        $this->assertSame(0, DB::table('offices')->count());
        $this->assertSame(1, DB::table('users')->count());
    }

    /* ------------------------------------------------------------------
     | Demo safety, backups, shared demo password
     * ------------------------------------------------------------------ */

    /**
     * Set-up records the demo does not contain (extra fiscal years, other sector codes) also block demo data.
     */
    public function test_demo_data_is_refused_over_real_set_up_records(): void
    {
        $this->clearRealWork();
        $this->assertNull(app(SystemModeService::class)->demoBlockedReason());

        // A fiscal year the demo does not have (it would leave two active years).
        DB::table('fiscal_years')->insert(['year' => 2025, 'start_date' => '2025-01-01', 'end_date' => '2025-12-31', 'status' => 'Closed', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame(1, app(SystemModeService::class)->realSetupCount());
        $this->assertStringContainsString('not part of the demo', (string) app(SystemModeService::class)->demoBlockedReason());

        // A sector with another code (the demo would rename real ones).
        DB::table('offices')->insert(['code' => 'XYZ', 'name' => 'Real Sector', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame(2, app(SystemModeService::class)->realSetupCount());

        $this->actingAs($this->admin)
            ->post(route('system.demo'))
            ->assertSessionHas('error');

        $this->assertSame(SystemSetting::MODE_UNCONFIGURED, SystemSetting::mode());
        $this->assertDatabaseMissing('users', ['email' => 'admin@broms.test']);
        $this->assertDatabaseHas('offices', ['code' => 'XYZ', 'name' => 'Real Sector']);
    }

    /**
     * Without DEMO_USER_PASSWORD the demo button is disabled and the request refused.
     */
    public function test_load_demo_data_needs_the_demo_password(): void
    {
        $this->clearRealWork();
        config(['bro360.demo_password' => null]);

        $this->actingAs($this->admin)
            ->get(route('system.index'))
            ->assertSee('DEMO_USER_PASSWORD')
            ->assertSee('disabled aria-describedby="demoBlocked"', false);

        $this->actingAs($this->admin)
            ->post(route('system.demo'))
            ->assertRedirect(route('system.index'))
            ->assertSessionHas('error');

        $this->assertSame(SystemSetting::MODE_UNCONFIGURED, SystemSetting::mode());
        $this->assertDatabaseMissing('users', ['email' => 'staff@broms.test']);
    }

    /**
     * DemoUserSeeder leaves existing passwords alone unless a demo password is configured.
     */
    public function test_demo_seeder_without_a_password_keeps_existing_passwords(): void
    {
        $existing = User::factory()->create(['email' => 'admin@broms.test', 'password' => Hash::make('my-own-secret')]);
        config(['bro360.demo_password' => null]);

        $this->seed(DemoUserSeeder::class);

        $this->assertTrue(Hash::check('my-own-secret', $existing->fresh()->password));

        // With a password set, re-seeding resets the demo accounts to it.
        config(['bro360.demo_password' => 'demo-pass-123']);
        $this->seed(DemoUserSeeder::class);
        $this->assertTrue(Hash::check('demo-pass-123', $existing->fresh()->password));
    }

    /**
     * The warning and the confirmation dialog state how many real records will be deleted.
     */
    public function test_production_panel_warns_that_real_records_are_deleted_too(): void
    {
        $html = $this->actingAs($this->admin)
            ->get(route('system.index'))
            ->assertOk()
            ->assertSee('everything stored in BROMS is deleted')
            ->assertDontSee('All sample data')
            ->getContent();

        $real = app(SystemModeService::class)->realWorkCount();
        $this->assertGreaterThan(1, $real);
        $this->assertStringContainsString('BROMS holds '.number_format($real).' real records', $html);
        $this->assertStringContainsString('data-confirm-text="All data in BROMS, including '.number_format($real).' real records,', $html);
    }

    /**
     * A relative database path is resolved from base_path(), not the current
     * working directory (public/ under a web server).
     */
    public function test_relative_sqlite_path_is_resolved_from_the_project_folder(): void
    {
        $relative = 'storage/framework/testing/system-mode-relative.sqlite';
        File::ensureDirectoryExists(dirname(base_path($relative)));
        File::put(base_path($relative), 'relative-bytes');

        $cwd = getcwd();
        chdir(public_path()); // the web server's working directory
        config(['database.connections.'.DB::connection()->getName().'.database' => $relative]);

        $backup = null;

        try {
            $backup = app(SystemModeService::class)->backupDatabase();
            $this->assertNotNull($backup);
            $this->assertSame('relative-bytes', File::get($backup));
        } finally {
            chdir($cwd);
            File::delete(base_path($relative));
            if ($backup) {
                File::delete($backup);
            }
        }
    }

    /**
     * A missing SQLite file stops the switch before anything is deleted.
     */
    public function test_switch_stops_when_the_sqlite_file_cannot_be_backed_up(): void
    {
        config(['database.connections.'.DB::connection()->getName().'.database' => 'database/does-not-exist.sqlite']);

        try {
            app(SystemModeService::class)->switchToProduction($this->admin);
            $this->fail('Expected the switch to stop without a backup.');
        } catch (SystemModeException $e) {
            $this->assertStringContainsString('nothing was deleted', $e->getMessage());
        }

        $this->assertSame(2, DB::table('paps')->count());
        $this->assertFalse(SystemSetting::isProduction());
    }

    /**
     * A demo administrator kept through the switch is warned on the setup pages
     * until they change the shared demo password from their profile.
     */
    public function test_kept_demo_account_is_told_to_change_its_shared_password(): void
    {
        $this->clearRealWork();
        app(SystemModeService::class)->enableDemo($this->admin);
        $demoAdmin = User::where('email', 'admin@broms.test')->firstOrFail();

        $this->actingAs($demoAdmin)
            ->post(route('system.production'), ['confirmation' => 'RESET', 'password' => 'demo-pass-123'])
            ->assertRedirect(route('setup.index'))
            ->assertSessionHas('warning');

        $this->assertTrue(app(SystemModeService::class)->usesSharedDemoPassword($demoAdmin->fresh()));

        $this->actingAs($demoAdmin->fresh())
            ->get(route('setup.step', 'sectors'))
            ->assertOk()
            ->assertSee('demo account whose password other people know')
            ->assertSee(route('profile.show').'#change-password', false);

        // The profile (change password) stays open during setup.
        $this->actingAs($demoAdmin->fresh())->get(route('profile.show'))->assertOk()->assertSee('id="change-password"', false);
        $this->actingAs($demoAdmin->fresh())
            ->put(route('profile.password'), [
                'current_password' => 'demo-pass-123',
                'password' => 'a-new-secret-1',
                'password_confirmation' => 'a-new-secret-1',
            ])
            ->assertRedirect(route('profile.show'));

        $this->assertFalse(app(SystemModeService::class)->usesSharedDemoPassword($demoAdmin->fresh()));
        $this->actingAs($demoAdmin->fresh())
            ->get(route('setup.step', 'sectors'))
            ->assertDontSee('demo account whose password other people know');
    }

    /** Leave only the fixture's set-up records (no PAPs, tasks or budgets). */
    private function clearRealWork(): void
    {
        foreach (['budget_transactions', 'budget_allocations', 'task_assignments', 'tasks', 'pap_activities', 'paps'] as $table) {
            DB::table($table)->delete();
        }
    }

    /**
     * Switches to Production as the fixture admin (storage disks faked), leaving
     * only that admin and a system that needs setup.
     */
    private function switchToProduction(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        app(SystemModeService::class)->switchToProduction($this->admin);
        $this->assertTrue(SystemSetting::needsSetup());
    }
}
