<?php

namespace Tests\Feature;

use App\Models\BudgetAllocation;
use App\Models\BudgetTransaction;
use App\Models\PapActivity;

/**
 * Step 5 module pass for PAPs and Activities: rows per page 5/10/50 with
 * <x-pagination>, column toggles, <x-filter-bar> keeping rows per page,
 * escaped search, one <h1>, breadcrumbs on detail pages, client paging on
 * detail sub-tables, searchable dropdowns and confirmation dialogs on
 * delete actions. Fixtures: ReportTestCase.
 */
class PapActivityTablesTest extends ReportTestCase
{
    /**
     * Adds $count extra ROD PAPs coded PAP-L-001, PAP-L-002, ... named "Listed program N".
     */
    private function makePaps(int $count): void
    {
        foreach (range(1, $count) as $i) {
            $this->makePap('PAP-L-'.str_pad((string) $i, 3, '0', STR_PAD_LEFT), 'Listed program '.$i, $this->ids['rod']);
        }
    }

    /**
     * Adds $count Planned, quarter-2 activities ("Barangay visit N") under PAP-T-001.
     */
    private function makeActivities(int $count): void
    {
        foreach (range(1, $count) as $i) {
            PapActivity::create(['pap_id' => $this->papRod->id, 'title' => "Barangay visit {$i}", 'status' => 'Planned', 'quarter' => '2']);
        }
    }

    // ------------------------------------------------------------------
    // PAP list
    // ------------------------------------------------------------------

    /**
     * A per_page outside 5/10/50 falls back to 10.
     */
    public function test_pap_list_rows_per_page_is_five_ten_or_fifty(): void
    {
        $this->makePaps(12);
        $total = 14; // 12 + the two fixture PAPs

        $five = $this->actingAs($this->admin)->get(route('paps.index', ['per_page' => 5]))->assertOk()->getContent();
        $this->assertStringContainsString('Showing 1–5 of '.$total.' PAPs', $five);
        $this->assertStringContainsString('<option value="5" selected>5</option>', $five);
        $this->assertStringContainsString('<nav class="pager" aria-label="Pagination">', $five);

        $fifty = $this->actingAs($this->admin)->get(route('paps.index', ['per_page' => 50]))->assertOk()->getContent();
        $this->assertStringContainsString('Showing 1–'.$total.' of '.$total.' PAPs', $fifty);

        $bad = $this->actingAs($this->admin)->get(route('paps.index', ['per_page' => 1000]))->assertOk()->getContent();
        $this->assertStringContainsString('Showing 1–10 of '.$total.' PAPs', $bad);

        // The old module pager is gone.
        $this->assertStringNotContainsString('pm-pagination', $five);
    }

    /**
     * The rows-per-page form carries the active filters but drops the page number.
     */
    public function test_pap_list_keeps_filters_and_rows_per_page(): void
    {
        $this->makePaps(8);

        $html = $this->actingAs($this->admin)
            ->get(route('paps.index', ['search' => 'Listed', 'fiscal_year_id' => $this->ids['fy'], 'per_page' => 5, 'page' => 2]))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Showing 6–8 of 8 PAPs', $html);

        preg_match('/<form method="GET" action="[^"]*" class="table-pagination__size" data-per-page-form>(.*?)<\/form>/s', $html, $m);
        $this->assertNotEmpty($m, 'rows-per-page form');
        $this->assertStringContainsString('<input type="hidden" name="search" value="Listed">', $m[1]);
        $this->assertStringContainsString('<input type="hidden" name="fiscal_year_id" value="'.$this->ids['fy'].'">', $m[1]);
        $this->assertStringNotContainsString('name="page"', $m[1]);

        // The filter bar keeps rows per page, and so does Reset.
        $this->assertStringContainsString('class="filter-bar x-filter-bar" role="search" aria-label="Filter PAPs"', $html);
        $this->assertStringContainsString('<label for="pap-search">Search</label>', $html);
        $this->assertStringContainsString('<input type="hidden" name="per_page" value="5">', $html);
        $this->assertStringContainsString('href="'.route('paps.index').'?per_page=5" class="btn btn--ghost"', $html);
    }

