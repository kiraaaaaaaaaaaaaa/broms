<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\TaskType;
use App\Models\User;
use App\Models\WorkflowTemplate;
use Database\Seeders\TaskTypePermissionSeeder;
use Illuminate\Support\Facades\DB;

/**
 * Step 13: Settings > Task types has its own permissions
 * (task-types.view / create / update, docs/PERMISSIONS.md). Roles that held
 * organization-management.create (the old check) keep full access.
 *
 * Fixtures: ReportTestCase, plus an active "Output review" workflow and the
 * "Activity Proposal Form" task type (setUp); custom roles come from userWith().
 */
class TaskTypePermissionsTest extends ReportTestCase
{
    private WorkflowTemplate $template;

    private TaskType $taskType;

    /**
     * Adds an active "Output review" task workflow and the "Activity Proposal
     * Form" task type that uses it.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->template = WorkflowTemplate::create(['name' => 'Output review', 'process_type' => 'task', 'version' => 1, 'is_active' => true]);
        $this->taskType = TaskType::create(['title' => 'Activity Proposal Form', 'category' => 'Planning', 'workflow_template_id' => $this->template->id, 'is_active' => true]);
    }

    /**
     * A user whose only role is a new custom role holding exactly $permissions
     * (created when missing).
     */
    private function userWith(array $permissions): User
    {
        $role = Role::create(['name' => 'Custom '.uniqid(), 'is_system' => false]);
        $role->permissions()->sync(
            collect($permissions)->map(fn ($p) => Permission::firstOrCreate(['name' => $p], ['module' => 'Test'])->id)
        );

        $user = User::factory()->create();
        $user->roles()->attach($role->id);

        return $user->fresh();
    }

    /**
     * Valid task-types.store/update input for a Planning type using the setup workflow.
     */
    private function payload(string $title): array
    {
        return ['title' => $title, 'category' => 'Planning', 'description' => null, 'workflow_template_id' => $this->template->id];
    }

    /**
     * task-types.view/create/update exist with module and description, and appear on the Roles screen.
     */
    public function test_the_three_permissions_exist_for_the_roles_screen(): void
    {
        foreach (array_keys(TaskTypePermissionSeeder::PERMISSIONS) as $name) {
            $permission = Permission::where('name', $name)->first();
            $this->assertNotNull($permission, $name);
            $this->assertSame(TaskTypePermissionSeeder::MODULE, $permission->module);
            $this->assertNotEmpty($permission->description);
        }

        $this->actingAs($this->admin)->get(route('roles.index'))
            ->assertOk()
            ->assertSee('task-types.view');
    }

    public function test_view_only_sees_the_list_without_add_edit_or_deactivate(): void
    {
        $viewer = $this->userWith(['task-types.view']);

        $this->actingAs($viewer)->get(route('task-types.index'))
            ->assertOk()
            ->assertSee('Activity Proposal Form')
            ->assertDontSee('data-modal-open="add-task-type"', false)
            ->assertDontSee('data-modal-open="edit-task-type"', false)
            ->assertDontSee('<dialog id="add-task-type"', false)
            ->assertDontSee('<dialog id="edit-task-type"', false)
            ->assertDontSee(route('task-types.destroy', $this->taskType), false);

        $this->actingAs($viewer)->post(route('task-types.store'), $this->payload('New type'))->assertForbidden();
        $this->actingAs($viewer)->put(route('task-types.update', $this->taskType), $this->payload('Renamed'))->assertForbidden();
        $this->actingAs($viewer)->delete(route('task-types.destroy', $this->taskType))->assertForbidden();

        $this->assertDatabaseMissing('task_types', ['title' => 'New type']);
        $this->assertTrue($this->taskType->fresh()->is_active);
    }

    public function test_create_permission_adds_but_cannot_edit(): void
    {
        $creator = $this->userWith(['task-types.view', 'task-types.create']);

        $this->actingAs($creator)->get(route('task-types.index'))
            ->assertOk()
            ->assertSee('data-modal-open="add-task-type"', false)
            ->assertSee('<dialog id="add-task-type"', false)
            ->assertDontSee('data-modal-open="edit-task-type"', false)
            ->assertDontSee('<dialog id="edit-task-type"', false);

        $this->actingAs($creator)->post(route('task-types.store'), $this->payload('Concept Note'))->assertRedirect();
        $this->assertDatabaseHas('task_types', ['title' => 'Concept Note', 'is_active' => true]);

        $this->actingAs($creator)->put(route('task-types.update', $this->taskType), $this->payload('Renamed'))->assertForbidden();
        $this->actingAs($creator)->delete(route('task-types.destroy', $this->taskType))->assertForbidden();
    }

    public function test_update_permission_edits_and_deactivates_but_cannot_add(): void
    {
        $editor = $this->userWith(['task-types.view', 'task-types.update']);

        $this->actingAs($editor)->get(route('task-types.index'))
            ->assertOk()
            ->assertDontSee('data-modal-open="add-task-type"', false)
            ->assertSee('data-modal-open="edit-task-type"', false)
            ->assertSee('<dialog id="edit-task-type"', false)
            ->assertSee('data-confirm-title="Deactivate Activity Proposal Form?"', false);

        $this->actingAs($editor)->post(route('task-types.store'), $this->payload('New type'))->assertForbidden();

        $this->actingAs($editor)->put(route('task-types.update', $this->taskType), $this->payload('Activity Proposal'))->assertRedirect();
        $this->assertSame('Activity Proposal', $this->taskType->fresh()->title);

        $this->actingAs($editor)->delete(route('task-types.destroy', $this->taskType))->assertRedirect();
        $this->assertFalse($this->taskType->fresh()->is_active);
    }

