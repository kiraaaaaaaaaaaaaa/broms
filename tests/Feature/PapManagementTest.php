<?php

namespace Tests\Feature;

use App\Models\BudgetAllocation;
use App\Models\Pap;
use App\Models\PapActivity;
use Illuminate\Support\Facades\DB;

/**
 * PAP management: division/sector scoping of the list, page, edit and delete,
 * the delete guards (tasks block it; empty activities are soft-deleted with
 * it), moving a PAP's budget lines with its fiscal year, budget line and
 * entry balance checks, and DemoBudgetSeeder idempotency.
 *
 * Fixtures: ReportTestCase (PAP-T-001 in ROD with two tasks and a budget
 * line, PAP-T-002 in LD).
 */
class PapManagementTest extends ReportTestCase
{
    /**
     * Valid paps.update input that keeps $pap's current values; $overrides
     * replaces or adds fields.
     */
    private function payload(Pap $pap, array $overrides = []): array
    {
        return array_merge([
            'fiscal_year_id' => $pap->fiscal_year_id,
            'division_id' => $pap->division_id,
            'fund_source_id' => $pap->fund_source_id,
            'program_id' => $pap->program_id,
            'output_category_id' => $pap->output_category_id,
            'focal_user_id' => $pap->focal_user_id,
            'pap_code' => $pap->pap_code,
            'name' => $pap->name,
            'status_id' => $pap->status_id,
            'start_date' => '2026-01-15',
            'end_date' => '2026-12-31',
        ], $overrides);
    }

    public function test_index_is_scoped_to_the_division(): void
    {
        $this->actingAs($this->divisionHead)
            ->get(route('paps.index'))
            ->assertOk()
            ->assertSee('PAP-T-001')
            ->assertDontSee('PAP-T-002');
    }

    public function test_show_has_physical_and_financial_progress_and_is_scoped(): void
    {
        $this->actingAs($this->divisionHead)
            ->get(route('paps.show', $this->papRod))
            ->assertOk()
            ->assertSee('₱1,000,000.00')
            ->assertSee('₱400,000.00')
            ->assertSee('ORS-T-0001')
            ->assertSee('Allotment obligated')
            ->assertSee('Activities completed');

        $this->actingAs($this->divisionHead)
            ->get(route('paps.show', $this->papLd))
            ->assertForbidden();

        // Staff see PAPs they hold tasks in, not others.
        $this->actingAs($this->staff)->get(route('paps.show', $this->papRod))->assertOk();
        $this->actingAs($this->staff)->get(route('paps.show', $this->papLd))->assertForbidden();
    }

    public function test_division_head_can_update_own_division_pap(): void
    {
        $this->actingAs($this->divisionHead)
            ->get(route('paps.edit', $this->papRod))
            ->assertOk();

        $this->actingAs($this->divisionHead)
            ->put(route('paps.update', $this->papRod), $this->payload($this->papRod, ['name' => 'Business Tax Mapping, Phase 2']))
            ->assertRedirect(route('paps.show', $this->papRod));

        $this->assertSame('Business Tax Mapping, Phase 2', $this->papRod->fresh()->name);
        $this->assertSame($this->divisionHead->id, $this->papRod->fresh()->updated_by);
    }

    public function test_division_head_cannot_update_another_division_pap_or_move_it_out(): void
    {
        $this->actingAs($this->divisionHead)
            ->put(route('paps.update', $this->papLd), $this->payload($this->papLd, ['name' => 'Hijacked']))
            ->assertForbidden();

        $this->assertSame('Revenue Code IRR Review', $this->papLd->fresh()->name);

        $this->actingAs($this->divisionHead)
            ->put(route('paps.update', $this->papRod), $this->payload($this->papRod, ['division_id' => $this->ids['ld']]))
            ->assertSessionHasErrors('division_id');
    }

    public function test_staff_and_supervisor_cannot_edit(): void
    {
        $this->actingAs($this->staff)->get(route('paps.edit', $this->papRod))->assertForbidden();
        $this->actingAs($this->supervisor)
            ->put(route('paps.update', $this->papRod), $this->payload($this->papRod))
            ->assertForbidden();
    }

    /**
     * Division Heads lack paps.delete; a Sector Head may delete only inside the sector.
     */
    public function test_delete_requires_permission_and_scope(): void
    {
        $empty = $this->makePap('PAP-T-003', 'Empty PAP', $this->ids['rod']);

        // Division Heads do not hold paps.delete.
        $this->actingAs($this->divisionHead)->delete(route('paps.destroy', $empty))->assertForbidden();

        // A Sector Head cannot delete outside the sector.
        $this->actingAs($this->sectorHead)->delete(route('paps.destroy', $this->papLd))->assertForbidden();

        $this->actingAs($this->sectorHead)
            ->delete(route('paps.destroy', $empty))
            ->assertRedirect(route('paps.index'));

        $this->assertSoftDeleted('paps', ['id' => $empty->id]);
    }

    public function test_delete_also_soft_deletes_activities_without_tasks(): void
    {
        $empty = $this->makePap('PAP-T-004', 'PAP with a planned activity', $this->ids['rod']);
        $activity = PapActivity::create([
            'pap_id' => $empty->id,
            'title' => 'Planning workshop',
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-02',
            'status' => 'Planned',
        ]);

        $this->actingAs($this->sectorHead)
            ->delete(route('paps.destroy', $empty))
            ->assertRedirect(route('paps.index'));

        $this->assertSoftDeleted('paps', ['id' => $empty->id]);
        $this->assertSoftDeleted('pap_activities', ['id' => $activity->id]);
    }