    public function test_pap_list_has_column_toggle_and_one_h1(): void
    {
        $html = $this->actingAs($this->admin)->get(route('paps.index'))->assertOk()->getContent();

        $this->assertStringContainsString('<table class="table" data-table-id="paps" data-col-toggle>', $html);
        $this->assertStringContainsString('<th scope="col" data-col="pap" data-col-required>PAP</th>', $html);
        $this->assertStringContainsString('data-col="focal" data-col-priority="low"', $html);
        $this->assertMatchesRegularExpression('/<div class="col-toggle" data-col-toggle-for="paps" hidden>/', $html);
        $this->assertSame(1, substr_count($html, '<h1'));
    }

    /**
     * "%" in the search is matched literally, not as a LIKE wildcard.
     */
    public function test_pap_search_is_escaped(): void
    {
        $this->makePap('PAP-E-001', 'Collect 50% more', $this->ids['rod']);
        $this->makePap('PAP-E-002', 'Collect 500 more', $this->ids['rod']);

        $this->actingAs($this->admin)->get(route('paps.index', ['search' => '50%']))
            ->assertOk()->assertSee('Collect 50% more')->assertDontSee('Collect 500 more');
    }

    // ------------------------------------------------------------------
    // Activity list
    // ------------------------------------------------------------------

    /**
     * Paging, the rows-per-page form and the filter bar keep search and quarter.
     */
    public function test_activity_list_rows_per_page_and_filters(): void
    {
        $this->makeActivities(12);

        $html = $this->actingAs($this->divisionHead)
            ->get(route('activities.index', ['search' => 'Barangay', 'quarter' => 2, 'per_page' => 5]))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Showing 1–5 of 12 activities', $html);
        $this->assertStringContainsString('<option value="5" selected>5</option>', $html);
        $this->assertStringNotContainsString('act-pagination', $html);

        preg_match('/<form method="GET" action="[^"]*" class="table-pagination__size" data-per-page-form>(.*?)<\/form>/s', $html, $m);
        $this->assertNotEmpty($m, 'rows-per-page form');
        $this->assertStringContainsString('<input type="hidden" name="search" value="Barangay">', $m[1]);
        $this->assertStringContainsString('<input type="hidden" name="quarter" value="2">', $m[1]);

        $this->assertStringContainsString('aria-label="Filter activities"', $html);
        $this->assertStringContainsString('<input type="hidden" name="per_page" value="5">', $html);

        // Default is 10 rows.
        $default = $this->actingAs($this->divisionHead)->get(route('activities.index', ['search' => 'Barangay']))->getContent();
        $this->assertStringContainsString('Showing 1–10 of 12 activities', $default);
    }

    public function test_activity_list_has_column_toggle_and_searchable_pap_filter(): void
    {
        $html = $this->actingAs($this->divisionHead)->get(route('activities.index'))->assertOk()->getContent();

        $this->assertStringContainsString('<table class="table act-table" data-table-id="activities" data-col-toggle>', $html);
        $this->assertStringContainsString('<th scope="col" data-col="activity" data-col-required>Activity</th>', $html);
        $this->assertStringContainsString('data-col="actions" data-col-label="Actions" data-col-required', $html);
        $this->assertMatchesRegularExpression('/<div class="col-toggle" data-col-toggle-for="activities" hidden>/', $html);
        $this->assertStringContainsString('<select id="activity-pap" name="pap" data-searchable>', $html);
        $this->assertSame(1, substr_count($html, '<h1'));
    }

    // ------------------------------------------------------------------
    // Detail pages
    // ------------------------------------------------------------------

