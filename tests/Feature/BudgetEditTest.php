<?php

namespace Tests\Feature;

use App\Models\BudgetAllocation;
use App\Models\BudgetAuditLog;
use App\Models\BudgetTransaction;

/**
 * Edit / delete of budget lines and ledger entries on the PAP page.
 *
 * Fixture (ReportTestCase): PAP-T-001 (ROD) has one MOOE line with a
 * ₱1,000,000 allotment, obligation ORS-T-0001 ₱400,000 and disbursement
 * DV-T-0001 ₱100,000.
 */
class BudgetEditTest extends ReportTestCase
{
    private BudgetAllocation $line;
    private BudgetTransaction $obligation;
    private BudgetTransaction $disbursement;

    /**
     * Loads the fixture budget line of PAP-T-001 and its two ledger entries.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->line = BudgetAllocation::where('pap_id', $this->papRod->id)->firstOrFail();
        $this->obligation = BudgetTransaction::where('reference_no', 'ORS-T-0001')->firstOrFail();
        $this->disbursement = BudgetTransaction::where('reference_no', 'DV-T-0001')->firstOrFail();
    }

    /**
     * Update body for the fixture line with its current values, so a save
     * without $overrides changes nothing.
     */
    private function linePayload(array $overrides = []): array
    {
        return array_merge([
            'fund_source_id' => $this->ids['fund'],
            'expense_class' => 'MOOE',
            'object_code' => '5-02-02-010',
            'particulars' => 'Training expenses',
            'allocated_amount' => '1000000.00',
            'remarks' => null,
        ], $overrides);
    }

    /**
     * Update body for a ledger entry built from its current values;
     * $overrides replace individual fields.
     */
    private function entryPayload(BudgetTransaction $entry, array $overrides = []): array
    {
        return array_merge([
            'transaction_date' => $entry->transaction_date->toDateString(),
            'reference_no' => $entry->reference_no,
            'amount' => (string) $entry->amount,
            'particulars' => $entry->particulars,
        ], $overrides);
    }

    // ------------------------------------------------------------------
    // Authorization
    // ------------------------------------------------------------------

    public function test_only_managers_of_the_pap_can_edit_or_delete(): void
    {
        $routes = [
            ['put', route('paps.budget-allocations.update', [$this->papRod, $this->line]), $this->linePayload(['particulars' => 'Hijacked'])],
            ['delete', route('paps.budget-allocations.destroy', [$this->papRod, $this->line]), []],
            ['put', route('paps.budget-transactions.update', [$this->papRod, $this->obligation]), $this->entryPayload($this->obligation, ['amount' => '1.00'])],
            ['delete', route('paps.budget-transactions.destroy', [$this->papRod, $this->disbursement]), []],
        ];

        // Another division's head: has paps.update, outside scope.
        // Supervisor and Staff: no paps.update at all.
        foreach ([$this->otherDivisionHead, $this->supervisor, $this->staff] as $user) {
            foreach ($routes as [$method, $url, $data]) {
                $this->actingAs($user)->{$method}($url, $data)->assertForbidden();
            }
        }

        $this->assertSame('Training expenses', $this->line->fresh()->particulars);
        $this->assertSame('400000.00', $this->obligation->fresh()->amount);
        $this->assertNotNull($this->disbursement->fresh());
        $this->assertSame(0, BudgetAuditLog::count());
    }

    // Route-model binding is scoped to the PAP: a mismatched PAP/record pair is a 404, even for admins.
    public function test_a_line_or_entry_of_another_pap_is_not_found_through_this_pap(): void
    {
        $legalLine = BudgetAllocation::where('pap_id', $this->papLd->id)->firstOrFail();

        $this->actingAs($this->admin)
            ->put(route('paps.budget-allocations.update', [$this->papRod, $legalLine]), $this->linePayload())
            ->assertNotFound();

        $this->actingAs($this->admin)
            ->delete(route('paps.budget-transactions.destroy', [$this->papLd, $this->obligation]))
            ->assertNotFound();
    }

    public function test_pap_page_shows_edit_controls_only_to_managers(): void
    {
        $this->actingAs($this->divisionHead)
            ->get(route('paps.show', $this->papRod))
            ->assertOk()
            ->assertSee('Edit budget line: MOOE · 5-02-02-010 · Training expenses', false)
            ->assertSee('Delete ' . 'Disbursement DV-T-0001')
            ->assertSee(route('paps.budget-transactions.update', [$this->papRod, $this->obligation]));

        $this->actingAs($this->staff)
            ->get(route('paps.show', $this->papRod))
            ->assertOk()
            ->assertDontSee('Edit budget line')
            ->assertDontSee(route('paps.budget-allocations.update', [$this->papRod, $this->line]));
    }

