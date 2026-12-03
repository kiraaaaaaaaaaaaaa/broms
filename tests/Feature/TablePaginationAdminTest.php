<?php

namespace Tests\Feature;

use App\Models\Division;
use App\Models\FiscalYear;
use App\Models\FundSource;
use App\Models\Office;
use App\Models\OrganizationalUnit;
use App\Models\OutputCategory;
use App\Models\Position;
use App\Models\Program;
use App\Models\Role;
use App\Models\TaskType;
use App\Models\WorkflowStep;
use App\Models\WorkflowTemplate;

/**
 * TablePaginationTest, admin screens (Step 5 module pass): roles, fiscal
 * years, fund sources, programs, outputs, task types, workflow templates
 * and the four organization tables use <x-pagination> (rows per page
 * 5 / 10 / 50, anything else is 10, filters kept), column toggles with
 * required identity + actions columns, <x-filter-bar>, escaped search
 * (Searchable), one <h1>, searchable dropdowns and confirm dialogs.
 * Users is covered in TablePaginationTest. Fixtures: ReportTestCase.
 */
class TablePaginationAdminTest extends ReportTestCase
{
    /**
     * Admin lists: route, plural label in the count, table id, model, a
     * factory for one extra row.
     *
     * @return array<string, array{0: string, 1: string, 2: ?string, 3: \Closure(int): mixed, 4: \Closure(): int}>
     */
    private function lists(): array
    {
        $program = Program::find($this->ids['program']);

        return [
            'roles' => [
                route('roles.index'), 'roles', 'roles',
                fn (int $i) => Role::create(['name' => 'Paged role '.$i, 'is_system' => false]),
                fn () => Role::count(),
            ],
            'fiscal-years' => [
                route('fiscal-years.index'), 'fiscal years', 'fiscal-years',
                fn (int $i) => FiscalYear::create(['year' => 2040 + $i, 'start_date' => (2040 + $i).'-01-01', 'end_date' => (2040 + $i).'-12-31', 'status' => 'Draft']),
                fn () => FiscalYear::count(),
            ],
            'fund-sources' => [
                route('fund-sources.index'), 'fund sources', 'fund-sources',
                fn (int $i) => FundSource::create(['name' => 'Paged fund '.$i, 'code' => 'PF'.$i, 'is_active' => true]),
                fn () => FundSource::count(),
            ],
            'programs' => [
                route('programs.index'), 'programs', 'programs',
                fn (int $i) => Program::create(['name' => 'Paged program '.$i, 'code' => 'PP'.$i, 'is_active' => true]),
                fn () => Program::count(),
            ],
            'outputs' => [
                route('programs.outputs.index', $program), 'outputs', 'outputs',
                fn (int $i) => OutputCategory::create(['program_id' => $program->id, 'name' => 'Paged output '.$i, 'code' => 'PO'.$i, 'is_active' => true]),
                fn () => $program->outputs()->count(),
            ],
            'task-types' => [
                route('task-types.index'), 'task types', 'task-types',
                fn (int $i) => TaskType::create(['title' => 'Paged task type '.$i, 'is_active' => true]),
                fn () => TaskType::count(),
            ],
            'workflow-templates' => [
                route('workflow-templates.index'), 'templates', null, // cards, no table
                fn (int $i) => WorkflowTemplate::create(['name' => 'Paged template '.$i, 'process_type' => 'task', 'version' => 1, 'is_active' => false]),
                fn () => WorkflowTemplate::count(),
            ],
        ];
    }

    /**
     * Appends $query to $base, which may already carry a query string.
     */
    private function url(string $base, array $query): string
    {
        return $base.(str_contains($base, '?') ? '&' : '?').http_build_query($query);
    }

    /** The part of a page from $marker to the end of that list (table or cards). */
    private function listHtml(string $html, string $marker): string
    {
        $start = strpos($html, $marker);
        $this->assertNotFalse($start, "list {$marker}");
        $rest = substr($html, $start);
        $end = strpos($rest, str_starts_with($marker, 'data-table-id') ? '</table>' : '<dialog');

        return $end === false ? $rest : substr($rest, 0, $end);
    }

