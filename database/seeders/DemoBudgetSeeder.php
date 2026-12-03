<?php

namespace Database\Seeders;

use App\Models\BudgetAllocation;
use App\Models\BudgetTransaction;
use App\Models\Pap;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Demo allotments, obligations and disbursements for the five PAPs that
 * DemoWorkSeeder creates (PAP-2026-001 .. 005).
 *
 * Idempotent: budget lines are matched on (pap_id, expense_class,
 * object_code) and entries on reference_no, so running it again updates
 * the same rows instead of adding new ones. PAPs that do not exist are
 * skipped.
 *
 * Demo data only: runs from SystemModeService::DEMO_SEEDERS ("Load demo
 * data", or `db:seed` when DatabaseSeeder::seedsDemoData() allows it),
 * after DemoWorkSeeder.
 */
class DemoBudgetSeeder extends Seeder
{
    /**
     * Write each PAP's budget lines and their ledger entries in one
     * transaction, recorded as created by the demo administrator, then
     * refresh each line's obligated / disbursed totals from its entries.
     */
    public function run(): void
    {
        $createdBy = DB::table('users')->where('email', 'admin@broms.test')->value('id');

        // [pap_code => [[class, object code, particulars, allotment, [[type, date, ref, amount, particulars], ...]], ...]]
        $budget = [
            'PAP-2026-001' => [
                ['MOOE', '5-02-02-010', 'Training and seminar expenses', 850000.00, [
                    ['Obligation', '2026-02-20', 'ORS-2026-02-0014', 312500.00, 'Tax Caravan Cotabato City: venue, meals and kits'],
                    ['Disbursement', '2026-03-18', 'DV-2026-03-0041', 298750.00, 'Payment to caterer and venue, Tax Caravan Cotabato City'],
                    ['Obligation', '2026-10-28', 'ORS-2026-10-0102', 296000.00, 'Tax Caravan Lanao del Sur: venue and meals'],
                ]],
                ['MOOE', '5-02-03-990', 'IEC materials printing', 420000.00, [
                    ['Obligation', '2026-03-02', 'ORS-2026-03-0021', 186400.00, 'Printing of flyers and tarpaulins'],
                    ['Disbursement', '2026-04-06', 'DV-2026-04-0058', 186400.00, 'Payment to printing supplier'],
                ]],
            ],
            'PAP-2026-002' => [
                ['MOOE', '5-02-01-010', 'Travelling expenses, local', 1250000.00, [
                    ['Obligation', '2026-06-05', 'ORS-2026-06-0047', 418000.00, 'Mapping pilot, Maguindanao del Norte: per diem and transport'],
                    ['Disbursement', '2026-07-24', 'DV-2026-07-0093', 402315.50, 'Liquidation of mapping pilot travel'],
                    ['Obligation', '2026-09-29', 'ORS-2026-09-0088', 512000.00, 'Mapping in Basilan: per diem and transport'],
                    ['Disbursement', '2026-10-15', 'DV-2026-10-0120', 256000.00, 'First tranche, Basilan mapping travel'],
                ]],
                ['CO', '1-06-05-030', 'Field tablets for mapping teams', 960000.00, [
                    ['Obligation', '2026-05-12', 'ORS-2026-05-0039', 912000.00, 'Purchase of 24 field tablets'],
                    ['Disbursement', '2026-06-22', 'DV-2026-06-0077', 912000.00, 'Payment to supplier, field tablets'],
                ]],
            ],
            'PAP-2026-003' => [
                ['MOOE', '5-02-99-990', 'Consultation and drafting of IRR', 640000.00, [
                    ['Obligation', '2026-10-20', 'ORS-2026-10-0097', 215800.00, 'Stakeholder consultation: venue and meals'],
                ]],
            ],
            'PAP-2026-004' => [
                ['MOOE', '5-02-02-010', 'Planning and review workshops', 1480000.00, [
                    ['Obligation', '2026-07-01', 'ORS-2026-07-0055', 365250.00, 'Mid-Year Performance Review'],
                    ['Disbursement', '2026-08-03', 'DV-2026-08-0101', 365250.00, 'Payment, Mid-Year Performance Review'],
                    ['Obligation', '2026-11-10', 'ORS-2026-11-0110', 742000.00, '2027 Strategic Planning Workshop, Davao City'],
                ]],
            ],
            'PAP-2026-005' => [
                ['MOOE', '5-02-02-010', 'Capability building trainings', 275000.00, []],
            ],
        ];

        DB::transaction(function () use ($budget, $createdBy) {
            foreach ($budget as $papCode => $lines) {
                $pap = Pap::where('pap_code', $papCode)->first();

                if (! $pap) {
                    continue;
                }

                foreach ($lines as [$class, $objectCode, $particulars, $allotment, $entries]) {
                    $line = BudgetAllocation::updateOrCreate(
                        ['pap_id' => $pap->id, 'expense_class' => $class, 'object_code' => $objectCode],
                        [
                            'fiscal_year_id' => $pap->fiscal_year_id,
                            'fund_source_id' => $pap->fund_source_id,
                            'particulars' => $particulars,
                            'allocated_amount' => $allotment,
                            'created_by' => $createdBy,
                            'updated_by' => $createdBy,
                        ]
                    );

                    foreach ($entries as [$type, $date, $reference, $amount, $note]) {
                        BudgetTransaction::updateOrCreate(
                            ['reference_no' => $reference],
                            [
                                'budget_allocation_id' => $line->id,
                                'pap_id' => $pap->id,
                                'type' => $type,
                                'transaction_date' => $date,
                                'amount' => $amount,
                                'particulars' => $note,
                                'created_by' => $createdBy,
                            ]
                        );
                    }

                    $line->recalculateTotals();
                }
            }
        });
    }
}