    // ------------------------------------------------------------------
    // Budget lines
    // ------------------------------------------------------------------

    public function test_division_head_edits_a_line_and_the_change_is_audited(): void
    {
        $this->actingAs($this->divisionHead)
            ->put(route('paps.budget-allocations.update', [$this->papRod, $this->line]), $this->linePayload([
                'particulars' => 'Training and seminar expenses',
                'allocated_amount' => '1200000',
            ]))
            ->assertRedirect(route('paps.show', $this->papRod) . '#budget')
            ->assertSessionHas('budget_success', fn ($message) => str_contains($message, 'Budget line updated'))
            ->assertSessionMissing('success')
            ->assertSessionHasNoErrors();

        $line = $this->line->fresh();
        $this->assertSame('1200000.00', $line->allocated_amount);
        $this->assertSame('Training and seminar expenses', $line->particulars);
        $this->assertSame($this->divisionHead->id, $line->updated_by);

        $log = BudgetAuditLog::sole();
        $this->assertSame(BudgetAuditLog::UPDATED, $log->action);
        $this->assertSame(BudgetAuditLog::TYPE_ALLOCATION, $log->record_type);
        $this->assertSame($this->line->id, $log->record_id);
        $this->assertSame($this->papRod->id, $log->pap_id);
        $this->assertSame($this->divisionHead->id, $log->user_id);
        $this->assertSame(['old' => '1000000.00', 'new' => '1200000.00'], $log->changes['allocated_amount']);
        $this->assertSame(['old' => 'Training expenses', 'new' => 'Training and seminar expenses'], $log->changes['particulars']);
        $this->assertArrayNotHasKey('object_code', $log->changes, 'Unchanged fields are not logged.');

        // The log is shown on the PAP page.
        $this->actingAs($this->divisionHead)
            ->get(route('paps.show', $this->papRod))
            ->assertSee('Budget change log')
            ->assertSee('₱1,200,000.00');
    }

    public function test_saving_an_unchanged_line_writes_no_audit_row(): void
    {
        $this->actingAs($this->divisionHead)
            ->put(route('paps.budget-allocations.update', [$this->papRod, $this->line]), $this->linePayload())
            ->assertSessionHasNoErrors();

        $this->assertSame(0, BudgetAuditLog::count());
    }

    public function test_allotment_must_be_positive_and_cover_obligations(): void
    {
        // Each line's edit form reports errors in its own named error bag.
        $bag = 'line' . $this->line->id;

        $this->actingAs($this->divisionHead)
            ->put(route('paps.budget-allocations.update', [$this->papRod, $this->line]), $this->linePayload(['allocated_amount' => '0']))
            ->assertSessionHasErrors('allocated_amount', null, $bag);

        $this->actingAs($this->divisionHead)
            ->put(route('paps.budget-allocations.update', [$this->papRod, $this->line]), $this->linePayload(['allocated_amount' => '-5']))
            ->assertSessionHasErrors('allocated_amount', null, $bag);

        // ₱400,000 is already obligated on the line.
        $this->actingAs($this->divisionHead)
            ->put(route('paps.budget-allocations.update', [$this->papRod, $this->line]), $this->linePayload(['allocated_amount' => '399999.99']))
            ->assertSessionHasErrors('allocated_amount', null, $bag);

        $this->assertSame('1000000.00', $this->line->fresh()->allocated_amount);
        $this->assertSame(0, BudgetAuditLog::count());

        // Exactly the obligated amount is fine.
        $this->actingAs($this->divisionHead)
            ->put(route('paps.budget-allocations.update', [$this->papRod, $this->line]), $this->linePayload(['allocated_amount' => '400000']))
            ->assertSessionHasNoErrors();

        $this->assertSame('400000.00', $this->line->fresh()->allocated_amount);
    }

    public function test_deleting_a_line_with_ledger_entries_is_blocked(): void
    {
        $this->actingAs($this->sectorHead)
            ->delete(route('paps.budget-allocations.destroy', [$this->papRod, $this->line]))
            ->assertRedirect(route('paps.show', $this->papRod) . '#budget')
            ->assertSessionHas('budget_error', fn ($message) => str_contains($message, '2 obligation/disbursement entries'))
            ->assertSessionMissing('error');

        $this->assertNotNull($this->line->fresh());
        $this->assertSame(2, $this->line->transactions()->count());
        $this->assertSame(0, BudgetAuditLog::count());
    }

