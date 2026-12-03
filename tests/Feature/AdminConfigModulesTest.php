<?php

namespace Tests\Feature;

use App\Models\FiscalYear;
use App\Models\FundSource;
use App\Models\OutputCategory;
use App\Models\Permission;
use App\Models\Program;
use App\Models\Role;
use App\Models\TaskType;
use App\Models\User;
use App\Models\WorkflowStep;
use App\Models\WorkflowTemplate;

/**
 * Track B5: admin and configuration modules (fund sources, programs,
 * outputs, fiscal years, task types, workflow templates, roles,
 * organization). Fixtures: ReportTestCase.
 */
class AdminConfigModulesTest extends ReportTestCase
{
    /** A user whose only role grants exactly these permissions. */
    protected function userWithPermissions(array $permissions, string $name = 'Custom Role User'): User
    {
        $role = Role::create(['name' => 'Custom '.uniqid(), 'is_system' => false]);
        $ids = collect($permissions)->map(fn ($p) => Permission::firstOrCreate(['name' => $p], ['module' => 'Test'])->id);
        $role->permissions()->sync($ids);

        $user = User::factory()->create(['name' => $name]);
        $user->roles()->attach($role->id);

        return $user->fresh();
    }

    /** Pages must not use native dialogs, glyph icons or inline handlers. */
    protected function assertCleanMarkup(string $html): void
    {
        foreach (['confirm(', 'alert(', 'prompt(', 'onclick=', 'onsubmit=', '＋', '⌕', '▤', '◷', '☷', 'ⓘ', '📅', '🔒', '&times;'] as $needle) {
            $this->assertStringNotContainsString($needle, $html, "Found {$needle}");
        }
    }

    public function test_fund_sources_page_renders_with_meta_counts_and_dialogs(): void
    {
        FundSource::create(['name' => 'Special Development Fund', 'code' => 'SDF', 'is_active' => false]);

        $html = $this->actingAs($this->admin)
            ->get(route('fund-sources.index'))
            ->assertOk()
            ->assertSee('General Appropriations Act of the Bangsamoro')
            ->assertSee('href="'.route('fund-sources.index', ['status' => 'active']).'"', false)
            ->assertSee('href="'.route('fund-sources.index', ['status' => 'inactive']).'"', false)
            ->assertSee('<dialog id="add-fund-source"', false)
            ->assertSee('<dialog id="edit-fund-source"', false)
            ->assertSee('data-modal-open="add-fund-source"', false)
            ->assertSee('Add fund source')
            ->assertDontSee('Budget Management')
            ->assertDontSee('BUDGET MANAGEMENT')
            ->assertDontSee('No actions')
            ->getContent();

        $this->assertCleanMarkup($html);
        $this->assertStringNotContainsString('? ?', $html);
    }

    public function test_fund_source_status_filter_uses_the_link_contract(): void
    {
        FundSource::create(['name' => 'Special Development Fund', 'code' => 'SDF', 'is_active' => false]);

        $this->actingAs($this->admin)
            ->get(route('fund-sources.index', ['status' => 'inactive']))
            ->assertOk()
            ->assertSee('Inactive fund sources')
            ->assertSee('Special Development Fund')
            ->assertDontSee('General Appropriations Act of the Bangsamoro');
    }

    public function test_fund_source_edit_after_validation_error_reopens_the_edit_dialog_for_that_record(): void
    {
        $fund = FundSource::find($this->ids['fund']);
        $other = FundSource::create(['name' => 'Special Development Fund', 'code' => 'SDF', 'is_active' => true]);

        $payload = [
            '_dialog' => 'edit-fund-source',
            'fund_source_id' => $fund->id,
            'name' => 'Renamed fund',
            'code' => 'SDF', // taken by $other
        ];

        $this->actingAs($this->admin)
            ->from(route('fund-sources.index'))
            ->put(route('fund-sources.update', $fund), $payload)
            ->assertRedirect(route('fund-sources.index'))
            ->assertSessionHasErrors('code');

        $html = $this->actingAs($this->admin)
            ->from(route('fund-sources.index'))
            ->followingRedirects()
            ->put(route('fund-sources.update', $fund), $payload)
            ->assertOk()
            ->getContent();

        // The edit dialog opens on load, posts to this record, keeps the typed values.
        $this->assertMatchesRegularExpression('/<dialog id="edit-fund-source"[^>]*data-open-on-load/', $html);
        $this->assertDoesNotMatchRegularExpression('/<dialog id="add-fund-source"[^>]*data-open-on-load/', $html);
        $this->assertStringContainsString('action="'.route('fund-sources.update', $fund).'"', $html);
        $this->assertStringContainsString('name="fund_source_id" value="'.$fund->id.'"', $html);
        $this->assertStringContainsString('value="Renamed fund"', $html);
        $this->assertStringContainsString('id="edit-fund-source-field-code-error"', $html);
        $this->assertStringNotContainsString('id="add-fund-source-field-code-error"', $html);
        $this->assertSame('General Appropriations Act of the Bangsamoro', $fund->fresh()->name);
        $this->assertSame('SDF', $other->fresh()->code);
    }