    /**
     * Task type names on the workflow templates screen link to Task types only with task-types.view.
     */
    public function test_workflow_templates_link_to_task_types_only_for_people_who_can_open_the_list(): void
    {
        $link = '>Activity Proposal Form</a>';

        // Can edit task types but not open their list: plain tags, no link to a 403.
        $editorOnly = $this->userWith(['workflow-templates.view', 'task-types.update']);
        $html = $this->actingAs($editorOnly)->get(route('workflow-templates.index'))->assertOk()->getContent();
        $this->assertStringContainsString('Activity Proposal Form', $html);
        $this->assertStringNotContainsString($link, $html);
        $this->assertStringNotContainsString(route('task-types.index'), $html);

        $viewer = $this->userWith(['workflow-templates.view', 'task-types.view']);
        $this->actingAs($viewer)->get(route('workflow-templates.index'))->assertOk()->assertSee($link, false);
    }

    public function test_organization_permissions_alone_no_longer_open_task_types(): void
    {
        $orgManager = $this->userWith(['organization-management.view', 'organization-management.create']);

        $this->actingAs($orgManager)->get(route('task-types.index'))->assertForbidden();
        $this->actingAs($orgManager)->post(route('task-types.store'), $this->payload('New type'))->assertForbidden();
    }

    /**
     * The Task types sidebar entry needs task-types.view plus create or update.
     */
    public function test_sidebar_entry_follows_task_types_view(): void
    {
        $link = 'href="'.route('task-types.index').'"';

        // Settings items show for people who can open the page AND add or
        // edit there (Navigation::adminItem $manage); view-only opens by URL.
        $viewer = $this->userWith(['task-types.view']);
        $this->actingAs($viewer)->get(route('task-types.index'))->assertOk();
        $this->actingAs($viewer)->get(route('dashboard'))->assertOk()->assertDontSee($link, false);

        foreach (['task-types.create', 'task-types.update'] as $manage) {
            $this->actingAs($this->userWith(['task-types.view', $manage]))
                ->get(route('task-types.index'))
                ->assertOk()
                ->assertSee($link, false);
        }

        $this->actingAs($this->userWith(['organization-management.view', 'organization-management.create']))
            ->get(route('organization.index'))
            ->assertOk()
            ->assertDontSee($link, false);

        foreach ([$this->sectorHead, $this->staff] as $user) {
            $this->actingAs($user)->get(route('dashboard'))->assertOk()->assertDontSee($link, false);
        }

        $this->actingAs($this->admin)->get(route('dashboard'))->assertOk()->assertSee($link, false);
    }

    /**
     * Runs the add_task_type_permissions migration against a database without
     * the new permissions and checks who receives them.
     */
    public function test_migration_grants_the_new_permissions_to_roles_holding_organization_create(): void
    {
        // Simulate an existing database from before Step 13.
        $names = array_keys(TaskTypePermissionSeeder::PERMISSIONS);
        DB::table('permission_role')->whereIn('permission_id', Permission::whereIn('name', $names)->pluck('id'))->delete();
        Permission::whereIn('name', $names)->delete();

        $orgCreate = Permission::firstOrCreate(['name' => 'organization-management.create'], ['module' => 'Organizational Management']);
        $orgView = Permission::firstOrCreate(['name' => 'organization-management.view'], ['module' => 'Organizational Management']);

        $manager = Role::create(['name' => 'Org Manager', 'is_system' => false]);
        $manager->permissions()->sync([$orgCreate->id, $orgView->id]);
        $viewer = Role::create(['name' => 'Org Viewer', 'is_system' => false]);
        $viewer->permissions()->sync([$orgView->id]);

        $migration = require database_path('migrations/2026_11_19_000310_add_task_type_permissions.php');
        $migration->up();
        $migration->up(); // safe to run twice

        foreach ($names as $name) {
            $this->assertSame(1, Permission::where('name', $name)->count(), $name);
        }

        $granted = fn (Role $role) => $role->permissions()->whereIn('name', $names)->pluck('name')->sort()->values()->all();

        $this->assertSame(collect($names)->sort()->values()->all(), $granted($manager));
        $this->assertSame([], $granted($viewer));
        $this->assertSame(collect($names)->sort()->values()->all(), $granted(Role::where('name', 'Super Administrator')->firstOrFail()));
        // Sector Head never had organization-management.create.
        $this->assertSame([], $granted(Role::where('name', 'Sector Head')->firstOrFail()));

        // A user of the old organization manager role keeps full access.
        $user = User::factory()->create();
        $user->roles()->attach($manager->id);
        $this->actingAs($user->fresh())->get(route('task-types.index'))
            ->assertOk()
            ->assertSee('data-modal-open="add-task-type"', false)
            ->assertSee('data-modal-open="edit-task-type"', false);
    }

    /**
     * TaskTypePermissionSeeder grants all three to roles holding organization-management.create, not to Staff.
     */
    public function test_seeder_grants_the_same_way(): void
    {
        $orgCreate = Permission::firstOrCreate(['name' => 'organization-management.create'], ['module' => 'Organizational Management']);
        $manager = Role::create(['name' => 'Org Manager', 'is_system' => false]);
        $manager->permissions()->sync([$orgCreate->id]);

        $this->seed(TaskTypePermissionSeeder::class);

        $this->assertSame(3, $manager->permissions()->where('name', 'like', 'task-types.%')->count());
        $this->assertSame(0, Role::where('name', 'Staff')->firstOrFail()->permissions()->where('name', 'like', 'task-types.%')->count());
    }
}