    /**
     * Adds 12 rows to each admin list, then checks 5, 50 and invalid page sizes.
     */
    public function test_admin_lists_offer_five_ten_or_fifty_rows_and_anything_else_is_ten(): void
    {
        foreach ($this->lists() as $name => [$url, $label, , $make, $count]) {
            foreach (range(1, 12) as $i) {
                $make($i);
            }
            $total = $count();

            $five = $this->actingAs($this->admin)->get($this->url($url, ['per_page' => 5]))->assertOk()->getContent();
            $this->assertStringContainsString('Showing 1–5 of '.$total.' '.$label, $five, $name);
            $this->assertStringContainsString('<option value="5" selected>5</option>', $five, $name);
            $this->assertStringContainsString('<nav class="pager" aria-label="Pagination">', $five, $name);

            $fifty = $this->actingAs($this->admin)->get($this->url($url, ['per_page' => 50]))->assertOk()->getContent();
            $this->assertStringContainsString('Showing 1–'.min(50, $total).' of '.$total.' '.$label, $fifty, $name);

            foreach (['100000', 'abc', '7'] as $bad) {
                $html = $this->actingAs($this->admin)->get($this->url($url, ['per_page' => $bad]))->assertOk()->getContent();
                $this->assertStringContainsString('Showing 1–10 of '.$total.' '.$label, $html, "{$name} {$bad}");
                $this->assertStringContainsString('<option value="10" selected>10</option>', $html, "{$name} {$bad}");
            }

            // The old footer markup is gone.
            $this->assertStringNotContainsString('relative inline-flex', $five, $name);
        }
    }

    /**
     * Checked on fund sources (table) and workflow templates (cards).
     */
    public function test_admin_rows_per_page_form_and_filter_bar_keep_the_filters(): void
    {
        foreach (range(1, 12) as $i) {
            FundSource::create(['name' => 'Paged fund '.$i, 'code' => 'PF'.$i, 'is_active' => true]);
        }

        $html = $this->actingAs($this->admin)
            ->get(route('fund-sources.index', ['search' => 'Paged', 'status' => 'active', 'page' => 2, 'per_page' => 5]))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Showing 6–10 of 12 fund sources', $html);

        preg_match('/<form method="GET" action="[^"]*" class="table-pagination__size" data-per-page-form>(.*?)<\/form>/s', $html, $m);
        $this->assertNotEmpty($m, 'rows-per-page form');
        $this->assertStringContainsString('<input type="hidden" name="search" value="Paged">', $m[1]);
        $this->assertStringContainsString('<input type="hidden" name="status" value="active">', $m[1]);
        $this->assertStringNotContainsString('name="page"', $m[1]);

        // Pager links keep the filters and the page size.
        $this->assertMatchesRegularExpression('/href="[^"]*per_page=5[^"]*page=3|href="[^"]*page=3[^"]*per_page=5/', $html);

        // The filter bar keeps the page size; Reset keeps it too.
        $this->assertStringContainsString('class="filter-bar x-filter-bar" role="search" aria-label="Filter fund sources"', $html);
        $this->assertStringContainsString('<input type="hidden" name="per_page" value="5">', $html);
        $this->assertStringContainsString('href="'.route('fund-sources.index').'?per_page=5" class="btn btn--ghost"', $html);

        // Same on the workflow templates cards.
        foreach (range(1, 7) as $i) {
            WorkflowTemplate::create(['name' => 'Paged template '.$i, 'process_type' => 'task', 'version' => 1, 'is_active' => false]);
        }
        $cards = $this->actingAs($this->admin)
            ->get(route('workflow-templates.index', ['process_type' => 'task', 'per_page' => 5]))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('Showing 1–5 of 7 templates', $cards);
        $this->assertStringContainsString('<input type="hidden" name="process_type" value="task">', $cards);
        $this->assertMatchesRegularExpression('/href="[^"]*page=2[^"]*"/', $cards);
    }