    public function test_fund_source_buttons_follow_the_route_permission_not_the_module_permission(): void
    {
        // Module permissions only: the write routes need organization-management.update.
        $viewer = $this->userWithPermissions(['fund-sources.view', 'fund-sources.create', 'fund-sources.update']);

        $this->actingAs($viewer)
            ->get(route('fund-sources.index'))
            ->assertOk()
            ->assertDontSee('data-modal-open="add-fund-source"', false)
            ->assertDontSee('<dialog id="edit-fund-source"', false)
            ->assertDontSee(route('fund-sources.toggle-status', $this->ids['fund']));

        $this->actingAs($viewer)
            ->post(route('fund-sources.store'), ['name' => 'X'])
            ->assertForbidden();

        $manager = $this->userWithPermissions(['fund-sources.view', 'organization-management.update']);

        $this->actingAs($manager)
            ->get(route('fund-sources.index'))
            ->assertSee('data-modal-open="add-fund-source"', false)
            ->assertSee(route('fund-sources.toggle-status', $this->ids['fund']));
    }

    public function test_fund_source_deactivate_uses_the_two_step_confirm(): void
    {
        $this->actingAs($this->admin)
            ->get(route('fund-sources.index'))
            ->assertSee('data-x-confirm', false)
            ->assertSee('data-confirm-title="Deactivate General Appropriations Act of the Bangsamoro?"', false);

        $this->actingAs($this->admin)
            ->post(route('fund-sources.toggle-status', $this->ids['fund']))
            ->assertRedirect(route('fund-sources.index'))
            ->assertSessionHas('success');

        $this->assertFalse((bool) FundSource::find($this->ids['fund'])->is_active);
    }

    /* ---------------- Programs and outputs ---------------- */

    public function test_programs_link_to_outputs_only_with_outputs_view(): void
    {
        $program = Program::find($this->ids['program']);

        $this->actingAs($this->admin)
            ->get(route('programs.index'))
            ->assertOk()
            ->assertSee('href="'.route('programs.outputs.index', $program).'"', false)
            ->assertDontSee('No actions')
            ->assertDontSee('Budget Management');

        $viewer = $this->userWithPermissions(['programs.view']);

        $html = $this->actingAs($viewer)
            ->get(route('programs.index'))
            ->assertOk()
            ->assertSee('Revenue Generation Program')
            ->assertDontSee(route('programs.outputs.index', $program))
            ->assertDontSee('data-modal-open="add-program"', false)
            ->getContent();

        $this->assertCleanMarkup($html);
    }

    public function test_outputs_page_has_a_real_breadcrumb_and_status_filter(): void
    {
        $program = Program::find($this->ids['program']);
        OutputCategory::create(['program_id' => $program->id, 'name' => 'Retired output', 'is_active' => false]);

        $html = $this->actingAs($this->admin)
            ->get(route('programs.outputs.index', [$program, 'status' => 'inactive']))
            ->assertOk()
            ->assertSee('aria-label="Breadcrumb"', false)
            ->assertSee('href="'.route('programs.index').'"', false)
            ->assertSee('Retired output')
            ->assertDontSee('Taxpayer services')
            ->assertSee('data-modal-open="add-output"', false)
            ->getContent();

        $this->assertCleanMarkup($html);

        // Write buttons need organization-management.update plus outputs.create/update.
        $viewer = $this->userWithPermissions(['programs.view', 'outputs.view', 'outputs.create', 'outputs.update']);
        $this->actingAs($viewer)
            ->get(route('programs.outputs.index', $program))
            ->assertOk()
            ->assertDontSee('data-modal-open="add-output"', false)
            ->assertDontSee('<dialog id="edit-output"', false);
    }

