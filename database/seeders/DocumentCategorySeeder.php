<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Document categories chosen when a document is registered.
 * DocumentController::store requires an active category. Classification
 * (Incoming / Outgoing / Digital) is a separate field on documents.
 *
 * Reference data: runs on every `php artisan db:seed` and before the demo
 * data is loaded (SystemModeService::REFERENCE_SEEDERS).
 */
class DocumentCategorySeeder extends Seeder
{
    /**
     * Insert or update each category by name. Running it again refreshes the
     * descriptions and makes these categories active again.
     */
    public function run(): void
    {
        $categories = [
            'Memorandum' => 'Internal memoranda and circulars.',
            'Letter' => 'Letters from or to taxpayers, agencies and partners.',
            'Office Order' => 'Office and special orders.',
            'Concept Note' => 'Concept notes for programs and activities.',
            'Activity Proposal' => 'Activity proposal forms (APF) and supporting papers.',
            'Post-Activity Report' => 'Post-activity reports (PAR) and documentation.',
            'Financial Document' => 'Budget, obligation and disbursement documents.',
            'Revenue Report' => 'Collection, assessment and revenue performance reports.',
            'Legal Document' => 'Legal opinions, contracts and issuances.',
            'Others' => 'Documents that fit no other category.',
        ];

        foreach ($categories as $name => $description) {
            DB::table('document_categories')->updateOrInsert(
                ['name' => $name],
                ['description' => $description, 'is_active' => true]
            );
        }
    }
}
