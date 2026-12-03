<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\User;
use App\Notifications\DocumentReturned;
use App\Notifications\DocumentRouted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * DocumentRouted / DocumentReturned: who is told when a document is routed
 * or returned, what is stored, and where the notification leads.
 *
 * Builds its own fixtures (not ReportTestCase): the roles below, ROS > ROD
 * with the Assessment and CTAS sections, and a Letter category. Documents
 * are registered and routed through the real routes.
 */
class DocumentRoutingNotificationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Roles created in setUp with their document permissions. Reviewer holds
     * none, so it stands for "cannot open documents".
     */
    private const ROLE_PERMISSIONS = [
        'System Administrator' => [],
        'Division Head' => ['documents.view', 'documents.create', 'documents.update'],
        'Supervisor' => ['documents.view', 'documents.create', 'documents.update'],
        'Staff' => ['documents.view', 'documents.create'],
        'Reviewer' => [],
    ];

    /** Ids keyed 'ros' (sector), 'rod' (division), 'assessment' and 'ctas' (sections). */
    private array $org = [];

    /** Document category id of "Letter". */
    private int $categoryId;

    /**
     * Creates the roles, ROS > ROD with two sections, and the category.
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
        $rod = DB::table('divisions')->insertGetId(['office_id' => $ros, 'name' => 'Revenue Operations Division', 'code' => 'ROD', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);

        $unit = fn ($name) => DB::table('organizational_units')->insertGetId(['division_id' => $rod, 'name' => $name, 'unit_type' => 'Section', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);

        $this->org = [
            'ros' => $ros,
            'rod' => $rod,
            'assessment' => $unit('Assessment Section'),
            'ctas' => $unit('Collection and Taxpayer Assistance Section'),
        ];

        $this->categoryId = DB::table('document_categories')->insertGetId(['name' => 'Letter', 'is_active' => true]);
    }

    /**
     * A ROD user with $role in the section $unitKey, or at division level
     * when $unitKey is null.
     */
    private function person(string $role, ?string $unitKey, bool $active = true): User
    {
        $unitId = $unitKey ? $this->org[$unitKey] : null;

        $user = User::factory()->create([
            'office_id' => $this->org['ros'],
            'division_id' => $this->org['rod'],
            'organizational_unit_id' => $unitId,
            'is_active' => $active,
        ]);

        $user->roles()->attach(DB::table('roles')->where('name', $role)->value('id'));

        return $user;
    }

    /**
     * Registers an incoming letter as $user through documents.store and
     * returns the newest document.
     */
    private function register(User $user): Document
    {
        $this->actingAs($user)->post(route('documents.store'), [
            'form' => 'register',
            'classification' => 'Incoming',
            'category_id' => $this->categoryId,
            'subject' => 'Request for certified list of delinquent RPT accounts, CY 2025',
            'sender' => 'City Treasurer, Cotabato City',
        ])->assertRedirect();

        return Document::latest('id')->firstOrFail();
    }

    public function test_routing_to_a_section_tells_its_members_who_can_open_the_document(): void
    {
        Notification::fake();

        $clerk = $this->person('Staff', 'ctas');
        $ctasColleague = $this->person('Staff', 'ctas');
        $assessor = $this->person('Staff', 'assessment');
        $assessmentSupervisor = $this->person('Supervisor', 'assessment');
        $inactive = $this->person('Staff', 'assessment', active: false);
        $noPermission = $this->person('Reviewer', 'assessment');
        $document = $this->register($clerk);

        $this->actingAs($clerk)->post(route('documents.routing.route', $document), [
            'form' => 'route',
            'target' => 'unit:' . $this->org['assessment'],
            'action_requested' => 'For comment',
            'remarks' => 'Please confirm the assessed values.',
        ])->assertRedirect(route('documents.show', $document) . '#routing');

        Notification::assertSentTo([$assessor, $assessmentSupervisor], DocumentRouted::class, function (DocumentRouted $n, array $channels, User $notifiable) use ($document, $clerk) {
            $data = $n->toDatabase($notifiable);

            return $data['type'] === 'document_routed'
                && $data['document_id'] === $document->id
                && $data['control_no'] === $document->document_code
                && $data['to_type'] === 'unit'
                && $data['to_label'] === 'Assessment Section'
                && $data['from_label'] === 'Collection and Taxpayer Assistance Section'
                && $data['sender_name'] === $clerk->name
                && $data['action_requested'] === 'For comment'
                && $data['remarks'] === 'Please confirm the assessed values.'
                && str_contains($data['message'], 'routed ' . $document->document_code . ' to Assessment Section for comment')
                && ! array_key_exists('url', $data)
                && $channels === ['database'];
        });

        // Not the sender, not the sending section, not inactive people, not
        // people who cannot open documents.
        Notification::assertNotSentTo([$clerk, $ctasColleague, $inactive, $noPermission], DocumentRouted::class);
    }

    public function test_routing_to_a_person_tells_only_that_person(): void
    {
        Notification::fake();

        $clerk = $this->person('Staff', 'ctas');
        $assessor = $this->person('Staff', 'assessment');
        $otherAssessor = $this->person('Staff', 'assessment');
        $document = $this->register($clerk);

        $this->actingAs($clerk)->post(route('documents.routing.route', $document), [
            'form' => 'route',
            'target' => 'user:' . $assessor->id,
            'action_requested' => 'For signature',
        ])->assertRedirect();

        Notification::assertSentTo($assessor, DocumentRouted::class, fn (DocumentRouted $n) => $n->toType === 'user');
        Notification::assertNotSentTo([$otherAssessor, $clerk], DocumentRouted::class);
    }

    public function test_routing_to_a_division_tells_its_head_and_division_level_staff(): void
    {
        Notification::fake();

        $clerk = $this->person('Staff', 'ctas');
        $divisionHead = $this->person('Division Head', null);
        $divisionClerk = $this->person('Staff', null);
        $sectionStaff = $this->person('Staff', 'assessment');
        $document = $this->register($clerk);

        $this->actingAs($clerk)->post(route('documents.routing.route', $document), [
            'form' => 'route',
            'target' => 'division:' . $this->org['rod'],
            'action_requested' => 'For action',
        ])->assertRedirect();

        Notification::assertSentTo([$divisionHead, $divisionClerk], DocumentRouted::class);
        Notification::assertNotSentTo($sectionStaff, DocumentRouted::class);
    }

    public function test_returning_tells_the_previous_holder_with_the_reason(): void
    {
        Notification::fake();

        $clerk = $this->person('Staff', 'ctas');
        $ctasColleague = $this->person('Staff', 'ctas');
        $assessor = $this->person('Staff', 'assessment');
        $document = $this->register($clerk);

        $this->actingAs($clerk)->post(route('documents.routing.route', $document), [
            'form' => 'route',
            'target' => 'unit:' . $this->org['assessment'],
            'action_requested' => 'For action',
        ])->assertRedirect();

        // The assessor receives it, then returns it to CTAS.
        $this->actingAs($assessor)->post(route('documents.routing.receive', $document))->assertRedirect();

        $this->actingAs($assessor)->post(route('documents.routing.return', $document), [
            'form' => 'return',
            'remarks' => 'Wrong unit; amusement tax is handled by CTAS.',
        ])->assertRedirect();

        Notification::assertSentTo([$clerk, $ctasColleague], DocumentReturned::class, function (DocumentReturned $n, array $channels, User $notifiable) use ($document) {
            $data = $n->toDatabase($notifiable);

            return $data['type'] === 'document_returned'
                && $data['document_id'] === $document->id
                && $data['to_label'] === 'Collection and Taxpayer Assistance Section'
                && $data['from_label'] === 'Assessment Section'
                && $data['remarks'] === 'Wrong unit; amusement tax is handled by CTAS.'
                && ! array_key_exists('url', $data);
        });

        Notification::assertNotSentTo($assessor, DocumentReturned::class);
    }

    public function test_an_illegal_action_sends_nothing(): void
    {
        Notification::fake();

        $clerk = $this->person('Staff', 'ctas');
        $this->person('Staff', 'assessment');
        $document = $this->register($clerk);

        // Hop 1 cannot be returned (there is no earlier holder).
        $this->actingAs($clerk)->post(route('documents.routing.return', $document), [
            'form' => 'return',
            'remarks' => 'Testing',
        ])->assertStatus(422);

        Notification::assertNothingSent();
    }

    public function test_both_notifications_are_queued_on_the_database_channel(): void
    {
        $clerk = $this->person('Staff', 'ctas');
        $document = $this->register($clerk);

        $routed = new DocumentRouted($document, 'unit', 'Assessment Section', null, 'A. Clerk', 'For action');
        $returned = new DocumentReturned($document, 'unit', 'Assessment Section', null, 'A. Clerk', 'Wrong unit');

        $this->assertInstanceOf(ShouldQueue::class, $routed);
        $this->assertInstanceOf(ShouldQueue::class, $returned);
        $this->assertSame(['database'], $routed->via($clerk));
        $this->assertSame(['database'], $returned->via($clerk));
    }

    public function test_the_stored_notification_opens_the_document_and_is_marked_read(): void
    {
        // No Notification::fake(): the queue is sync in tests, so the notification is really stored.
        $clerk = $this->person('Staff', 'ctas');
        $assessor = $this->person('Staff', 'assessment');
        $document = $this->register($clerk);

        $this->actingAs($clerk)->post(route('documents.routing.route', $document), [
            'form' => 'route',
            'target' => 'unit:' . $this->org['assessment'],
            'action_requested' => 'For information',
        ])->assertRedirect();

        $notification = $assessor->notifications()->sole();
        $this->assertNull($notification->read_at);
        $this->assertSame($document->id, $notification->data['document_id']);

        // Listed with a readable title, linked through notifications.open.
        $this->actingAs($assessor)->get(route('notifications.index'))
            ->assertOk()
            ->assertSee('Document routed to Assessment Section')
            ->assertSee('href="' . route('notifications.open', $notification->id) . '"', false)
            ->assertSee($document->document_code);

        $this->actingAs($assessor)->get(route('notifications.open', $notification->id))
            ->assertRedirect(route('documents.show', $document));

        $this->assertNotNull($notification->fresh()->read_at);

        $this->actingAs($assessor)->get(route('documents.show', $document))->assertOk();
    }
}
