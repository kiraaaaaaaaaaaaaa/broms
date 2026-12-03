<?php

namespace Database\Seeders;

use App\Models\Document;
use App\Models\DocumentLink;
use App\Models\DocumentRouting;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Demo documents for the tracking module: ten BRO records across the three
 * logbooks with 1-6 routing hops each and mixed statuses (Received,
 * Routed, Acted, Released, Filed, Returned, two overdue). No files.
 *
 * Requires DemoOrgSeeder, DemoUserSeeder and DocumentCategorySeeder.
 * Idempotent: a document whose reference number already exists is skipped
 * (its hops are not touched). Timestamps are relative to the first run.
 *
 * Demo data only: runs from SystemModeService::DEMO_SEEDERS ("Load demo
 * data", or `db:seed` when DatabaseSeeder::seedsDemoData() allows it).
 *
 * Event formats in $documents (hours are counted from the logging time):
 *   ['route', hours, by, 'unit:Name' | 'division:CODE' | 'office:CODE' | 'user:email', action, remarks]
 *   ['receive', hours, by]
 *   ['act' | 'release' | 'file', hours, by, text]
 *   ['return', hours, by, reason]
 */
class DemoDocumentSeeder extends Seeder
{
    /**
     * Skip with a warning when the demo accounts or document categories are
     * missing; otherwise create each document that is not there yet, one
     * transaction per document (up to 3 attempts on a deadlock).
     */
    public function run(): void
    {
        $users = User::whereIn('email', [
            'admin@broms.test', 'sector.head@broms.test', 'division.head@broms.test',
            'supervisor@broms.test', 'staff@broms.test', 'staff2@broms.test', 'reviewer@broms.test',
        ])->get()->keyBy('email');

        if ($users->count() < 7 || ! DB::table('document_categories')->exists()) {
            $this->command?->warn('DemoDocumentSeeder skipped: run DemoOrgSeeder, DemoUserSeeder and DocumentCategorySeeder first.');

            return;
        }

        $admin = 'admin@broms.test';
        $sector = 'sector.head@broms.test';
        $divHead = 'division.head@broms.test';
        $sup = 'supervisor@broms.test';
        $staff = 'staff@broms.test';
        $staff2 = 'staff2@broms.test';
        $reviewer = 'reviewer@broms.test';

        $documents = [
            [
                'classification' => 'Incoming', 'category' => 'Letter',
                'number' => 'OCT-CBO-2026-0311',
                'subject' => 'Request for certified list of delinquent real property tax accounts, CY 2025',
                'party' => 'Office of the City Treasurer, Cotabato City',
                'owner' => $staff2, 'days_ago' => 9,
                'events' => [
                    ['route', 2, $staff2, 'division:ROD', 'For action', 'Original and one photocopy attached.'],
                    ['receive', 3, $divHead],
                    ['route', 24, $divHead, 'unit:Assessment Section', 'For action', 'Prepare the certified list; get collection data from CTAS.'],
                    ['receive', 26, $sup],
                    ['act', 96, $sup, 'Certified list of 214 delinquent accounts prepared; for signature of the Division Chief.'],
                ],
                'link_task' => true,
            ],
            [
                'classification' => 'Incoming', 'category' => 'Letter',
                'number' => 'ARCS-2026-045',
                'subject' => 'Request for tax clearance for bidding requirement, Al-Rashid Construction and Supply',
                'party' => 'Al-Rashid Construction and Supply, Datu Odin Sinsuat',
                'owner' => $staff2, 'days_ago' => 6,
                'events' => [
                    ['route', 1, $staff2, 'unit:Assessment Section', 'For action', 'Bidding deadline is 20 November.'],
                    ['receive', 2, $staff],
                ],
            ],
            [
                'classification' => 'Incoming', 'category' => 'Memorandum',
                'number' => 'MFBM-MEMO-2026-0587',
                'subject' => 'Submission of the Q3 2026 revenue collection performance report',
                'party' => 'Ministry of Finance, and Budget and Management',
                'owner' => $admin, 'days_ago' => 5,
                'events' => [
                    ['route', 1, $admin, 'division:PMD', 'For action', null],
                    ['receive', 2, $reviewer],
                    ['act', 5, $reviewer, 'Consolidation template prepared.'],
                    ['route', 6, $reviewer, 'division:ROD', 'For comment', 'Please validate the RPT and business tax figures before 25 November.'],
                ],
            ],
            [
                'classification' => 'Outgoing', 'category' => 'Memorandum',
                'number' => 'BRO-MEMO-2026-091',
                'subject' => 'Schedule of real property tax assessment review, Lanao del Sur municipalities',
                'party' => 'Municipal Assessors, Province of Lanao del Sur',
                'owner' => $sup, 'days_ago' => 8,
                'events' => [
                    ['route', 2, $sup, 'user:'.$divHead, 'For signature', null],
                    ['receive', 3, $divHead],
                    ['act', 20, $divHead, 'Initialed.'],
                    ['route', 21, $divHead, 'office:ROS', 'For signature', 'For signature of the Assistant Director General.'],
                    ['receive', 24, $sector],
                    ['act', 30, $sector, 'Signed.'],
                    ['release', 48, $sector, 'Sent by courier to 39 municipal assessors; LBC receipts in the ROD folder.'],
                ],
            ],
            [
                'classification' => 'Outgoing', 'category' => 'Letter',
                'number' => 'BRO-LTR-2026-212',
                'subject' => 'Reply to the City Treasurer of Marawi on business tax rate harmonization',
                'party' => 'City Treasurer, Marawi City',
                'owner' => $staff, 'days_ago' => 2,
                'events' => [
                    ['route', 1, $staff, 'division:LD', 'For comment', 'Legal review of the cited BAA provisions, please.'],
                ],
            ],
            [
                'classification' => 'Incoming', 'category' => 'Letter',
                'number' => 'RGC-2026-017',
                'subject' => 'Protest on penalty computation for amusement tax, Q2 2026',
                'party' => 'Rio Grande Cinema Corporation, Cotabato City',
                'owner' => $staff2, 'days_ago' => 4,
                'events' => [
                    ['route', 1, $staff2, 'unit:Assessment Section', 'For action', null],
                    ['receive', 4, $sup],
                    ['return', 6, $sup, 'Protests on penalties go to the Legal Division. Route there with the assessment notice attached.'],
                ],
            ],
            [
                'classification' => 'Digital', 'category' => 'Legal Document',
                'number' => 'BRO-MOA-2026-003',
                'subject' => 'Signed MOA with BIR Revenue Region 19 on revenue data sharing (scanned copy)',
                'party' => null,
                'owner' => $reviewer, 'days_ago' => 20,
                'events' => [
                    ['route', 1, $reviewer, 'division:PMD', 'For filing', null],
                    ['receive', 2, $admin],
                    ['file', 3, $admin, 'PMD records, MOA binder 2026, tab 3.'],
                ],
            ],
            [
                'classification' => 'Incoming', 'category' => 'Office Order',
                'number' => 'ODG-OO-2026-044',
                'subject' => 'Designation of revenue collection officers for the 2027 tax caravan',
                'party' => 'Office of the Director General',
                'owner' => $divHead, 'days_ago' => 3,
                'events' => [
                    ['route', 1, $divHead, 'unit:Collection and Taxpayer Assistance Section', 'For information', null],
                    ['receive', 2, $staff2],
                    ['file', 3, $staff2, 'Noted; copies given to the team leaders.'],
                ],
            ],
            [
                'classification' => 'Outgoing', 'category' => 'Financial Document',
                'number' => 'ROD-2026-NCA-08',
                'subject' => 'Request for Notice of Cash Allocation for the RPT general revision field work',
                'party' => 'Budget Division, Ministry of Finance, and Budget and Management',
                'owner' => $divHead, 'days_ago' => 1,
                'events' => [
                    ['route', 1, $divHead, 'office:ODG', 'For signature', 'Needs the Director General\'s signature before Friday.'],
                ],
            ],
            [
                'classification' => 'Incoming', 'category' => 'Letter',
                'number' => 'WALKIN-2026-1117',
                'subject' => 'Request for tax clearance, renewal of business permit: Kutawato Trading',
                'party' => 'Kutawato Trading (walk-in), Cotabato City',
                'owner' => $staff2, 'days_ago' => 0,
                'events' => [],
            ],
        ];

        foreach ($documents as $spec) {
            if (Document::withTrashed()->where('document_number', $spec['number'])->exists()) {
                continue;
            }

            DB::transaction(fn () => $this->seedDocument($spec, $users), 3);
        }
    }

    /**
     * Create one document owned by the owner's unit and logged days_ago
     * (08:30, or an hour ago for today), with its first hop already received
     * by the owner, then replay its events in order. A spec with link_task
     * is also linked to the first task in the database.
     *
     * @param  array  $spec  one entry of the $documents list in run()
     * @param  Collection<string, User>  $users  demo users keyed by email
     */
    private function seedDocument(array $spec, $users): void
    {
        $owner = $users[$spec['owner']];
        $base = $spec['days_ago'] === 0
            ? now()->subHour()
            : now()->subDays($spec['days_ago'])->setTime(8, 30);

        $ownership = Document::ownershipFor($owner);
        $categoryId = DB::table('document_categories')->where('name', $spec['category'])->value('id');

        $document = Document::create(array_merge($ownership, [
            'category_id' => $categoryId,
            'classification' => $spec['classification'],
            'document_code' => Document::nextControlNumber($spec['classification'], $base),
            'document_number' => $spec['number'],
            'subject' => $spec['subject'],
            'title' => $spec['subject'],
            'description' => 'Demo record; no scanned copy attached.',
            'document_date' => $base->copy()->subDays(2)->toDateString(),
            'date_received' => $spec['classification'] === 'Incoming' ? $base->toDateString() : null,
            'sender' => $spec['classification'] === 'Incoming' ? $spec['party'] : null,
            'recipient' => $spec['classification'] === 'Outgoing' ? $spec['party'] : null,
            'uploaded_by' => $owner->id,
            'visibility' => 'Restricted',
            'tracking_status' => Document::STATUS_RECEIVED,
            'status_changed_at' => $base,
        ]));

        $document->forceFill(['created_at' => $base, 'updated_at' => $base])->saveQuietly();

        $hop = DocumentRouting::create([
            'document_id' => $document->id,
            'sequence' => 1,
            'to_type' => $ownership['holder_type'],
            'to_office_id' => $ownership['holder_office_id'],
            'to_division_id' => $ownership['holder_division_id'],
            'to_unit_id' => $ownership['holder_unit_id'],
            'to_user_id' => $ownership['holder_user_id'],
            'action_requested' => $spec['classification'] === 'Digital' ? 'For filing' : 'For action',
            'routed_by' => $owner->id,
            'routed_at' => $base,
            'received_by' => $owner->id,
            'received_at' => $base,
            'status' => DocumentRouting::STATUS_RECEIVED,
        ]);

        foreach ($spec['events'] as $event) {
            [$kind, $hours, $by] = $event;
            $at = $base->copy()->addHours($hours);
            $user = $users[$by];

            $hop = match ($kind) {
                'route' => $this->route($document, $hop, $user, $this->target($event[3], $users), $event[4], $event[5] ?? null, $at),
                'receive' => $this->receive($document, $hop, $user, $at),
                'act' => $this->act($document, $hop, $user, $event[3] ?? null, $at),
                'release' => $this->close($document, $hop, $user, $event[3] ?? null, $at, 'Released'),
                'file' => $this->close($document, $hop, $user, $event[3] ?? null, $at, 'Filed'),
                'return' => $this->returnHop($document, $hop, $user, $event[3], $at),
            };
        }

        if (! empty($spec['link_task']) && ($taskId = DB::table('tasks')->orderBy('id')->value('id'))) {
            DocumentLink::firstOrCreate(
                ['document_id' => $document->id, 'related_type' => 'task', 'related_id' => $taskId],
                ['created_at' => $base->copy()->addDays(1)]
            );
        }
    }

    /**
     * Turn 'unit:Name', 'division:CODE', 'office:CODE' or 'user:email' into a
     * routing target (Document::resolveTarget). Throws when it is not found.
     */
    private function target(string $spec, $users): array
    {
        [$type, $key] = explode(':', $spec, 2);

        $id = match ($type) {
            'unit' => DB::table('organizational_units')->where('name', $key)->value('id'),
            'division' => DB::table('divisions')->where('code', $key)->value('id'),
            'office' => DB::table('offices')->where('code', $key)->value('id'),
            'user' => $users[$key]->id,
        };

        return Document::resolveTarget($type, (int) $id)
            ?? throw new \RuntimeException("Demo routing target not found: {$spec}");
    }

    /**
     * Route the document onward: release the current hop if it was received
     * or acted on, add a Routed hop from the current holder to $target, and
     * make $target the holder. Returns the new hop.
     */
    private function route(Document $doc, DocumentRouting $hop, User $by, array $target, string $action, ?string $remarks, Carbon $at): DocumentRouting
    {
        $from = $doc->holderTarget();

        if (in_array($hop->status, ['Received', 'Acted'], true)) {
            $hop->update(['status' => 'Released', 'released_by' => $by->id, 'released_at' => $at]);
        }

        $next = DocumentRouting::create([
            'document_id' => $doc->id,
            'sequence' => $hop->sequence + 1,
            'from_type' => $from['type'],
            'from_office_id' => $from['office_id'],
            'from_division_id' => $from['division_id'],
            'from_unit_id' => $from['unit_id'],
            'from_user_id' => $from['user_id'],
            'to_type' => $target['type'],
            'to_office_id' => $target['office_id'],
            'to_division_id' => $target['division_id'],
            'to_unit_id' => $target['unit_id'],
            'to_user_id' => $target['user_id'],
            'action_requested' => $action,
            'remarks' => $remarks,
            'routed_by' => $by->id,
            'routed_at' => $at,
            'status' => 'Routed',
        ]);

        $doc->update(Document::holderColumns($target) + ['tracking_status' => 'Routed', 'status_changed_at' => $at]);

        return $next;
    }

    /** Mark the current hop and the document as Received. */
    private function receive(Document $doc, DocumentRouting $hop, User $by, Carbon $at): DocumentRouting
    {
        $hop->update(['status' => 'Received', 'received_by' => $by->id, 'received_at' => $at]);
        $doc->update(['tracking_status' => 'Received', 'status_changed_at' => $at]);

        return $hop;
    }

    /** Record the action taken on the current hop; the document becomes Acted. */
    private function act(Document $doc, DocumentRouting $hop, User $by, ?string $text, Carbon $at): DocumentRouting
    {
        $hop->update(['status' => 'Acted', 'acted_by' => $by->id, 'acted_at' => $at, 'action_taken' => $text]);
        $doc->update(['tracking_status' => 'Acted', 'status_changed_at' => $at]);

        return $hop;
    }

    /**
     * End the trail as Released or Filed ($status): closes the current hop
     * and stamps released_at or filed_at on the document.
     */
    private function close(Document $doc, DocumentRouting $hop, User $by, ?string $remarks, Carbon $at, string $status): DocumentRouting
    {
        $hop->update(array_filter([
            'status' => $status,
            'closing_remarks' => $remarks,
            'released_by' => $status === 'Released' ? $by->id : null,
            'released_at' => $status === 'Released' ? $at : null,
        ], fn ($v) => $v !== null));

        $doc->update([
            'tracking_status' => $status,
            'status_changed_at' => $at,
            $status === 'Released' ? 'released_at' : 'filed_at' => $at,
        ]);

        return $hop;
    }

    /**
     * Send the document back to whoever routed the current hop: the hop is
     * closed as Returned, a Routed hop back to its origin is added, and the
     * document becomes Returned with that origin as holder. Returns the new hop.
     */
    private function returnHop(Document $doc, DocumentRouting $hop, User $by, string $reason, Carbon $at): DocumentRouting
    {
        $back = $hop->fromTarget();
        $here = $doc->holderTarget();

        $hop->update(['status' => 'Returned', 'closing_remarks' => $reason, 'released_by' => $by->id, 'released_at' => $at]);

        $next = DocumentRouting::create([
            'document_id' => $doc->id,
            'sequence' => $hop->sequence + 1,
            'from_type' => $here['type'],
            'from_office_id' => $here['office_id'],
            'from_division_id' => $here['division_id'],
            'from_unit_id' => $here['unit_id'],
            'from_user_id' => $here['user_id'],
            'to_type' => $back['type'],
            'to_office_id' => $back['office_id'],
            'to_division_id' => $back['division_id'],
            'to_unit_id' => $back['unit_id'],
            'to_user_id' => $back['user_id'],
            'action_requested' => 'For action',
            'remarks' => 'Returned: '.$reason,
            'routed_by' => $by->id,
            'routed_at' => $at,
            'status' => 'Routed',
        ]);

        $doc->update(Document::holderColumns($back) + ['tracking_status' => 'Returned', 'status_changed_at' => $at]);

        return $next;
    }
}
