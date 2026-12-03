<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\DocumentAccessLog;
use App\Models\DocumentRouting;
use App\Models\DocumentVersion;
use App\Models\User;
use Database\Seeders\DemoDocumentSeeder;
use Database\Seeders\DemoOrgSeeder;
use Database\Seeders\DemoUserSeeder;
use Database\Seeders\DocumentCategorySeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Document tracking: who may view a document, control-number issue,
 * registration (with a local scan when Drive is not connected), the routing
 * flow (route, receive, act, release, return, file) and its illegal
 * transitions, the overdue flag, the routing slip, file versions, the access
 * log and the demo document seeder.
 *
 * Builds its own fixtures (not ReportTestCase): the roles below, ROS > ROD
 * with the Assessment and CTAS sections, ODG > AFD with the HR section, and
 * a Letter category. Documents are registered through the real store route.
 */
class DocumentTrackingTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Roles created in setUp with their document permissions. System
     * Administrator needs none: administrators pass every gate.
     */
    private const ROLE_PERMISSIONS = [
        'System Administrator' => [],
        'Sector Head' => ['documents.view', 'documents.create', 'documents.update', 'documents.delete'],
        'Division Head' => ['documents.view', 'documents.create', 'documents.update'],
        'Supervisor' => ['documents.view', 'documents.create', 'documents.update'],
        'Staff' => ['documents.view', 'documents.create'],
    ];

    /** Ids keyed 'ros', 'odg' (sectors), 'rod', 'afd' (divisions), 'assessment', 'ctas' and 'hr' (sections). */
    private array $org = [];

    /** Document category id of "Letter". */
    private int $categoryId;

    /**
     * Creates the roles, the two sectors with their divisions and sections,
     * and the category.
     */
    protected function setUp(): void
    {
        parent::setUp();

        foreach (self::ROLE_PERMISSIONS as $role => $permissions) {
            $roleId = DB::table('roles')->insertGetId(['name' => $role, 'is_system' => false, 'created_at' => now(), 'updated_at' => now()]);

            foreach ($permissions as $permission) {
                $permissionId = DB::table('permissions')->where('name', $permission)->value('id')
                    ?? DB::table('permissions')->insertGetId(['name' => $permission, 'module' => 'Documents', 'created_at' => now(), 'updated_at' => now()]);

                DB::table('permission_role')->insert(['permission_id' => $permissionId, 'role_id' => $roleId]);
            }
        }

        $ros = DB::table('offices')->insertGetId(['name' => 'Revenue Operations Sector', 'code' => 'ROS', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $odg = DB::table('offices')->insertGetId(['name' => 'Office of the Director General', 'code' => 'ODG', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $rod = DB::table('divisions')->insertGetId(['office_id' => $ros, 'name' => 'Revenue Operations Division', 'code' => 'ROD', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $afd = DB::table('divisions')->insertGetId(['office_id' => $odg, 'name' => 'Administrative and Finance Division', 'code' => 'AFD', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);

        $unit = fn ($division, $name) => DB::table('organizational_units')->insertGetId(['division_id' => $division, 'name' => $name, 'unit_type' => 'Section', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);

        $this->org = [
            'ros' => $ros, 'odg' => $odg, 'rod' => $rod, 'afd' => $afd,
            'assessment' => $unit($rod, 'Assessment Section'),
            'ctas' => $unit($rod, 'Collection and Taxpayer Assistance Section'),
            'hr' => $unit($afd, 'Human Resource Management Section'),
        ];

        $this->categoryId = DB::table('document_categories')->insertGetId(['name' => 'Letter', 'is_active' => true]);
    }

    /**
     * An active user with $role, placed in the section $unitKey (a key of
     * $org) and that section's division and sector.
     */
    private function person(string $role, string $unitKey): User
    {
        $unitId = $this->org[$unitKey];
        $divisionId = DB::table('organizational_units')->where('id', $unitId)->value('division_id');
        $officeId = DB::table('divisions')->where('id', $divisionId)->value('office_id');

        $user = User::factory()->create([
            'office_id' => $officeId,
            'division_id' => $divisionId,
            'organizational_unit_id' => $unitId,
            'is_active' => true,
        ]);

        $user->roles()->attach(DB::table('roles')->where('name', $role)->value('id'));

        return $user;
    }

    /**
     * Registers an incoming letter as $user through documents.store and
     * returns the newest document; $overrides replace form fields.
     */
    private function register(User $user, array $overrides = []): Document
    {
        $this->actingAs($user)
            ->post(route('documents.store'), array_merge([
                'form' => 'register',
                'classification' => 'Incoming',
                'category_id' => $this->categoryId,
                'subject' => 'Request for certified list of delinquent RPT accounts, CY 2025',
                'sender' => 'City Treasurer, Cotabato City',
                'document_number' => 'OCT-CBO-2026-0311',
            ], $overrides))
            ->assertRedirect();

        return Document::latest('id')->firstOrFail();
    }

    // ------------------------------------------------------------------
    // Visibility
    // ------------------------------------------------------------------

    public function test_staff_of_an_unrelated_division_cannot_view(): void
    {
        $clerk = $this->person('Staff', 'ctas');
        $outsider = $this->person('Staff', 'hr');
        $document = $this->register($clerk);

        $this->actingAs($outsider)->get(route('documents.show', $document))->assertForbidden();
        $this->actingAs($outsider)->get(route('documents.slip', $document))->assertForbidden();
        $this->actingAs($outsider)->get(route('documents.preview', $document))->assertForbidden();
        $this->actingAs($outsider)->get(route('documents.index'))->assertOk()->assertDontSee($document->document_code);

        $this->actingAs($clerk)->get(route('documents.show', $document))->assertOk()->assertSee($document->document_code);
        $this->actingAs($clerk)->get(route('documents.index'))->assertSee($document->document_code);
    }

    public function test_heads_and_routed_units_can_view(): void
    {
        $clerk = $this->person('Staff', 'ctas');
        $document = $this->register($clerk);

        // Heads above the owning section.
        $this->actingAs($this->person('Division Head', 'assessment'))->get(route('documents.show', $document))->assertOk();
        $this->actingAs($this->person('Sector Head', 'assessment'))->get(route('documents.show', $document))->assertOk();
        $this->actingAs($this->person('Supervisor', 'ctas'))->get(route('documents.show', $document))->assertOk();

        // A supervisor of a sibling section in the same division cannot.
        $this->actingAs($this->person('Supervisor', 'assessment'))->get(route('documents.show', $document))->assertForbidden();

        // Once routed to HR, HR staff can view it.
        $hrStaff = $this->person('Staff', 'hr');
        $this->actingAs($hrStaff)->get(route('documents.show', $document))->assertForbidden();

        $this->actingAs($clerk)->post(route('documents.routing.route', $document), [
            'target' => 'unit:'.$this->org['hr'],
            'action_requested' => 'For comment',
        ])->assertRedirect();

        // Clear the user's cached access data so the new routing is seen.
        $hrStaff->flushAccessCache();
        $this->actingAs($hrStaff)->get(route('documents.show', $document))->assertOk();
    }

    // ------------------------------------------------------------------
    // Registration and control numbers
    // ------------------------------------------------------------------

    public function test_control_numbers_are_sequential_and_unique(): void
    {
        $clerk = $this->person('Staff', 'ctas');
        $prefix = 'I-'.now()->format('Y').'-'.now()->format('m').'-';

        $first = $this->register($clerk);
        $second = $this->register($clerk, ['document_number' => 'ARCS-2026-045']);
        $outgoing = $this->register($clerk, ['classification' => 'Outgoing', 'sender' => null, 'recipient' => 'City Treasurer, Marawi City']);

        $this->assertSame($prefix.'0001', $first->document_code);
        $this->assertSame($prefix.'0002', $second->document_code);
        $this->assertSame('O-'.now()->format('Y-m').'-0001', $outgoing->document_code);
        $this->assertSame('Outgoing', $outgoing->classification);
        $this->assertNull($outgoing->sender);

        // 25 numbers drawn in one transaction are all distinct.
        $codes = DB::transaction(fn () => collect(range(1, 25))->map(fn () => Document::nextControlNumber('Digital')));
        $this->assertCount(25, $codes->unique());

        // Hop 1 is written at registration, already received by the clerk.
        $hop = $first->routings()->first();
        $this->assertSame(1, $hop->sequence);
        $this->assertSame('Received', $hop->status);
        $this->assertSame($clerk->id, $hop->received_by);
        $this->assertSame('unit', $first->holder_type);
        $this->assertSame($this->org['ctas'], (int) $first->holder_unit_id);
    }

    public function test_incoming_requires_sender(): void
    {
        $clerk = $this->person('Staff', 'ctas');

        $this->actingAs($clerk)
            ->from(route('documents.index'))
            ->post(route('documents.store'), [
                'form' => 'register',
                'classification' => 'Incoming',
                'category_id' => $this->categoryId,
                'subject' => 'No sender given',
            ])
            ->assertRedirect(route('documents.index'))
            ->assertSessionHasErrors('sender');

        $this->assertSame(0, Document::count());
    }

    // No Google Drive connection exists in tests, so the scan is stored on the local disk with a warning.
    public function test_registration_without_drive_keeps_the_scan_locally(): void
    {
        Storage::fake('local');
        $clerk = $this->person('Staff', 'ctas');

        $response = $this->actingAs($clerk)->post(route('documents.store'), [
            'classification' => 'Incoming',
            'category_id' => $this->categoryId,
            'subject' => 'Letter with scan',
            'sender' => 'LGU Treasurer, Lanao del Sur',
            'scanned_copy' => UploadedFile::fake()->create('letter.pdf', 120, 'application/pdf'),
        ]);

        $document = Document::firstOrFail();
        $response->assertRedirect(route('documents.show', $document))
            ->assertSessionHas('warning', fn ($w) => str_contains($w, 'Google Drive is not connected'));

        $version = $document->versions()->firstOrFail();
        $this->assertSame(1, $version->version_no);
        $this->assertSame('local', $version->storage);
        Storage::disk('local')->assertExists($version->file_path);
        $this->assertSame('local', $document->fresh()->file_storage);
    }

    // ------------------------------------------------------------------
    // Routing
    // ------------------------------------------------------------------

    // Route to Assessment, then receive, act and release there; each hop records who stamped it.
    public function test_full_routing_flow_with_stamps(): void
    {
        $clerk = $this->person('Staff', 'ctas');
        $assessor = $this->person('Staff', 'assessment');
        $document = $this->register($clerk);

        $this->actingAs($clerk)->post(route('documents.routing.route', $document), [
            'target' => 'unit:'.$this->org['assessment'],
            'action_requested' => 'For action',
            'remarks' => 'Prepare the certified list.',
        ])->assertRedirect();

        $document->refresh();
        $this->assertSame('Routed', $document->tracking_status);
        $this->assertSame($this->org['assessment'], (int) $document->holder_unit_id);

        // The sender no longer holds it and cannot receive it.
        $this->actingAs($clerk)->post(route('documents.routing.receive', $document))->assertForbidden();

        $this->actingAs($assessor)->post(route('documents.routing.receive', $document))->assertRedirect();
        $this->actingAs($assessor)->post(route('documents.routing.act', $document), ['action_taken' => 'List prepared.'])->assertRedirect();
        $this->actingAs($assessor)->post(route('documents.routing.release', $document), ['remarks' => 'Sent by courier.'])->assertRedirect();

        $document->refresh();
        $this->assertSame('Released', $document->tracking_status);
        $this->assertNotNull($document->released_at);

        $hops = $document->routings()->get();
        $this->assertCount(2, $hops);
        $this->assertSame('Released', $hops[0]->status);   // hop 1 released when routed
        $this->assertSame($clerk->id, $hops[0]->released_by);
        $this->assertSame('Released', $hops[1]->status);
        $this->assertSame($assessor->id, $hops[1]->received_by);
        $this->assertSame($assessor->id, $hops[1]->acted_by);
        $this->assertSame('List prepared.', $hops[1]->action_taken);

        $this->actingAs($assessor)->get(route('documents.show', $document))
            ->assertOk()
            ->assertSee('Received')
            ->assertSee(DocumentRouting::initials($assessor));
    }

    public function test_illegal_transitions_return_422(): void
    {
        $clerk = $this->person('Staff', 'ctas');
        $document = $this->register($clerk);

        // Freshly registered (Received): nothing to receive.
        $this->actingAs($clerk)->post(route('documents.routing.receive', $document))
            ->assertStatus(422)
            ->assertSee('not allowed while the document is Received');

        $this->actingAs($clerk)->postJson(route('documents.routing.receive', $document))
            ->assertStatus(422)
            ->assertJsonStructure(['message']);

        // Hop 1 cannot be returned: there is no earlier holder.
        $this->actingAs($clerk)->post(route('documents.routing.return', $document), ['remarks' => 'x'])->assertStatus(422);

        // Closed documents accept nothing.
        $this->actingAs($clerk)->post(route('documents.routing.file', $document), ['remarks' => 'Cabinet 2'])->assertRedirect();
        $this->actingAs($clerk)->post(route('documents.routing.route', $document), [
            'target' => 'unit:'.$this->org['assessment'],
            'action_requested' => 'For action',
        ])->assertStatus(422);

        $this->assertSame('Filed', $document->fresh()->tracking_status);
        $this->assertSame(1, $document->routings()->count());
    }

    public function test_return_sends_the_document_back(): void
    {
        $clerk = $this->person('Staff', 'ctas');
        $supervisor = $this->person('Supervisor', 'assessment');
        $document = $this->register($clerk);

        $this->actingAs($clerk)->post(route('documents.routing.route', $document), [
            'target' => 'unit:'.$this->org['assessment'],
            'action_requested' => 'For action',
        ]);
        $this->actingAs($supervisor)->post(route('documents.routing.receive', $document))->assertRedirect();

        // A return needs a reason.
        $this->actingAs($supervisor)->post(route('documents.routing.return', $document), [])->assertSessionHasErrors('remarks');
        $this->actingAs($supervisor)->post(route('documents.routing.return', $document), ['remarks' => 'Wrong unit; route to Legal.'])->assertRedirect();

        $document->refresh();
        $this->assertSame('Returned', $document->tracking_status);
        $this->assertSame($this->org['ctas'], (int) $document->holder_unit_id);

        $this->actingAs($clerk)->post(route('documents.routing.receive', $document))->assertRedirect();
        $this->assertSame('Received', $document->fresh()->tracking_status);
        $this->assertSame(['Released', 'Returned', 'Received'], $document->routings()->pluck('status')->all());
    }

    // A document counts as overdue once its status has not changed for more than Document::OVERDUE_DAYS (3) days.
    public function test_overdue_flag_after_three_days_without_action(): void
    {
        $clerk = $this->person('Staff', 'ctas');
        $document = $this->register($clerk);

        $this->assertFalse($document->fresh()->isOverdue());

        $document->forceFill(['status_changed_at' => now()->subDays(Document::OVERDUE_DAYS + 1)])->save();

        $this->assertTrue($document->fresh()->isOverdue());
        $this->assertSame(1, Document::query()->overdue()->count());

        $this->actingAs($clerk)->get(route('documents.index', ['status' => 'overdue']))
            ->assertOk()
            ->assertSee($document->document_code);
    }

    // ------------------------------------------------------------------
    // Slip, versions, access log
    // ------------------------------------------------------------------

    public function test_routing_slip_renders(): void
    {
        $clerk = $this->person('Staff', 'ctas');
        $document = $this->register($clerk);

        $this->actingAs($clerk)->get(route('documents.slip', $document))
            ->assertOk()
            ->assertSee($document->document_code)
            ->assertSee('Document Routing Slip')
            ->assertSee('data:image/png;base64,', false)
            ->assertSee('size: A5 portrait', false)
            ->assertSee('City Treasurer, Cotabato City');
    }

    // When the id_sequences counter is behind (reset or imported rows), issue skips codes already used, trashed rows included.
    public function test_control_number_skips_codes_already_on_file(): void
    {
        $clerk = $this->person('Staff', 'ctas');
        $year = now()->format('Y');
        $month = now()->format('m');
        $otherMonth = $month === '01' ? '02' : '01';

        // An imported row already holds this month's 0001, the counter never saw it.
        $imported = $this->register($clerk);
        DB::table('id_sequences')->update(['last_number' => 0]);
        $this->assertSame("I-{$year}-{$month}-0001", $imported->document_code);

        $second = $this->register($clerk, ['document_number' => 'IMPORT-2']);
        $this->assertSame("I-{$year}-{$month}-0002", $second->document_code);

        // 0003 taken by a trashed row in another month of the same year.
        $third = $this->register($clerk, ['document_number' => 'IMPORT-3']);
        $third->forceFill(['document_code' => "I-{$year}-{$otherMonth}-0003"])->save();
        $third->delete();
        DB::table('id_sequences')->update(['last_number' => 0]);

        $this->actingAs($clerk)->post(route('documents.store'), [
            'form' => 'register',
            'classification' => 'Incoming',
            'category_id' => $this->categoryId,
            'subject' => 'Letter after counter reset',
            'sender' => 'Provincial Treasurer, Maguindanao del Norte',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame("I-{$year}-{$month}-0004", Document::latest('id')->value('document_code'));
        $this->assertSame(4, (int) DB::table('id_sequences')->where('entity', 'incoming')->value('last_number'));
    }

    public function test_slip_fits_one_sheet_and_stamps_the_logging_clerk(): void
    {
        $clerk = $this->person('Staff', 'ctas');
        $clerk->forceFill(['name' => 'Jamal Usman'])->save();

        $today = $this->register($clerk);
        $response = $this->actingAs($clerk)->get(route('documents.slip', $today))->assertOk();
        $html = $response->getContent();

        // A fixed six blank rows for routing stamps keep the slip to one sheet.
        $this->assertSame(6, substr_count($html, '<tr><td>&nbsp;'));
        $response->assertSee('<div class="slip-subject">', false)
            ->assertSee($today->created_at->format('d M Y').', '.$today->created_at->format('g:i A').' · JU')
            ->assertDontSee('logged');

        // Back-dated: received two days ago, logged today.
        $receivedOn = now()->subDays(2);
        $backDated = $this->register($clerk, ['document_number' => 'OCT-CBO-2026-0312', 'date_received' => $receivedOn->toDateString()]);

        $this->actingAs($clerk)->get(route('documents.slip', $backDated))
            ->assertOk()
            ->assertSee($receivedOn->format('d M Y').' (logged '.$backDated->created_at->format('d M, g:i A').') · JU');
    }

    public function test_legacy_version_without_mime_type_still_previews(): void
    {
        Storage::fake('local');
        $clerk = $this->person('Staff', 'ctas');
        $document = $this->register($clerk);

        $this->actingAs($clerk)->post(route('documents.versions.store', $document), [
            'file' => UploadedFile::fake()->createWithContent('assessment-schedule.pdf', '%PDF-1.4 legacy'),
        ])->assertRedirect();

        // Simulate a row written before mime_type existed.
        DB::table('document_versions')->where('document_id', $document->id)->update(['mime_type' => null]);

        $preview = $this->actingAs($clerk)->get(route('documents.preview', $document));
        $preview->assertOk();
        $this->assertSame('application/pdf', $preview->headers->get('Content-Type'));

        $this->actingAs($clerk)->get(route('documents.show', $document))->assertOk()->assertSee('View scan');

        // The backfill migration fills the column.
        (require database_path('migrations/2026_11_18_000140_backfill_document_version_mime_type.php'))->up();

        $this->assertSame('application/pdf', DB::table('document_versions')->where('document_id', $document->id)->value('mime_type'));
    }

    public function test_version_upload_to_local_disk_and_download(): void
    {
        Storage::fake('local');
        $clerk = $this->person('Staff', 'ctas');
        $document = $this->register($clerk);

        $this->actingAs($clerk)->post(route('documents.versions.store', $document), [
            'file' => UploadedFile::fake()->createWithContent('signed.pdf', '%PDF-1.4 signed copy'),
            'change_notes' => 'Signed copy.',
        ])->assertRedirect(route('documents.show', $document).'#versions');

        $this->actingAs($clerk)->post(route('documents.versions.store', $document), [
            'file' => UploadedFile::fake()->createWithContent('signed-v2.pdf', '%PDF-1.4 second'),
        ])->assertRedirect();

        $versions = DocumentVersion::where('document_id', $document->id)->orderBy('version_no')->get();
        $this->assertSame([1, 2], $versions->pluck('version_no')->all());
        $this->assertTrue($versions->every(fn ($v) => $v->storage === 'local'));
        Storage::disk('local')->assertExists($versions[1]->file_path);
        $this->assertSame('signed-v2.pdf', $document->fresh()->original_name);

        $download = $this->actingAs($clerk)->get(route('documents.versions.download', [$document, $versions[0]]));
        $download->assertOk();
        $this->assertSame('%PDF-1.4 signed copy', $download->getContent());
        $this->assertStringContainsString('attachment', $download->headers->get('Content-Disposition'));

        $this->assertTrue(DocumentAccessLog::where('document_id', $document->id)->where('action', 'download')->exists());

        // A file is required.
        $this->actingAs($clerk)->post(route('documents.versions.store', $document), [])->assertSessionHasErrors('file');

        // An outsider cannot upload or download.
        $outsider = $this->person('Staff', 'hr');
        $this->actingAs($outsider)->post(route('documents.versions.store', $document), [
            'file' => UploadedFile::fake()->createWithContent('x.pdf', 'x'),
        ])->assertForbidden();
        $this->actingAs($outsider)->get(route('documents.versions.download', [$document, $versions[0]]))->assertForbidden();
    }

    public function test_access_log_is_recorded_and_shown_only_to_heads(): void
    {
        $clerk = $this->person('Staff', 'ctas');
        $supervisor = $this->person('Supervisor', 'ctas');
        $document = $this->register($clerk);

        // Two quick views by the same person are logged once (repeat views within a short window are skipped).
        $this->actingAs($clerk)->get(route('documents.show', $document))->assertOk()->assertDontSee('Access log');
        $this->actingAs($clerk)->get(route('documents.show', $document));

        $this->assertSame(1, DocumentAccessLog::where('document_id', $document->id)->where('user_id', $clerk->id)->where('action', 'view')->count());

        $this->actingAs($supervisor)->get(route('documents.show', $document))
            ->assertOk()
            ->assertSee('Access log')
            ->assertSee('Opened record');
    }

    public function test_demo_seeder_is_idempotent(): void
    {
        // The real seeders, which create their own organization and users on top of setUp's.
        $this->seed([
            PermissionSeeder::class,
            RoleSeeder::class,
            DemoOrgSeeder::class,
            DemoUserSeeder::class,
            DocumentCategorySeeder::class,
            DemoDocumentSeeder::class,
        ]);

        $count = Document::count();
        $hops = DocumentRouting::count();
        $this->assertSame(10, $count);
        $this->assertSame(23, $hops);

        // Seeding again adds no documents or hops.
        $this->seed(DemoDocumentSeeder::class);

        $this->assertSame($count, Document::count());
        $this->assertSame($hops, DocumentRouting::count());
        $this->assertSame(10, Document::pluck('document_code')->unique()->count());
        $this->assertEqualsCanonicalizing(
            ['Acted', 'Received', 'Routed', 'Released', 'Returned', 'Filed'],
            Document::pluck('tracking_status')->unique()->values()->all()
        );
    }

    public function test_mark_received_asks_first_like_the_other_routing_stamps(): void
    {
        $clerk = $this->person('Staff', 'ctas');
        $hrStaff = $this->person('Staff', 'hr');
        $document = $this->register($clerk);

        $this->actingAs($clerk)->post(route('documents.routing.route', $document), [
            'target' => 'unit:'.$this->org['hr'],
            'action_requested' => 'For comment',
        ])->assertRedirect();

        $hrStaff->flushAccessCache();
        $html = $this->actingAs($hrStaff)->get(route('documents.show', $document))->assertOk()->getContent();

        $this->assertMatchesRegularExpression(
            '/<form method="POST" action="'.preg_quote(route('documents.routing.receive', $document), '/').'"[^>]*data-confirm\s[^>]*data-confirm-title="Mark as received\?"/s',
            $html
        );
    }
}