    /**
     * Also covers the four organization tabs; workflow templates (cards) have no column toggle.
     */
    public function test_admin_tables_have_column_toggles_with_required_identity_and_actions(): void
    {
        foreach ($this->lists() as $name => [$url, , $tableId, $make]) {
            $make(1);

            $html = $this->actingAs($this->admin)->get($url)->assertOk()->getContent();

            if ($tableId === null) {
                // Workflow templates are cards: paging only.
                $this->assertStringNotContainsString('data-col-toggle', $html, $name);

                continue;
            }

            $this->assertStringContainsString('<table class="table" data-table-id="'.$tableId.'" data-col-toggle>', $html, $name);
            $this->assertStringContainsString('<div class="col-toggle" data-col-toggle-for="'.$tableId.'" hidden>', $html, $name);
            $this->assertMatchesRegularExpression('/<th scope="col" data-col="[a-z_]+" data-col-required>/', $html, $name);
            $this->assertStringContainsString('data-col="actions" data-col-label="Actions" data-col-required', $html, $name);
            // One h1 per page.
            $this->assertSame(1, substr_count($html, '<h1'), $name);
        }

        Position::create(['title' => 'Revenue Officer I', 'is_active' => true]); // the fixtures have none

        foreach (['sectors', 'divisions', 'sections', 'positions'] as $tab) {
            $html = $this->actingAs($this->admin)->get(route('organization.index', ['tab' => $tab]))->assertOk()->getContent();
            $this->assertSame(1, substr_count($html, '<h1'), $tab);
            $this->assertStringContainsString('<table class="table" data-table-id="org-'.$tab.'" data-col-toggle>', $html);
        }

        $workflows = $this->actingAs($this->admin)->get(route('workflow-templates.index'))->assertOk()->getContent();
        $this->assertSame(1, substr_count($workflows, '<h1'));
    }

    /**
     * Each organization table has its own page and rows-per-page keys, and changing one keeps the others.
     */
    public function test_organization_tables_page_independently(): void
    {
        foreach (range(1, 12) as $i) {
            Office::create(['name' => 'Paged sector '.str_pad((string) $i, 2, '0', STR_PAD_LEFT), 'code' => 'PS'.$i, 'is_active' => true]);
            Position::create(['title' => 'Paged position '.str_pad((string) $i, 2, '0', STR_PAD_LEFT), 'is_active' => true]);
        }
        $offices = Office::count();
        $positions = Position::count();

        $html = $this->actingAs($this->admin)
            ->get(route('organization.index', [
                'tab' => 'sectors',
                'search' => 'Paged',
                'offices_per_page' => 5,
                'positions_page' => 2,
            ]))
            ->assertOk()
            ->getContent();

        // Sectors: 5 a page; positions: the default 10, on page 2.
        $this->assertStringContainsString('Showing 1–5 of 12 sectors', $html);
        $this->assertStringContainsString('Showing 11–12 of 12 positions', $html);
        $this->assertStringContainsString('<label for="per-page-offices-per-page">Rows per page</label>', $html);
        $this->assertStringContainsString('<label for="per-page-positions-per-page">Rows per page</label>', $html);

        $forms = [];
        preg_match_all('/<form method="GET" action="[^"]*" class="table-pagination__size" data-per-page-form>(.*?)<\/form>/s', $html, $all);
        foreach ($all[1] as $form) {
            preg_match('/<select id="per-page-([a-z-]+)"/', $form, $key);
            $forms[$key[1]] = $form;
        }

        // Changing sectors' rows per page keeps the positions page and opens the sectors tab.
        $sectors = $forms['offices-per-page'];
        $this->assertStringContainsString('<input type="hidden" name="tab" value="sectors">', $sectors);
        $this->assertStringContainsString('<input type="hidden" name="positions_page" value="2">', $sectors);
        $this->assertStringContainsString('<input type="hidden" name="search" value="Paged">', $sectors);
        $this->assertStringNotContainsString('name="offices_page"', $sectors);
        $this->assertStringContainsString('<option value="5" selected>5</option>', $sectors);

        // Changing positions' rows per page keeps sectors' choice and starts positions on page 1.
        $positionsForm = $forms['positions-per-page'];
        $this->assertStringContainsString('<input type="hidden" name="tab" value="positions">', $positionsForm);
        $this->assertStringContainsString('<input type="hidden" name="offices_per_page" value="5">', $positionsForm);
        $this->assertStringNotContainsString('name="positions_page"', $positionsForm);
        $this->assertStringContainsString('<option value="10" selected>10</option>', $positionsForm);

        // Pager links of one table keep the other table's state.
        $this->assertMatchesRegularExpression('/href="[^"]*offices_page=2[^"]*"/', $html);
        preg_match('/href="([^"]*offices_page=2[^"]*)"/', $html, $link);
        $link = html_entity_decode($link[1]);
        $this->assertStringContainsString('offices_per_page=5', $link);
        $this->assertStringContainsString('positions_page=2', $link);
        $this->assertStringContainsString('tab=sectors', $link);

        // The filter bar and tab links keep each table's rows per page.
        $this->assertStringContainsString('<input type="hidden" name="offices_per_page" value="5">', $html);
        $this->assertStringContainsString('href="'.e(route('organization.index', ['search' => 'Paged', 'offices_per_page' => '5', 'tab' => 'divisions'])).'"', $html);

        // Invalid values fall back to 10 for that table only.
        $bad = $this->actingAs($this->admin)
            ->get(route('organization.index', ['divisions_per_page' => 999, 'units_per_page' => 50]))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('Showing 1–'.min(10, $offices).' of '.$offices.' sectors', $bad);
        $this->assertStringContainsString('Showing 1–'.min(10, $positions).' of '.$positions.' positions', $bad);
    }