    /* ---------------- Fiscal years ---------------- */

    public function test_fiscal_years_page_uses_meta_counts_and_two_step_actions(): void
    {
        FiscalYear::create(['year' => 2027, 'start_date' => '2027-01-01', 'end_date' => '2027-12-31', 'status' => 'Draft']);

        $html = $this->actingAs($this->admin)
            ->get(route('fiscal-years.index'))
            ->assertOk()
            ->assertSee('Active year:', false)
            ->assertSee('FY 2026')
            ->assertSee('1 Jan 2026')
            ->assertSee('href="'.route('fiscal-years.index').'?status=draft"', false)
            ->assertSee('data-confirm-title="Activate FY 2027?"', false)
            ->assertSee('FY 2026 will be closed.')
            ->assertSee('data-confirm-title="Close FY 2026?"', false)
            ->assertSee('href="'.route('paps.index', ['fiscal_year_id' => $this->ids['fy']]).'"', false)
            ->assertDontSee('SYSTEM CONFIGURATION')
            ->assertDontSee('fy-summary-card', false)
            ->getContent();

        $this->assertCleanMarkup($html);
    }

    public function test_activating_a_closed_fiscal_year_reports_an_error_message(): void
    {
        $closed = FiscalYear::create(['year' => 2024, 'start_date' => '2024-01-01', 'end_date' => '2024-12-31', 'status' => 'Closed']);

        $this->actingAs($this->admin)
            ->patch(route('fiscal-years.activate', $closed))
            ->assertRedirect(route('fiscal-years.index'))
            ->assertSessionHas('error');

        $this->assertSame('Closed', $closed->fresh()->status);
    }

    /* ---------------- Task types ---------------- */

    // The unused stand-alone create view was removed; the page uses add/edit dialogs instead.
    public function test_task_types_page_and_orphan_create_view(): void
    {
        $this->assertFileDoesNotExist(resource_path('views/task-types/create.blade.php'));

        $template = WorkflowTemplate::create(['name' => 'Output review', 'process_type' => 'task', 'version' => 1, 'is_active' => true]);
        TaskType::create(['title' => 'Activity Proposal Form', 'category' => 'Planning', 'workflow_template_id' => $template->id, 'is_active' => true]);

        $html = $this->actingAs($this->admin)
            ->get(route('task-types.index'))
            ->assertOk()
            ->assertSee('Activity Proposal Form')
            ->assertSee('data-modal-open="add-task-type"', false)
            ->assertSee('<dialog id="edit-task-type"', false)
            ->assertSee('data-confirm-title="Deactivate Activity Proposal Form?"', false)
            ->assertSee(e(route('workflow-templates.index', ['search' => 'Output review', 'template' => $template->id])).'#template-'.$template->id, false)
            ->getContent();

        $this->assertCleanMarkup($html);

        // Task types have their own permissions (TaskTypePermissionsTest).
        $this->actingAs($this->userWithPermissions(['organization-management.view']))
            ->get(route('task-types.index'))
            ->assertForbidden();
    }

    /* ---------------- Workflow templates ---------------- */

    /**
     * Creates an "Output review" task workflow template with two stages
     * (Division review, then Sector approval) and returns it with its steps
     * loaded. Active templates cannot be edited, so tests default to inactive.
     */
    protected function templateWithStages(bool $active = false): WorkflowTemplate
    {
        $template = WorkflowTemplate::create(['name' => 'Output review', 'process_type' => 'task', 'version' => 1, 'is_active' => $active]);

        foreach (['Division review', 'Sector approval'] as $i => $name) {
            WorkflowStep::create([
                'workflow_template_id' => $template->id,
                'step_order' => $i + 1,
                'step_name' => $name,
                'action_type' => $i ? 'approval' : 'review',
                'completion_rule' => 'all',
                'allow_return' => true,
            ]);
        }

        return $template->fresh('steps');
    }

