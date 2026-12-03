<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Sample Bangsamoro Revenue Office structure and reference data:
 * offices (acting as sectors), divisions, sections, positions, the
 * 2026 fiscal year, fund sources, programs and output categories.
 *
 * Idempotent: rows are matched on their natural key.
 *
 * Demo data only: runs first in SystemModeService::DEMO_SEEDERS ("Load
 * demo data", or `db:seed` when DatabaseSeeder::seedsDemoData() allows it).
 */
class DemoOrgSeeder extends Seeder
{
    /**
     * The natural keys of the sectors, divisions and fiscal year this
     * seeder writes (keep in step with run()). SystemModeService treats any
     * other row in these tables as real set-up data, which blocks loading
     * the demo (it would rename or duplicate real records).
     */
    public const SETUP_KEYS = [
        'offices' => ['code', ['ODG', 'ROS']],
        'divisions' => ['code', ['AFD', 'PMD', 'LD', 'ROD']],
        'fiscal_years' => ['year', [2026]],
    ];

    /**
     * Write the two sectors, four divisions with their sections, positions,
     * the active 2026 fiscal year, fund sources, programs and their output
     * categories.
     */
    public function run(): void
    {
        // Offices (sectors)
        $odg = $this->upsert('offices', ['code' => 'ODG'], [
            'name' => 'Office of the Director General',
            'description' => 'Executive direction, planning, administration and legal services.',
            'is_active' => true,
        ]);

        $ros = $this->upsert('offices', ['code' => 'ROS'], [
            'name' => 'Revenue Operations Sector',
            'description' => 'Tax assessment, collection and taxpayer services across the region.',
            'is_active' => true,
        ]);

        // Divisions and their sections
        $structure = [
            ['AFD', 'Administrative and Finance Division', $odg, [
                'Human Resource Management Section',
                'Budget and Accounting Section',
            ]],
            ['PMD', 'Planning and Management Division', $odg, [
                'Planning and Programming Section',
                'Monitoring and Evaluation Section',
            ]],
            ['LD', 'Legal Division', $odg, [
                'Legal Research and Opinion Section',
                'Litigation and Enforcement Section',
            ]],
            ['ROD', 'Revenue Operations Division', $ros, [
                'Assessment Section',
                'Collection and Taxpayer Assistance Section',
            ]],
        ];

        foreach ($structure as [$code, $name, $officeId, $sections]) {
            $divisionId = $this->upsert('divisions', ['code' => $code], [
                'office_id' => $officeId,
                'name' => $name,
                'description' => null,
                'is_active' => true,
            ]);

            foreach ($sections as $section) {
                $this->upsert('organizational_units', [
                    'division_id' => $divisionId,
                    'name' => $section,
                ], [
                    'parent_id' => null,
                    'unit_type' => 'Section',
                    'is_active' => true,
                ]);
            }
        }

        // Positions
        $positions = [
            'Director General' => 'SG 30',
            'Assistant Director General' => 'SG 28',
            'Chief Administrative Officer' => 'SG 24',
            'Supervising Revenue Officer' => 'SG 22',
            'Attorney III' => 'SG 21',
            'Planning Officer III' => 'SG 18',
            'Administrative Officer IV' => 'SG 15',
            'Revenue Officer II' => 'SG 15',
            'Revenue Officer I' => 'SG 11',
            'Administrative Assistant II' => 'SG 8',
        ];

        foreach ($positions as $title => $grade) {
            $this->upsert('positions', ['title' => $title], [
                'salary_grade' => $grade,
                'is_active' => true,
            ]);
        }

        // Fiscal year 2026 (Active)
        $this->upsert('fiscal_years', ['year' => 2026], [
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'status' => 'Active',
        ]);

        // Fund sources
        $fundSources = [
            'GAAB' => ['General Appropriations Act of the Bangsamoro', 'Regular annual appropriations.'],
            'BG' => ['Annual Block Grant', 'Share from the annual block grant to the Bangsamoro Government.'],
            'SDF' => ['Special Development Fund', 'Fund for rehabilitation and development programs.'],
        ];

        foreach ($fundSources as $code => [$name, $description]) {
            $this->upsert('fund_sources', ['code' => $code], [
                'name' => $name,
                'description' => $description,
                'is_active' => true,
            ]);
        }

        // Programs and output categories
        $programs = [
            'GAS' => ['General Administration and Support', [
                'GAS-01' => 'Administrative and Financial Services',
            ]],
            'STO' => ['Support to Operations', [
                'STO-01' => 'Planning, Monitoring and Evaluation Services',
                'STO-02' => 'Legal Services',
            ]],
            'RGP' => ['Revenue Generation Program', [
                'RGP-01' => 'Tax Assessment and Collection',
                'RGP-02' => 'Taxpayer Education and Assistance',
            ]],
        ];

        foreach ($programs as $code => [$name, $outputs]) {
            $programId = $this->upsert('programs', ['code' => $code], [
                'name' => $name,
                'description' => null,
                'is_active' => true,
            ]);

            foreach ($outputs as $outputCode => $outputName) {
                $this->upsert('output_categories', ['code' => $outputCode], [
                    'program_id' => $programId,
                    'name' => $outputName,
                    'description' => null,
                    'is_active' => true,
                ]);
            }
        }
    }

    /**
     * Insert or update a row matched on $keys and return its id.
     * Always writes updated_at (and created_at on insert), so every table
     * passed here must have both columns.
     */
    private function upsert(string $table, array $keys, array $values): int
    {
        $existing = DB::table($table)->where($keys)->first();

        if ($existing) {
            DB::table($table)->where('id', $existing->id)->update($values + ['updated_at' => now()]);

            return $existing->id;
        }

        return DB::table($table)->insertGetId($keys + $values + [
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