    /**
     * Saving a sector returns to the list with the search and rows per page, on the sectors tab, without the old page.
     */
    public function test_organization_save_returns_with_the_rows_per_page(): void
    {
        $this->actingAs($this->admin)
            ->from(route('organization.index', ['tab' => 'divisions', 'search' => 'Rev', 'divisions_per_page' => 50, 'divisions_page' => 3]))
            ->post(route('organization.offices.store'), ['name' => 'Kept Sector', 'code' => 'KS'])
            ->assertRedirect(route('organization.index', ['search' => 'Rev', 'divisions_per_page' => 50, 'tab' => 'sectors']));
    }

    public function test_admin_saves_return_to_the_same_search_rows_and_page(): void
    {
        $fund = FundSource::create(['name' => 'Kept fund', 'code' => 'KF', 'is_active' => true]);
        $index = route('fund-sources.index');

        // Search, status, rows per page and page come back; other keys do not.
        $this->actingAs($this->admin)
            ->from($index.'?search=Kept&per_page=50&page=2&junk=1')
            ->post(route('fund-sources.toggle-status', $fund))
            ->assertRedirect($index.'?search=Kept&per_page=50&page=2');

        // With a status filter the row may leave the list: back to page 1.
        $this->actingAs($this->admin)
            ->from($index.'?status=inactive&per_page=50&page=2')
            ->post(route('fund-sources.toggle-status', $fund))
            ->assertRedirect($index.'?status=inactive&per_page=50');

        // Coming from somewhere else: the plain list.
        $this->actingAs($this->admin)
            ->from(route('dashboard'))
            ->post(route('fund-sources.toggle-status', $fund))
            ->assertRedirect($index);

        // A deleted row drops the page (it may now be empty).
        $role = Role::create(['name' => 'Short-lived role', 'is_system' => false]);
        $this->actingAs($this->admin)
            ->from(route('roles.index').'?search=Short&per_page=5&page=3')
            ->delete(route('roles.destroy', $role))
            ->assertRedirect(route('roles.index').'?search=Short&per_page=5');

        // Outputs keep their program in the path.
        $program = Program::find($this->ids['program']);
        $output = OutputCategory::create(['program_id' => $program->id, 'name' => 'Kept output', 'is_active' => true]);
        $outputs = route('programs.outputs.index', $program);
        $this->actingAs($this->admin)
            ->from($outputs.'?per_page=5&page=2')
            ->post(route('programs.outputs.toggle-status', [$program, $output]))
            ->assertRedirect($outputs.'?per_page=5&page=2');

        // Users also keep the division and role filters.
        $users = route('users.index');
        $this->actingAs($this->admin)
            ->from($users.'?division_id='.$this->ids['rod'].'&role_id=none&per_page=50')
            ->put(route('users.update', $this->staff), [
                'name' => $this->staff->name,
                'email' => $this->staff->email,
                'role_ids' => $this->staff->roles()->pluck('roles.id')->all(),
            ])
            ->assertRedirect($users.'?division_id='.$this->ids['rod'].'&role_id=none&per_page=50');
    }

    public function test_empty_list_reset_keeps_the_rows_per_page(): void
    {
        $html = $this->actingAs($this->admin)
            ->get(route('fund-sources.index', ['search' => 'nothing-matches-this', 'per_page' => 50]))
            ->assertOk()
            ->assertSee('Reset filters')
            ->getContent();

        // The filter bar's Reset and the empty state's Reset go to the same place.
        $this->assertSame(2, substr_count($html, 'href="'.route('fund-sources.index').'?per_page=50"'));
    }