    public function test_workflow_templates_page_opens_the_requested_template_without_js_handlers(): void
    {
        $template = $this->templateWithStages();

        $html = $this->actingAs($this->admin)
            ->get(route('workflow-templates.index', ['template' => $template->id]))
            ->assertOk()
            ->assertSee('id="template-'.$template->id.'"', false)
            ->assertSee('Division review')
            ->assertSee('aria-label="Move Division review down"', false)
            ->assertSee('aria-label="Move Sector approval up"', false)
            ->assertSee('name="assignee"', false)
            ->assertSee('<optgroup label="Roles">', false)
            ->assertSee('<dialog id="edit-stage"', false)
            ->assertDontSee('System Administration')
            ->getContent();

        $this->assertMatchesRegularExpression('/<details class="wf-stages"\s+open/', $html);
        $this->assertCleanMarkup($html);
    }

    public function test_reviewer_is_added_from_the_single_picker_and_returns_to_the_template(): void
    {
        $template = $this->templateWithStages();
        $step = $template->steps->first();
        $roleId = Role::where('name', 'Division Head')->value('id');

        $this->actingAs($this->admin)
            ->from(route('workflow-templates.index'))
            ->post(route('workflow-templates.assignees.store', [$template->id, $step->id]), ['assignee' => 'role:'.$roleId])
            ->assertRedirect(route('workflow-templates.index', ['template' => $template->id]).'#template-'.$template->id)
            ->assertSessionHas('success');

        $this->assertDatabaseHas('workflow_template_assignees', [
            'workflow_template_step_id' => $step->id,
            'assignment_type' => 'role',
            'assignment_id' => $roleId,
        ]);

        // A record that does not exist is refused.
        $this->actingAs($this->admin)
            ->post(route('workflow-templates.assignees.store', [$template->id, $step->id]), ['assignee' => 'user:999999'])
            ->assertSessionHas('error');
    }

    public function test_reviewers_cannot_be_added_to_an_active_template(): void
    {
        $template = $this->templateWithStages(active: true);
        $step = $template->steps->first();

        $this->actingAs($this->admin)
            ->post(route('workflow-templates.assignees.store', [$template->id, $step->id]), ['assignee' => 'user:'.$this->staff->id])
            ->assertSessionHas('error');

        $this->assertDatabaseMissing('workflow_template_assignees', ['workflow_template_step_id' => $step->id]);
    }

    public function test_workflow_buttons_follow_organization_management_update(): void
    {
        $this->templateWithStages();
        // Every workflow-templates.* permission, but not organization-management.update: no write controls.
        $viewer = $this->userWithPermissions(['workflow-templates.view', 'workflow-templates.create', 'workflow-templates.update', 'workflow-templates.delete', 'workflow-templates.activate']);

        $this->actingAs($viewer)
            ->get(route('workflow-templates.index'))
            ->assertOk()
            ->assertDontSee('data-modal-open="add-workflow"', false)
            ->assertDontSee('name="assignee"', false)
            ->assertDontSee('data-x-confirm', false);
    }

    /* ---------------- Roles ---------------- */

    public function test_roles_page_only_offers_delete_for_unused_custom_roles(): void
    {
        $custom = Role::create(['name' => 'Division encoder', 'is_system' => false]);

        $html = $this->actingAs($this->admin)
            ->get(route('roles.index'))
            ->assertOk()
            ->assertSee('data-confirm-title="Delete Division encoder?"', false)
            ->assertDontSee('data-confirm-title="Delete Staff?"', false)
            ->assertSee('data-permissions-all="1"', false)
            ->assertSee('href="'.route('users.index', ['role_id' => Role::where('name', 'Staff')->value('id')]).'"', false)
            ->getContent();

        $this->assertCleanMarkup($html);

        $this->actingAs($this->admin)
            ->delete(route('roles.destroy', $custom))
            ->assertRedirect(route('roles.index'))
            ->assertSessionHas('success');

        $this->assertDatabaseMissing('roles', ['id' => $custom->id]);
    }

    /* ---------------- Organization ---------------- */