    public function test_deleting_an_empty_line_is_audited_and_the_log_outlives_it(): void
    {
        $empty = BudgetAllocation::create([
            'pap_id' => $this->papRod->id,
            'fiscal_year_id' => $this->ids['fy'],
            'fund_source_id' => $this->ids['fund'],
            'expense_class' => 'CO',
            'particulars' => 'ICT equipment',
            'allocated_amount' => 350000,
        ]);

        $this->actingAs($this->divisionHead)
            ->delete(route('paps.budget-allocations.destroy', [$this->papRod, $empty]))
            ->assertRedirect(route('paps.show', $this->papRod) . '#budget')
            ->assertSessionHas('budget_success');

        $this->assertNull(BudgetAllocation::find($empty->id));

        $log = BudgetAuditLog::sole();
        $this->assertSame(BudgetAuditLog::DELETED, $log->action);
        $this->assertSame($empty->id, $log->record_id);
        $this->assertSame('CO · ICT equipment', $log->label);
        $this->assertSame(['old' => '350000.00', 'new' => null], $log->changes['allocated_amount']);
        $this->assertSame(['old' => 'GAAB', 'new' => null], $log->changes['fund_source_id'], 'Fund source is logged by code, not id.');
    }

    public function test_adding_a_line_and_an_entry_is_audited(): void
    {
        $this->actingAs($this->divisionHead)
            ->post(route('paps.budget-allocations.store', $this->papRod), [
                'fund_source_id' => $this->ids['fund'],
                'expense_class' => 'MOOE',
                'particulars' => 'Travelling expenses',
                'allocated_amount' => '80000',
            ])
            ->assertSessionHasNoErrors();

        $line = BudgetAllocation::where('particulars', 'Travelling expenses')->sole();

        $this->actingAs($this->divisionHead)
            ->post(route('paps.budget-transactions.store', $this->papRod), [
                'budget_allocation_id' => $line->id,
                'type' => 'Obligation',
                'transaction_date' => now('Asia/Manila')->toDateString(),
                'reference_no' => 'ORS-2026-11-0456',
                'amount' => '25000',
            ])
            ->assertSessionHasNoErrors();

        $logs = BudgetAuditLog::orderBy('id')->get();
        $this->assertSame([BudgetAuditLog::CREATED, BudgetAuditLog::CREATED], $logs->pluck('action')->all());
        $this->assertSame([BudgetAuditLog::TYPE_ALLOCATION, BudgetAuditLog::TYPE_TRANSACTION], $logs->pluck('record_type')->all());
        $this->assertSame('Obligation ORS-2026-11-0456', $logs[1]->label);
        $this->assertSame(['old' => null, 'new' => '25000.00'], $logs[1]->changes['amount']);
    }

    // ------------------------------------------------------------------
    // Ledger entries
    // ------------------------------------------------------------------

    public function test_editing_an_obligation_updates_totals_and_is_audited(): void
    {
        $this->actingAs($this->divisionHead)
            ->put(route('paps.budget-transactions.update', [$this->papRod, $this->obligation]), $this->entryPayload($this->obligation, [
                'amount' => '450000',
                'reference_no' => 'ORS-T-0001-A',
            ]))
            ->assertRedirect(route('paps.show', $this->papRod) . '#budget')
            ->assertSessionHas('budget_success', fn ($message) => str_contains($message, 'ORS-T-0001-A updated'))
            ->assertSessionHasNoErrors();

        $this->assertSame('450000.00', $this->obligation->fresh()->amount);
        $this->assertSame('450000.00', $this->line->fresh()->obligated_amount, 'Running total follows the ledger.');

        $log = BudgetAuditLog::sole();
        $this->assertSame(BudgetAuditLog::TYPE_TRANSACTION, $log->record_type);
        $this->assertSame(['old' => '400000.00', 'new' => '450000.00'], $log->changes['amount']);
        $this->assertSame(['old' => 'ORS-T-0001', 'new' => 'ORS-T-0001-A'], $log->changes['reference_no']);
        $this->assertArrayNotHasKey('transaction_date', $log->changes);
    }

    public function test_obligation_edit_cannot_exceed_allotment_or_drop_below_disbursements(): void
    {
        // Each entry's edit form reports errors in its own named error bag.
        $bag = 'entry' . $this->obligation->id;

        // Allotment ₱1,000,000.
        $this->actingAs($this->divisionHead)
            ->put(route('paps.budget-transactions.update', [$this->papRod, $this->obligation]), $this->entryPayload($this->obligation, ['amount' => '1000000.01']))
            ->assertSessionHasErrors('amount', null, $bag);

        // ₱100,000 already disbursed.
        $this->actingAs($this->divisionHead)
            ->put(route('paps.budget-transactions.update', [$this->papRod, $this->obligation]), $this->entryPayload($this->obligation, ['amount' => '99999.99']))
            ->assertSessionHasErrors('amount', null, $bag);

        $this->actingAs($this->divisionHead)
            ->put(route('paps.budget-transactions.update', [$this->papRod, $this->obligation]), $this->entryPayload($this->obligation, ['amount' => '0']))
            ->assertSessionHasErrors('amount', null, $bag);

        // Future-dated entries are refused.
        $this->actingAs($this->divisionHead)
            ->put(route('paps.budget-transactions.update', [$this->papRod, $this->obligation]), $this->entryPayload($this->obligation, ['transaction_date' => now('Asia/Manila')->addDays(2)->toDateString()]))
            ->assertSessionHasErrors('transaction_date', null, $bag);

        $this->assertSame('400000.00', $this->obligation->fresh()->amount);
        $this->assertSame(0, BudgetAuditLog::count());

        // Up to the full allotment is fine.
        $this->actingAs($this->divisionHead)
            ->put(route('paps.budget-transactions.update', [$this->papRod, $this->obligation]), $this->entryPayload($this->obligation, ['amount' => '1000000']))
            ->assertSessionHasNoErrors();
    }