    /**
     * Only users already assigned to a step or re-selected in old input are
     * loaded into the view, not every account.
     */
    public function test_workflow_page_loads_only_the_people_it_shows(): void
    {
        $template = WorkflowTemplate::create(['name' => 'People review', 'process_type' => 'task', 'version' => 1, 'is_active' => false]);
        $step = WorkflowStep::create([
            'workflow_template_id' => $template->id,
            'step_order' => 1,
            'step_name' => 'Section review',
            'action_type' => 'review',
            'completion_rule' => 'all',
            'allow_return' => true,
        ]);
        $step->assignees()->create(['assignment_type' => 'user', 'assignment_id' => $this->divisionHead->id]);

        $dialog = 'add-person-'.$template->id.'-'.$step->id;

        $response = $this->actingAs($this->admin)
            ->withSession(['_old_input' => ['_dialog' => $dialog, 'assignment_type' => 'user', 'assignment_id' => (string) $this->staff->id]])
            ->get(route('workflow-templates.index', ['template' => $template->id]))
            ->assertOk()
            ->assertSee('Or add a role, position, sector, division or section to Section review')
            ->assertViewHas('users', fn ($users) => $users->pluck('id')->sort()->values()->all() === collect([$this->divisionHead->id, $this->staff->id])->sort()->values()->all());

        // The person picked before the failed save is still picked.
        $this->assertStringContainsString('<option value="'.$this->staff->id.'" selected>'.e($this->staff->name).'</option>', $response->getContent());
        // The assigned reviewer's name is shown.
        $response->assertSee($this->divisionHead->name);
    }

    /**
     * Every admin list escapes LIKE wildcards in search (Searchable uses ESCAPE '!').
     */
    public function test_admin_searches_match_percent_and_underscore_literally(): void
    {
        $program = Program::find($this->ids['program']);

        $cases = [
            [route('roles.index'), fn (string $n) => Role::create(['name' => $n, 'is_system' => false]), 'data-table-id="roles"'],
            [route('fund-sources.index'), fn (string $n) => FundSource::create(['name' => $n, 'is_active' => true]), 'data-table-id="fund-sources"'],
            [route('programs.index'), fn (string $n) => Program::create(['name' => $n, 'is_active' => true]), 'data-table-id="programs"'],
            [route('programs.outputs.index', $program), fn (string $n) => OutputCategory::create(['program_id' => $program->id, 'name' => $n, 'is_active' => true]), 'data-table-id="outputs"'],
            [route('task-types.index'), fn (string $n) => TaskType::create(['title' => $n, 'is_active' => true]), 'data-table-id="task-types"'],
            [route('workflow-templates.index'), fn (string $n) => WorkflowTemplate::create(['name' => $n, 'process_type' => 'task', 'version' => 1, 'is_active' => false]), 'class="wf-list"'],
            [route('organization.index', ['tab' => 'sectors']), fn (string $n) => Office::create(['name' => $n, 'is_active' => true]), 'data-table-id="org-sectors"'],
            [route('organization.index', ['tab' => 'divisions']), fn (string $n) => Division::create(['name' => $n, 'is_active' => true]), 'data-table-id="org-divisions"'],
            [route('organization.index', ['tab' => 'sections']), fn (string $n) => OrganizationalUnit::create(['name' => $n, 'division_id' => $this->ids['rod'], 'is_active' => true]), 'data-table-id="org-sections"'],
            [route('organization.index', ['tab' => 'positions']), fn (string $n) => Position::create(['title' => $n, 'is_active' => true]), 'data-table-id="org-positions"'],
        ];

        foreach ($cases as $i => [$url, $make, $marker]) {
            $make("Rate 50% Item {$i}");
            $make("Rate 500 Item {$i}");
            $make("Code a_b Item {$i}");
            $make("Code axb Item {$i}");

            // Only the list itself: dialogs elsewhere on the page offer every active record.
            $percent = $this->listHtml($this->actingAs($this->admin)->get($this->url($url, ['search' => '50%']))->assertOk()->getContent(), $marker);
            $this->assertStringContainsString("Rate 50% Item {$i}", $percent, $url);
            $this->assertStringNotContainsString("Rate 500 Item {$i}", $percent, $url);

            $underscore = $this->listHtml($this->actingAs($this->admin)->get($this->url($url, ['search' => 'a_b']))->assertOk()->getContent(), $marker);
            $this->assertStringContainsString("Code a_b Item {$i}", $underscore, $url);
            $this->assertStringNotContainsString("Code axb Item {$i}", $underscore, $url);
        }

        // Fiscal years search the year and status.
        FiscalYear::create(['year' => 2051, 'start_date' => '2051-01-01', 'end_date' => '2051-12-31', 'status' => 'Draft']);
        $years = $this->listHtml(
            $this->actingAs($this->admin)->get(route('fiscal-years.index', ['search' => '2051']))->assertOk()->getContent(),
            'data-table-id="fiscal-years"',
        );
        $this->assertStringContainsString('<span class="cell-title">FY 2051</span>', $years);
        $this->assertStringNotContainsString('<span class="cell-title">FY 2026</span>', $years);

        foreach ([Role::class, FundSource::class, Program::class, OutputCategory::class, TaskType::class, WorkflowTemplate::class, Office::class, Division::class, OrganizationalUnit::class, Position::class, FiscalYear::class] as $model) {
            $this->assertStringContainsString("LIKE ? ESCAPE '!'", $model::query()->search('x')->toSql(), $model);
        }
    }

