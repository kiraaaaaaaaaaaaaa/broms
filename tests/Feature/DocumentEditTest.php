<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\DocumentAccessLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Edit details and soft delete of registered documents.
 *
 * Edit: members and heads of the owning unit, and admins, while the
 * document is not Released / Filed; every change is an "update" row in
 * document_access_logs with old -> new.
 * Delete: heads of the owning unit and admins, only while the document is
 * still at its first hop; the control number is never reissued.
 *
 * Builds its own fixtures (not ReportTestCase): the roles below, ROS > ROD
 * with the Assessment and CTAS sections, ODG > AFD with the HR section, and
 * the Letter and Memorandum categories. Documents are registered through
 * the real store route.
 */
class DocumentEditTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Roles created in setUp with their document permissions. System
     * Administrator needs none: administrators pass every gate.
     */
    private const ROLE_PERMISSIONS = [
        'System Administrator' => [],
        'Sector Head' => ['documents.view', 'documents.create', 'documents.update', 'documents.delete'],
        'Division Head' => ['documents.view', 'documents.create', 'documents.update', 'documents.delete'],
        'Supervisor' => ['documents.view', 'documents.create', 'documents.update', 'documents.delete'],
        'Staff' => ['documents.view', 'documents.create'],
        'Reviewer' => ['documents.view'],
    ];

    /** Section ids keyed 'assessment', 'ctas' (both ROD) and 'hr' (AFD). */
    private array $org = [];

    /** Document category id of "Letter". */
    private int $letter;

    /** Document category id of "Memorandum". */
    private int $memo;

    /**
     * Creates the roles, the two sectors with their divisions and sections,
     * and the document categories.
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
            'assessment' => $unit($rod, 'Assessment Section'),
            'ctas' => $unit($rod, 'Collection and Taxpayer Assistance Section'),
            'hr' => $unit($afd, 'Human Resource Management Section'),
        ];

        $this->letter = DB::table('document_categories')->insertGetId(['name' => 'Letter', 'is_active' => true]);
        $this->memo = DB::table('document_categories')->insertGetId(['name' => 'Memorandum', 'is_active' => true]);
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
                'classification' => 'Incoming',
                'category_id' => $this->letter,
                'subject' => 'Request for certified list of delinquent RPT accounts, CY 2025',
                'sender' => 'City Treasurer, Cotabato City',
                'document_number' => 'OCT-CBO-2026-0311',
                'date_received' => now()->toDateString(),
            ], $overrides))
            ->assertRedirect();

        return Document::latest('id')->firstOrFail();
    }

    /**
     * Edit-details body built from the document's current values, so a save
     * without $overrides changes nothing.
     */
    private function editPayload(Document $document, array $overrides = []): array
    {
        return array_merge([
            'subject' => $document->subject,
            'category_id' => $document->category_id,
            'document_number' => $document->document_number,
            'sender' => $document->sender,
            'recipient' => $document->recipient,
            'document_date' => $document->document_date?->toDateString(),
            'date_received' => $document->date_received?->toDateString(),
            'description' => $document->description,
        ], $overrides);
    }

    // ------------------------------------------------------------------
    // Edit
    // ------------------------------------------------------------------

    public function test_owning_section_staff_can_edit_and_the_change_is_recorded(): void
    {
        $clerk = $this->person('Staff', 'ctas');
        $document = $this->register($clerk);
        $code = $document->document_code;

        $this->actingAs($clerk)
            ->put(route('documents.update', $document), $this->editPayload($document, [
                'subject' => 'Request for certified list of delinquent RPT accounts, CY 2024-2025',
                'category_id' => $this->memo,
                'description' => 'Annexes to follow by email.',
            ]))
            ->assertRedirect(route('documents.show', $document) . '#history')
            ->assertSessionHasNoErrors();

        $fresh = $document->fresh();
        $this->assertSame('Request for certified list of delinquent RPT accounts, CY 2024-2025', $fresh->subject);
        $this->assertSame($fresh->subject, $fresh->title, 'Title mirrors the subject.');
        $this->assertSame($this->memo, (int) $fresh->category_id);
        $this->assertSame($code, $fresh->document_code, 'The control number never changes.');
        $this->assertSame('Incoming', $fresh->classification);

        $log = DocumentAccessLog::where('document_id', $document->id)->where('action', 'update')->sole();
        $this->assertSame($clerk->id, $log->user_id);
        $this->assertSame(['old' => 'Letter', 'new' => 'Memorandum'], $log->changes['category_id']);
        $this->assertSame('Request for certified list of delinquent RPT accounts, CY 2025', $log->changes['subject']['old']);
        $this->assertSame(['old' => null, 'new' => 'Annexes to follow by email.'], $log->changes['description']);
        $this->assertArrayNotHasKey('sender', $log->changes, 'Unchanged fields are not logged.');

        // Any viewer sees the edit history with old and new values.
        $this->actingAs($this->person('Division Head', 'assessment'))
            ->get(route('documents.show', $document))
            ->assertOk()
            ->assertSee('Edits to details')
            ->assertSee('Memorandum')
            ->assertSee('Annexes to follow by email.');
    }

    public function test_heads_above_the_owning_unit_and_admins_can_edit(): void
    {
        $clerk = $this->person('Staff', 'ctas');
        $document = $this->register($clerk);

        // Each user sets a different document number; the last (admin) value wins.
        foreach ([
            $this->person('Supervisor', 'ctas'),
            $this->person('Division Head', 'assessment'),
            $this->person('Sector Head', 'assessment'),
            $this->person('System Administrator', 'hr'),
        ] as $i => $user) {
            $this->actingAs($user)
                ->put(route('documents.update', $document), $this->editPayload($document->fresh(), ['document_number' => 'OCT-CBO-2026-031' . $i]))
                ->assertSessionHasNoErrors()
                ->assertRedirect();
        }

        $this->assertSame('OCT-CBO-2026-0313', $document->fresh()->document_number);
        $this->assertSame(4, DocumentAccessLog::where('document_id', $document->id)->where('action', 'update')->count());
    }

    public function test_viewers_outside_the_owning_unit_cannot_edit(): void
    {
        $clerk = $this->person('Staff', 'ctas');
        $document = $this->register($clerk);

        // Routed to HR: HR can view and act, but does not own it.
        $this->actingAs($clerk)->post(route('documents.routing.route', $document), [
            'target' => 'unit:' . $this->org['hr'],
            'action_requested' => 'For comment',
        ])->assertRedirect();

        $hrStaff = $this->person('Staff', 'hr');
        $this->actingAs($hrStaff)->get(route('documents.show', $document))->assertOk()->assertDontSee('Edit details');
        $this->actingAs($hrStaff)
            ->put(route('documents.update', $document), $this->editPayload($document, ['subject' => 'Changed by HR']))
            ->assertForbidden();

        // A supervisor of a sibling section cannot even view it.
        $this->actingAs($this->person('Supervisor', 'assessment'))
            ->put(route('documents.update', $document), $this->editPayload($document, ['subject' => 'Changed']))
            ->assertForbidden();

        // A member with view-only rights cannot edit.
        $this->actingAs($this->person('Reviewer', 'ctas'))
            ->put(route('documents.update', $document), $this->editPayload($document, ['subject' => 'Changed']))
            ->assertForbidden();

        $this->assertSame('Request for certified list of delinquent RPT accounts, CY 2025', $document->fresh()->subject);
        $this->assertSame(0, DocumentAccessLog::where('action', 'update')->count());
    }

    public function test_released_or_filed_documents_cannot_be_edited_even_by_an_admin(): void
    {
        $clerk = $this->person('Staff', 'ctas');
        $document = $this->register($clerk);

        $this->actingAs($clerk)
            ->post(route('documents.routing.file', $document), ['remarks' => 'ROD records cabinet 2'])
            ->assertRedirect();
        $this->assertSame('Filed', $document->fresh()->tracking_status);

        $admin = $this->person('System Administrator', 'hr');

        $this->actingAs($admin)
            ->put(route('documents.update', $document), $this->editPayload($document, ['subject' => 'Changed after filing']))
            ->assertRedirect(route('documents.show', $document))
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'Filed'));

        $this->assertSame('Request for certified list of delinquent RPT accounts, CY 2025', $document->fresh()->subject);
        $this->assertSame(0, DocumentAccessLog::where('action', 'update')->count());

        $this->actingAs($admin)->get(route('documents.show', $document))->assertOk()->assertDontSee('Edit details');
    }

    public function test_edit_validation(): void
    {
        // Errors go to the "edit" error bag so the edit dialog can show them.
        $clerk = $this->person('Staff', 'ctas');
        $document = $this->register($clerk);

        $this->actingAs($clerk)
            ->put(route('documents.update', $document), $this->editPayload($document, [
                'subject' => '',
                'sender' => '',
                'date_received' => now()->addDay()->toDateString(),
                'category_id' => 999999,
            ]))
            ->assertSessionHasErrors(['subject', 'sender', 'date_received', 'category_id'], null, 'edit');

        // Outgoing: the addressee is required, the sender is not.
        $outgoing = $this->register($clerk, ['classification' => 'Outgoing', 'recipient' => 'Municipal Assessor, Marawi City', 'sender' => null, 'date_received' => null]);

        $this->actingAs($clerk)
            ->put(route('documents.update', $outgoing), $this->editPayload($outgoing, ['recipient' => '']))
            ->assertSessionHasErrors(['recipient'], null, 'edit')
            ->assertSessionDoesntHaveErrors(['sender'], null, 'edit');

        $this->assertSame('Request for certified list of delinquent RPT accounts, CY 2025', $document->fresh()->subject);
        $this->assertSame(0, DocumentAccessLog::where('action', 'update')->count());
    }

    public function test_saving_without_changes_writes_no_history(): void
    {
        $clerk = $this->person('Staff', 'ctas');
        $document = $this->register($clerk);

        $this->actingAs($clerk)
            ->put(route('documents.update', $document), $this->editPayload($document))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $this->assertSame(0, DocumentAccessLog::where('action', 'update')->count());
    }

    // ------------------------------------------------------------------
    // Delete
    // ------------------------------------------------------------------

    public function test_owning_unit_head_can_soft_delete_a_just_logged_document(): void
    {
        $clerk = $this->person('Staff', 'ctas');
        $supervisor = $this->person('Supervisor', 'ctas');
        $document = $this->register($clerk);

        $this->actingAs($supervisor)
            ->get(route('documents.show', $document))
            ->assertSee('data-confirm-title="Delete ' . $document->document_code . '?"', false)
            ->assertDontSee('confirm(', false);

        $this->actingAs($supervisor)
            ->delete(route('documents.destroy', $document))
            ->assertRedirect(route('documents.index', ['classification' => 'Incoming']))
            ->assertSessionHas('success');

        $this->assertSoftDeleted('documents', ['id' => $document->id]);

        $log = DocumentAccessLog::where('document_id', $document->id)->where('action', 'delete')->sole();
        $this->assertSame($supervisor->id, $log->user_id);
        $this->assertSame($document->document_code, $log->changes['control_number']['old']);

        $this->actingAs($supervisor)->get(route('documents.show', $document))->assertNotFound();
        $this->actingAs($supervisor)->get(route('documents.index'))->assertDontSee($document->document_code);
    }

    public function test_members_and_outsiders_cannot_delete(): void
    {
        $clerk = $this->person('Staff', 'ctas');
        $document = $this->register($clerk);

        // The registering clerk is a member, not a head.
        $this->actingAs($clerk)->delete(route('documents.destroy', $document))->assertForbidden();
        $this->actingAs($clerk)->get(route('documents.show', $document))->assertDontSee('data-confirm-title="Delete ' . $document->document_code . '?"', false);

        // A supervisor of a sibling section.
        $this->actingAs($this->person('Supervisor', 'assessment'))->delete(route('documents.destroy', $document))->assertForbidden();

        $this->assertNotSoftDeleted('documents', ['id' => $document->id]);
    }

    public function test_routed_documents_cannot_be_deleted_even_by_an_admin(): void
    {
        $clerk = $this->person('Staff', 'ctas');
        $document = $this->register($clerk);

        $this->actingAs($clerk)->post(route('documents.routing.route', $document), [
            'target' => 'unit:' . $this->org['hr'],
            'action_requested' => 'For comment',
        ])->assertRedirect();

        foreach ([$this->person('Division Head', 'assessment'), $this->person('System Administrator', 'hr')] as $user) {
            $this->actingAs($user)
                ->delete(route('documents.destroy', $document))
                ->assertRedirect(route('documents.show', $document))
                ->assertSessionHas('error', "Documents that have been routed can't be deleted; file or return them instead.");
        }

        $this->assertNotSoftDeleted('documents', ['id' => $document->id]);
        $this->assertSame(0, DocumentAccessLog::where('action', 'delete')->count());

        $this->actingAs($this->person('Sector Head', 'assessment'))
            ->get(route('documents.show', $document))
            ->assertSee("Documents that have been routed can&#039;t be deleted", false)
            ->assertDontSee('data-confirm-title="Delete ' . $document->document_code . '?"', false);
    }

    public function test_filed_documents_cannot_be_deleted(): void
    {
        $clerk = $this->person('Staff', 'ctas');
        $document = $this->register($clerk);

        $this->actingAs($clerk)->post(route('documents.routing.file', $document), ['remarks' => 'Cabinet 2'])->assertRedirect();

        $this->actingAs($this->person('Sector Head', 'assessment'))
            ->delete(route('documents.destroy', $document))
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'Filed'));

        $this->assertNotSoftDeleted('documents', ['id' => $document->id]);
    }

    public function test_a_deleted_documents_control_number_is_never_reissued(): void
    {
        $clerk = $this->person('Staff', 'ctas');
        $head = $this->person('Division Head', 'assessment');

        $first = $this->register($clerk);
        $deletedCode = $first->document_code;

        $this->actingAs($head)->delete(route('documents.destroy', $first))->assertSessionHas('success');

        // Even with the counter reset (e.g. restored from an old backup).
        DB::table('id_sequences')->update(['last_number' => 0]);

        $second = $this->register($clerk, ['subject' => 'Second letter']);

        $this->assertNotSame($deletedCode, $second->document_code);
        $this->assertSame(1, Document::withTrashed()->where('document_code', $deletedCode)->count());
    }

    public function test_an_owning_unit_head_without_documents_delete_cannot_delete(): void
    {
        // Take documents.delete off the Supervisor role only.
        DB::table('permission_role')
            ->where('role_id', DB::table('roles')->where('name', 'Supervisor')->value('id'))
            ->where('permission_id', DB::table('permissions')->where('name', 'documents.delete')->value('id'))
            ->delete();

        $clerk = $this->person('Staff', 'ctas');
        $supervisor = $this->person('Supervisor', 'ctas');
        $document = $this->register($clerk);

        $this->actingAs($supervisor)
            ->get(route('documents.show', $document))
            ->assertOk()
            ->assertDontSee('data-confirm-title="Delete ' . $document->document_code . '?"', false);

        $this->actingAs($supervisor)->delete(route('documents.destroy', $document))->assertForbidden();
        $this->assertNotSoftDeleted('documents', ['id' => $document->id]);

        // The Division Head above the section still holds it.
        $this->actingAs($this->person('Division Head', 'assessment'))
            ->delete(route('documents.destroy', $document))
            ->assertSessionHas('success');
        $this->assertSoftDeleted('documents', ['id' => $document->id]);
    }

    public function test_logbook_subject_is_the_row_link_and_control_number_is_copyable_text(): void
    {
        $clerk = $this->person('Staff', 'ctas');
        $document = $this->register($clerk);

        $this->actingAs($clerk)
            ->get(route('documents.index', ['classification' => 'Incoming']))
            ->assertOk()
            // The subject (the title) opens the document.
            ->assertSee('<a href="' . route('documents.show', $document) . '" class="doc-subject">' . e($document->displaySubject()) . '</a>', false)
            // The control number is plain text with a copy button, not a link.
            ->assertSee('<span class="x-control-no doc-control-no"><span class="x-control-no__value">' . $document->document_code . '</span>', false)
            ->assertSee('data-copy-value="' . $document->document_code . '"', false)
            ->assertDontSee('class="x-control-no__value">' . $document->document_code . '</a>', false)
            ->assertDontSee('doc-row-control', false);
    }
}