    public function test_organization_tab_lives_in_the_url_with_tab_roles_and_new_wording(): void
    {
        $html = $this->actingAs($this->admin)
            ->get(route('organization.index', ['tab' => 'sections']))
            ->assertOk()
            ->assertSee('role="tablist"', false)
            ->assertSee('Sectors')
            ->assertSee('Sections')
            ->assertSee('Assessment Section')
            ->assertSee('Add section')
            ->assertDontSee('Organizational Units')
            ->assertDontSee('Add Office')
            ->assertDontSee('Office Name')
            ->getContent();

        $this->assertMatchesRegularExpression('/id="org-tab-sections"\s+aria-controls="org-panel-sections"\s+aria-selected="true"/', $html);
        $this->assertMatchesRegularExpression('/id="org-tab-sectors"\s+aria-controls="org-panel-sectors"\s+aria-selected="false"/', $html);
        $this->assertMatchesRegularExpression('/id="org-panel-sectors"[^>]*hidden/', $html);
        $this->assertDoesNotMatchRegularExpression('/id="org-panel-sections"[^>]*hidden/', $html);
        $this->assertStringContainsString('href="'.e(route('organization.index', ['tab' => 'divisions'])).'"', $html);
        $this->assertCleanMarkup($html);
    }

    public function test_organization_saves_return_to_their_tab(): void
    {
        $this->actingAs($this->admin)
            ->from(route('organization.index', ['tab' => 'divisions', 'search' => 'Rev']))
            ->post(route('organization.divisions.store'), ['name' => 'Audit Division', 'office_id' => $this->ids['ros']])
            ->assertRedirect(route('organization.index', ['search' => 'Rev', 'tab' => 'divisions']))
            ->assertSessionHas('success', 'Division Audit Division added.');

        // Coming from the default tab, a section status change lands on the Sections tab.
        $this->actingAs($this->admin)
            ->from(route('organization.index'))
            ->patch(route('organization.status', ['type' => 'unit', 'id' => $this->ids['unit']]))
            ->assertRedirect(route('organization.index', ['tab' => 'sections']))
            ->assertSessionHas('success', 'Section Assessment Section deactivated.');
    }

    public function test_organization_create_and_update_buttons_follow_their_own_permissions(): void
    {
        // Create without update: Add buttons only, no edit dialogs or status toggles.
        $creator = $this->userWithPermissions(['organization-management.view', 'organization-management.create']);

        $this->actingAs($creator)
            ->get(route('organization.index'))
            ->assertOk()
            ->assertSee('data-modal-open="add-sector"', false)
            ->assertDontSee('data-modal-open="edit-sector"', false)
            ->assertDontSee('data-x-confirm', false);
    }

    /* ---------------- Google Drive ---------------- */

    public function test_google_drive_page_without_a_connection(): void
    {
        $html = $this->actingAs($this->admin)
            ->get(route('google.drive.folders.index'))
            ->assertOk()
            ->assertSee('Google Drive is not connected')
            ->assertSee('href="'.route('google.drive.connect').'"', false)
            ->getContent();

        $this->assertCleanMarkup($html);
    }

    /* ---------------- Review fixes ---------------- */

    /** Every id on the page is unique (labels must reach their own control). */
    protected function assertUniqueIds(string $html, string $page): void
    {
        preg_match_all('/\sid="([^"]+)"/', $html, $matches);
        $ids = $matches[1];

        $this->assertSame(
            [],
            array_values(array_unique(array_diff_assoc($ids, array_unique($ids)))),
            "Duplicate ids on {$page}."
        );
    }

    // Variables from the per-template/per-stage loops must not prefill the shared add/edit dialogs.
    public function test_workflow_template_loops_do_not_leak_into_the_dialog_fields(): void
    {
        $template = $this->templateWithStages();

        $html = $this->actingAs($this->admin)
            ->get(route('workflow-templates.index'))
            ->assertOk()
            ->getContent();

        $this->assertStringNotContainsString('type="organizational_unit"', $html);
        $this->assertStringNotContainsString('value="budget" selected', $html);
        $this->assertMatchesRegularExpression('/<input type="text" id="add-workflow-field-name" name="name"\s+value=""/', $html);
        $this->assertMatchesRegularExpression('/<textarea id="add-workflow-field-description"[^>]*>\s*<\/textarea>/', $html);
        $this->assertMatchesRegularExpression('/<input type="text" id="add-stage-'.$template->id.'-field-step-name" name="step_name"\s+value=""/', $html);
        $this->assertMatchesRegularExpression('/<input type="number" id="add-stage-'.$template->id.'-field-due-days" name="due_days"\s+value=""/', $html);
        $this->assertMatchesRegularExpression('/<input type="text" id="edit-stage-field-step-name"/', $html);
        // value="budget" appears only as an <option> of a process select.
        $this->assertSame(substr_count($html, '<option value="budget"'), substr_count($html, 'value="budget"'));
    }