    public function test_status_toggles_ask_before_activating_and_deactivating(): void
    {
        FundSource::create(['name' => 'Dormant Fund', 'is_active' => false]);

        $html = $this->actingAs($this->admin)->get(route('fund-sources.index'))->assertOk()->getContent();

        // Deactivate: warning dialog via <x-confirm>.
        $this->assertStringContainsString('data-confirm-title="Deactivate General Appropriations Act of the Bangsamoro?"', $html);
        // Activate: a short question first.
        $this->assertStringContainsString('data-confirm-title="Activate Dormant Fund?"', $html);
        $this->assertStringContainsString('data-confirm-button="Activate"', $html);

        WorkflowTemplate::create(['name' => 'Inactive review', 'process_type' => 'task', 'version' => 1, 'is_active' => false]);
        $cards = $this->actingAs($this->admin)->get(route('workflow-templates.index'))->assertOk()->getContent();
        $this->assertStringContainsString('data-confirm-title="Activate Inactive review?"', $cards);
        $this->assertStringContainsString('data-confirm-title="Delete Inactive review?"', $cards);
    }

    /**
     * The add-person picker searches lookup.users remotely; roles, positions and offices stay a searchable select.
     */
    public function test_workflow_reviewer_pickers_search_people_live(): void
    {
        $template = WorkflowTemplate::create(['name' => 'Picker review', 'process_type' => 'task', 'version' => 1, 'is_active' => false]);
        $step = WorkflowStep::create([
            'workflow_template_id' => $template->id,
            'step_order' => 1,
            'step_name' => 'Division review',
            'action_type' => 'review',
            'completion_rule' => 'all',
            'allow_return' => true,
        ]);

        $html = $this->actingAs($this->admin)
            ->get(route('workflow-templates.index', ['template' => $template->id]))
            ->assertOk()
            ->getContent();

        // People: live search through lookup.users, not a list of every account.
        $this->assertStringContainsString('<label for="reviewer-person-'.$step->id.'">Add a person to Division review</label>', $html);
        $this->assertStringContainsString('data-remote="'.route('lookup.users').'"', $html);
        $this->assertStringContainsString('<input type="hidden" name="assignment_type" value="user">', $html);
        $this->assertStringNotContainsString('<optgroup label="People">', $html);
        // Roles, positions and offices: a searchable list.
        $this->assertStringContainsString('<optgroup label="Roles">', $html);
        $this->assertMatchesRegularExpression('/<select id="reviewer-'.$step->id.'" name="assignee" required data-searchable/', $html);

        // The person form adds the user.
        $this->actingAs($this->admin)
            ->from(route('workflow-templates.index'))
            ->post(route('workflow-templates.assignees.store', [$template->id, $step->id]), [
                '_dialog' => 'add-person-'.$template->id.'-'.$step->id,
                'assignment_type' => 'user',
                'assignment_id' => $this->staff->id,
            ])
            ->assertRedirect(route('workflow-templates.index', ['template' => $template->id]).'#template-'.$template->id)
            ->assertSessionHas('success');

        $this->assertDatabaseHas('workflow_template_assignees', [
            'workflow_template_step_id' => $step->id,
            'assignment_type' => 'user',
            'assignment_id' => $this->staff->id,
        ]);

        // The lookup is open to workflow template viewers.
        $this->actingAs($this->admin)->getJson(route('lookup.users', ['q' => 'Jamal']))->assertOk();
    }
}