    public function test_pap_page_pages_its_sub_tables_and_has_one_h1_and_breadcrumbs(): void
    {
        $html = $this->actingAs($this->divisionHead)->get(route('paps.show', $this->papRod))->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, '<h1'));
        $this->assertStringContainsString('aria-label="Breadcrumb"', $html);
        $this->assertStringContainsString('<span aria-current="page">PAP-T-001</span>', $html);
        $this->assertStringContainsString('data-client-page="10" data-client-page-label="activities"', $html);
        $this->assertStringContainsString('data-client-page="10" data-client-page-label="tasks"', $html);
        // Sections are tabs (x-tabs): the tab panel owns the h2, its cards h3.
        $this->assertStringContainsString('<h2 class="x-tabs__panel-title" id="tab-budget-title">Budget</h2>', $html);
        $this->assertStringContainsString('<h3 id="pm-budget-title">Budget</h3>', $html);
        // Sub-tables page on the client; no column toggle there.
        $this->assertStringNotContainsString('data-col-toggle', $html);
    }

    public function test_activity_page_pages_its_tasks_and_has_one_h1_and_breadcrumbs(): void
    {
        $activity = PapActivity::where('title', 'Tax Caravan Cotabato')->firstOrFail();

        $html = $this->actingAs($this->divisionHead)->get(route('activities.show', $activity))->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, '<h1'));
        $this->assertStringContainsString('aria-label="Breadcrumb"', $html);
        $this->assertStringContainsString('<span aria-current="page">Tax Caravan Cotabato</span>', $html);
        $this->assertStringContainsString('<table class="table" data-client-page="10" data-client-page-label="tasks">', $html);
        // Sections are tabs (x-tabs): the tab panel owns the h2, its panels h3.
        $this->assertStringContainsString('<h2 class="x-tabs__panel-title"', $html);
        $this->assertStringContainsString('<h3 class="panel__title"', $html);
    }

    // ------------------------------------------------------------------
    // Confirmation dialogs
    // ------------------------------------------------------------------

    /**
     * A budget line or entry with dependants shows why it cannot be deleted instead of a delete form.
     */
    public function test_budget_deletes_ask_in_a_confirmation_dialog(): void
    {
        $line = BudgetAllocation::where('pap_id', $this->papRod->id)->firstOrFail();
        $free = BudgetAllocation::create([
            'pap_id' => $this->papRod->id,
            'fiscal_year_id' => $this->ids['fy'],
            'fund_source_id' => $this->ids['fund'],
            'expense_class' => 'MOOE',
            'particulars' => 'Supplies',
            'allocated_amount' => 50000,
        ]);
        $disbursement = BudgetTransaction::where('reference_no', 'DV-T-0001')->firstOrFail();
        $obligation = BudgetTransaction::where('reference_no', 'ORS-T-0001')->firstOrFail();

        $html = $this->actingAs($this->divisionHead)->get(route('paps.show', $this->papRod))->assertOk()->getContent();

        // A line without entries: Delete opens the dialog, then sends the hidden delete form.
        $this->assertMatchesRegularExpression(
            '/<button type="submit" form="line-delete-form-'.$free->id.'" class="btn btn--danger"\s+data-confirm\s+data-confirm-tone="danger"\s+data-confirm-title="Delete [^"]*Supplies\?"/',
            $html
        );
        $this->assertStringContainsString('action="'.route('paps.budget-allocations.destroy', [$this->papRod, $free]).'" id="line-delete-form-'.$free->id.'" hidden>', $html);

        // A line with entries cannot be deleted: the reason is shown instead, no delete form.
        $this->assertStringContainsString('id="line-delete-'.$line->id.'"', $html);
        $this->assertStringNotContainsString('id="line-delete-form-'.$line->id.'"', $html);
        $this->assertStringNotContainsString('form="line-delete-form-'.$line->id.'"', $html);

        // A deletable entry asks first; a blocked obligation explains why.
        $this->assertStringContainsString('form="entry-delete-form-'.$disbursement->id.'"', $html);
        $this->assertStringContainsString('data-confirm-title="Delete Disbursement DV-T-0001?"', $html);
        $this->assertStringNotContainsString('id="entry-delete-form-'.$obligation->id.'"', $html);
        $this->assertStringContainsString("This obligation can't be deleted", $html);

        // No in-page "press the red button" step left.
        $this->assertStringNotContainsString('btn--danger-solid', $html);
    }

    public function test_pap_and_activity_delete_use_the_dialog_with_plain_text(): void
    {
        $pap = $this->makePap('PAP-D-001', 'Empty program', $this->ids['rod']);

        $html = $this->actingAs($this->admin)->get(route('paps.show', $pap))->assertOk()->getContent();
        $this->assertStringContainsString('data-confirm-title="Delete PAP-D-001?"', $html);
        $this->assertStringContainsString('action="'.route('paps.destroy', $pap).'"', $html);
        $this->assertStringNotContainsString('Press again', $html);

        $activity = PapActivity::create(['pap_id' => $this->papRod->id, 'title' => 'Orientation', 'status' => 'Planned']);
        $html = $this->actingAs($this->divisionHead)->get(route('activities.show', $activity))->assertOk()->getContent();
        $this->assertStringContainsString('data-confirm-title="Delete Orientation?"', $html);
        $this->assertStringContainsString('report for PAP-T-001. An administrator can restore it', $html);
        $this->assertStringNotContainsString('Press again', $html);
    }

    // ------------------------------------------------------------------
    // Searchable dropdowns on the forms
    // ------------------------------------------------------------------

    public function test_pap_and_activity_forms_use_searchable_dropdowns(): void
    {
        $edit = $this->actingAs($this->divisionHead)->get(route('paps.edit', $this->papRod))->assertOk()->getContent();
        foreach (['division_id', 'fund_source_id', 'focal_user_id'] as $field) {
            $this->assertMatchesRegularExpression('/<select id="edit-'.$field.'" name="'.$field.'" data-searchable/', $edit, $field);
        }
        $this->assertMatchesRegularExpression('/id="edit-program_id"[^>]*data-searchable data-pap-program/', $edit);
        $this->assertMatchesRegularExpression('/id="edit-output_category_id"[^>]*data-searchable data-pap-output/', $edit);
        // PAP code: set by BROMS; only administrators can change it (PapCodeTest).
        $this->assertStringNotContainsString('name="pap_code"', $edit);
        $this->assertStringContainsString('<span class="pm-mono">PAP-T-001</span>', $edit);
        $this->assertSame(1, substr_count($edit, '<h1'));

        $create = $this->actingAs($this->divisionHead)->get(route('activities.create'))->assertOk()->getContent();
        $this->assertStringContainsString('<select name="pap_id" id="activity-pap_id" required data-searchable', $create);
        $this->assertStringContainsString('<select name="focal_user_id" id="activity-focal_user_id" data-searchable', $create);
        $this->assertSame(1, substr_count($create, '<h1'));

        $activity = PapActivity::where('title', 'Tax Caravan Cotabato')->firstOrFail();
        $editActivity = $this->actingAs($this->divisionHead)->get(route('activities.edit', $activity))->assertOk()->getContent();
        $this->assertStringContainsString('data-searchable', $editActivity);
        $this->assertSame(1, substr_count($editActivity, '<h1'));
    }

    /**
     * Checks public/js/select.js source and the inline modal script, not runtime behaviour.
     */
    public function test_searchable_dropdowns_pass_errors_and_focus_to_the_typing_box(): void
    {
        // The typing box people use carries the select's error state and
        // error / help text, and focusing the hidden select moves there.
        $select = file_get_contents(public_path('js/select.js'));
        $this->assertStringContainsString("['aria-invalid', 'aria-describedby'].forEach", $select);
        $this->assertStringContainsString("attributeFilter: ['disabled', 'aria-invalid', 'aria-describedby']", $select);
        $this->assertStringContainsString("select.addEventListener('focus'", $select);

        // Dialogs (x-modal) focus an enhanced dropdown's typing box.
        $html = $this->actingAs($this->divisionHead)->get(route('paps.index'))->assertOk()->getContent();
        $this->assertStringContainsString('field.tomselect.focus();', $html);

        // Budget sub-headings follow the Budget h2 without skipping a level.
        $show = $this->actingAs($this->divisionHead)->get(route('paps.show', $this->papRod))->assertOk()->getContent();
        $this->assertStringContainsString('<h3 class="pm-subhead">Obligations and disbursements</h3>', $show);
        $this->assertStringNotContainsString('<h4 class="pm-subhead">', $show);
    }
}