    public function test_disbursement_cannot_exceed_obligations_on_the_line(): void
    {
        $bag = 'entry' . $this->disbursement->id;

        $this->actingAs($this->divisionHead)
            ->put(route('paps.budget-transactions.update', [$this->papRod, $this->disbursement]), $this->entryPayload($this->disbursement, ['amount' => '400000.01']))
            ->assertSessionHasErrors('amount', null, $bag);

        $this->assertSame('100000.00', $this->disbursement->fresh()->amount);

        $this->actingAs($this->divisionHead)
            ->put(route('paps.budget-transactions.update', [$this->papRod, $this->disbursement]), $this->entryPayload($this->disbursement, ['amount' => '400000']))
            ->assertSessionHasNoErrors();

        $this->assertSame('400000.00', $this->line->fresh()->expended_amount);
    }

    public function test_deleting_an_obligation_that_backs_a_disbursement_is_blocked(): void
    {
        $this->actingAs($this->divisionHead)
            ->delete(route('paps.budget-transactions.destroy', [$this->papRod, $this->obligation]))
            ->assertRedirect(route('paps.show', $this->papRod) . '#budget')
            ->assertSessionHas('budget_error', fn ($message) => str_contains($message, "can't be deleted"));

        $this->assertNotNull($this->obligation->fresh());
        $this->assertSame(0, BudgetAuditLog::count());

        // Disbursement first, then the obligation.
        $this->actingAs($this->divisionHead)
            ->delete(route('paps.budget-transactions.destroy', [$this->papRod, $this->disbursement]))
            ->assertSessionHas('budget_success');

        $this->actingAs($this->divisionHead)
            ->delete(route('paps.budget-transactions.destroy', [$this->papRod, $this->obligation]))
            ->assertSessionHas('budget_success');

        $line = $this->line->fresh();
        $this->assertSame('0.00', $line->obligated_amount);
        $this->assertSame('0.00', $line->expended_amount);

        $logs = BudgetAuditLog::orderBy('id')->get();
        $this->assertSame([BudgetAuditLog::DELETED, BudgetAuditLog::DELETED], $logs->pluck('action')->all());
        $this->assertSame(['Disbursement DV-T-0001', 'Obligation ORS-T-0001'], $logs->pluck('label')->all());
        $this->assertSame(['old' => '400000.00', 'new' => null], $logs[1]->changes['amount']);
        $this->assertSame($this->divisionHead->id, $logs[1]->user_id);

        // With its entries gone, the line itself can now be deleted.
        $this->actingAs($this->divisionHead)
            ->delete(route('paps.budget-allocations.destroy', [$this->papRod, $this->line]))
            ->assertSessionHas('budget_success');

        $this->assertNull(BudgetAllocation::find($this->line->id));
    }

    public function test_budget_notices_render_inside_the_budget_card_not_the_page_top(): void
    {
        // A refused delete (the line has ledger entries) flashes a budget_error notice.
        $this->actingAs($this->sectorHead)
            ->delete(route('paps.budget-allocations.destroy', [$this->papRod, $this->line]));

        $html = $this->actingAs($this->sectorHead)
            ->get(route('paps.show', $this->papRod))
            ->assertOk()
            ->getContent();

        // The notice starts with the line label; the row's own confirm panel says "This line can't…".
        // Blade escapes the apostrophe in the flashed "can't", hence &#039; in the needle.
        $notice = strpos($html, 'Training expenses can&#039;t be deleted: 2 obligation/disbursement entries');
        $card = strpos($html, 'id="budget"');

        $this->assertNotFalse($notice, 'The refused-delete reason is shown.');
        $this->assertGreaterThan($card, $notice, 'The notice sits inside the budget card, where #budget lands.');
        $this->assertSame(1, substr_count($html, 'Training expenses can&#039;t be deleted'), 'It is not repeated in the page-top flash.');
    }
}