    public function test_moving_a_pap_to_another_fiscal_year_moves_its_budget_lines(): void
    {
        $fy2027 = DB::table('fiscal_years')->insertGetId([
            'year' => 2027, 'start_date' => '2027-01-01', 'end_date' => '2027-12-31', 'status' => 'Draft',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($this->divisionHead)
            ->put(route('paps.update', $this->papRod), $this->payload($this->papRod, [
                'fiscal_year_id' => $fy2027,
                'start_date' => '2027-01-15',
                'end_date' => '2027-12-31',
            ]))
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('paps.show', $this->papRod));

        $this->assertSame($fy2027, (int) $this->papRod->fresh()->fiscal_year_id);
        $this->assertSame(
            [$fy2027],
            BudgetAllocation::where('pap_id', $this->papRod->id)->pluck('fiscal_year_id')->map(fn ($id) => (int) $id)->unique()->values()->all()
        );
    }

    public function test_delete_is_blocked_when_the_pap_has_tasks(): void
    {
        $this->actingAs($this->sectorHead)
            ->delete(route('paps.destroy', $this->papRod))
            ->assertRedirect(route('paps.show', $this->papRod))
            ->assertSessionHas('error', fn ($message) => str_contains($message, 'cannot be deleted') && str_contains($message, '2 tasks'));

        $this->assertNotSoftDeleted('paps', ['id' => $this->papRod->id]);
    }

    /**
     * Adds a budget line, then checks obligation/disbursement limits and that a line must belong to the PAP.
     */
    public function test_budget_line_and_entries_with_balance_checks(): void
    {
        $this->actingAs($this->divisionHead)
            ->post(route('paps.budget-allocations.store', $this->papRod), [
                'fund_source_id' => $this->ids['fund'],
                'expense_class' => 'CO',
                'object_code' => '1-06-05-030',
                'particulars' => 'Field tablets',
                'allocated_amount' => '250000.00',
            ])
            ->assertRedirect();

        $line = BudgetAllocation::where('particulars', 'Field tablets')->firstOrFail();
        $this->assertSame('250000.00', (string) $line->allocated_amount);

        // Obligation over the unobligated balance is refused.
        $this->actingAs($this->divisionHead)
            ->post(route('paps.budget-transactions.store', $this->papRod), [
                'budget_allocation_id' => $line->id,
                'type' => 'Obligation',
                'transaction_date' => now()->toDateString(),
                'reference_no' => 'ORS-T-0100',
                'amount' => '250000.01',
            ])
            ->assertSessionHasErrorsIn('transaction', 'amount');

        // Disbursement before any obligation is refused.
        $this->actingAs($this->divisionHead)
            ->post(route('paps.budget-transactions.store', $this->papRod), [
                'budget_allocation_id' => $line->id,
                'type' => 'Disbursement',
                'transaction_date' => now()->toDateString(),
                'reference_no' => 'DV-T-0100',
                'amount' => '10.00',
            ])
            ->assertSessionHasErrorsIn('transaction', 'amount');

        $this->actingAs($this->divisionHead)
            ->post(route('paps.budget-transactions.store', $this->papRod), [
                'budget_allocation_id' => $line->id,
                'type' => 'Obligation',
                'transaction_date' => now()->toDateString(),
                'reference_no' => 'ORS-T-0101',
                'amount' => '240000.00',
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame('240000.00', (string) $line->fresh()->obligated_amount);

        // A line of another PAP cannot be used.
        $ldLine = BudgetAllocation::where('pap_id', $this->papLd->id)->firstOrFail();
        $this->actingAs($this->divisionHead)
            ->post(route('paps.budget-transactions.store', $this->papRod), [
                'budget_allocation_id' => $ldLine->id,
                'type' => 'Obligation',
                'transaction_date' => now()->toDateString(),
                'reference_no' => 'ORS-T-0102',
                'amount' => '1.00',
            ])
            ->assertSessionHasErrorsIn('transaction', 'budget_allocation_id');
    }

    /**
     * Neither another division's head nor staff may add a budget line.
     */
    public function test_budget_entry_outside_scope_is_forbidden(): void
    {
        $this->actingAs($this->divisionHead)
            ->post(route('paps.budget-allocations.store', $this->papLd), [
                'fund_source_id' => $this->ids['fund'],
                'particulars' => 'Should not save',
                'allocated_amount' => '1000.00',
            ])
            ->assertForbidden();

        $this->actingAs($this->staff)
            ->post(route('paps.budget-allocations.store', $this->papRod), [
                'fund_source_id' => $this->ids['fund'],
                'particulars' => 'Should not save',
                'allocated_amount' => '1000.00',
            ])
            ->assertForbidden();

        $this->assertDatabaseMissing('budget_allocations', ['particulars' => 'Should not save']);
    }

    /**
     * DemoBudgetSeeder targets PAP-2026-001; running it twice adds nothing new.
     */
    public function test_demo_budget_seeder_is_idempotent(): void
    {
        $this->makePap('PAP-2026-001', 'Regional Tax IEC', $this->ids['rod']);

        $this->seed(\Database\Seeders\DemoBudgetSeeder::class);
        $lines = BudgetAllocation::count();
        $entries = \App\Models\BudgetTransaction::count();

        $this->seed(\Database\Seeders\DemoBudgetSeeder::class);

        $this->assertSame($lines, BudgetAllocation::count());
        $this->assertSame($entries, \App\Models\BudgetTransaction::count());

        $line = BudgetAllocation::where('object_code', '5-02-03-990')->firstOrFail();
        $this->assertSame('186400.00', (string) $line->obligated_amount);
        $this->assertSame('186400.00', (string) $line->expended_amount);
    }
}