    public function test_admin_pages_have_no_duplicate_ids(): void
    {
        $this->templateWithStages();
        TaskType::create(['title' => 'Activity Proposal Form', 'category' => 'Planning', 'is_active' => true]);

        $pages = [
            'fund-sources.index',
            'programs.index',
            'fiscal-years.index',
            'task-types.index',
            'workflow-templates.index',
            'roles.index',
            'users.index',
        ];

        foreach ($pages as $page) {
            $html = $this->actingAs($this->admin)->get(route($page))->assertOk()->getContent();
            $this->assertUniqueIds($html, $page);
        }

        foreach (['sectors', 'divisions', 'sections', 'positions'] as $tab) {
            $html = $this->actingAs($this->admin)->get(route('organization.index', ['tab' => $tab]))->assertOk()->getContent();
            $this->assertUniqueIds($html, 'organization '.$tab);
        }
    }

    public function test_field_labels_point_at_their_own_controls(): void
    {
        $html = $this->actingAs($this->admin)->get(route('fund-sources.index'))->assertOk()->getContent();

        $this->assertStringContainsString('for="add-fund-source-field-description"', $html);
        $this->assertStringContainsString('<textarea id="add-fund-source-field-description"', $html);
        $this->assertStringContainsString('id="add-fund-source-description"', $html); // the dialog's own text
    }

    public function test_admin_lists_use_the_app_pager_not_the_tailwind_default(): void
    {
        // 12 extra fund sources (13 with the fixture) to get a second page.
        foreach (range(1, 12) as $i) {
            FundSource::create(['name' => 'Fund '.$i, 'code' => 'F'.$i, 'is_active' => true]);
        }

        $html = $this->actingAs($this->admin)
            ->get(route('fund-sources.index'))
            ->assertOk()
            ->assertSee('<nav class="pager" aria-label="Pagination">', false)
            ->assertSee('rel="next"', false)
            ->assertSee('aria-current="page"', false)
            ->assertSee('<span class="btn btn--secondary btn--sm" aria-disabled="true">', false)
            ->getContent();

        $this->assertStringNotContainsString('<svg', $html);
        $this->assertStringNotContainsString(' results', $html);
        $this->assertStringNotContainsString('sm:hidden', $html);

        $this->actingAs($this->admin)
            ->get(route('fund-sources.index', ['page' => 2]))
            ->assertOk()
            ->assertSee('rel="prev"', false);
    }

    public function test_row_actions_are_named_groups(): void
    {
        $this->templateWithStages();

        $this->actingAs($this->admin)
            ->get(route('fund-sources.index'))
            ->assertOk()
            ->assertSee('role="group" aria-label="Actions for General Appropriations Act of the Bangsamoro"', false);

        $this->actingAs($this->admin)
            ->get(route('workflow-templates.index'))
            ->assertOk()
            ->assertSee('role="group" aria-label="Actions for Output review"', false)
            ->assertSee('role="group" aria-label="Actions for stage Division review"', false);
    }

    public function test_role_dialog_shows_readable_permission_labels(): void
    {
        Permission::firstOrCreate(
            ['name' => 'fiscal-year-management.view'],
            ['module' => 'Fiscal Year Management', 'description' => 'View fiscal years']
        );

        $html = $this->actingAs($this->admin)
            ->get(route('roles.index'))
            ->assertOk()
            ->assertSee('<h3>Fiscal year management</h3>', false)
            ->assertSee('<small class="code">fiscal-year-management.view</small>', false)
            ->getContent();

        $this->assertStringNotContainsString('<strong>fiscal-year-management.view</strong>', $html);
        $this->assertStringNotContainsString('<h3>Fiscal Year Management</h3>', $html);
    }
}
