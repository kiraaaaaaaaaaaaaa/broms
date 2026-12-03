<?php

namespace Tests\Feature;

use App\Models\PersonalTodo;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * My Work page (/my-work): personal to-dos and notes (create, edit, toggle,
 * delete / restore, board reorder, owner-only access), the task board moves
 * (drag to start, "For review" opens the task page, illegal moves refused),
 * task and document link chips, and the page header.
 *
 * Builds its own minimal fixtures (not ReportTestCase): the task statuses
 * and factory users; no roles unless a test adds one.
 */
class MyWorkTest extends TestCase
{
    use RefreshDatabase;

    /** Task statuses ensured in setUp, in sort order. */
    private const STATUSES = ['Pending', 'In Progress', 'For Review', 'For Revision', 'Completed', 'On Hold', 'Cancelled'];

    /**
     * Ensures the task statuses exist (Completed and Cancelled terminal).
     */
    protected function setUp(): void
    {
        parent::setUp();

        foreach (self::STATUSES as $i => $name) {
            // Some migrations already seed the statuses; keep this idempotent.
            DB::table('task_statuses')->updateOrInsert(['name' => $name], [
                'sort_order' => $i + 1,
                'is_active' => true,
                'is_terminal' => in_array($name, ['Completed', 'Cancelled'], true),
            ]);
        }
    }

    /**
     * A task due in two days, created by and assigned to $assignee, with a
     * task_assignments row unless $assignment is false. pap_id 1 is a
     * placeholder: no PAP record is created in this test class.
     */
    private function makeTask(User $assignee, string $status, bool $assignment = true): Task
    {
        $task = Task::create([
            'pap_id' => 1,
            'title' => 'Prepare collection report',
            'assigned_to' => $assignee->id,
            'created_by' => $assignee->id,
            'status_id' => DB::table('task_statuses')->where('name', $status)->value('id'),
            'priority' => 'Normal',
            'due_date' => now()->addDays(2)->toDateString(),
        ]);

        if ($assignment) {
            DB::table('task_assignments')->insert([
                'task_id' => $task->id,
                'user_id' => $assignee->id,
                'assignment_role' => 'Assignee',
            ]);
        }

        return $task;
    }

    public function test_owner_can_create_update_toggle_delete_and_restore(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->postJson(route('my-work.items.store'), ['body' => 'Call the Cotabato field office', 'due_date' => now()->toDateString()])
            ->assertCreated()
            ->assertJsonPath('item.body', 'Call the Cotabato field office');

        $item = PersonalTodo::firstOrFail();
        $this->assertSame($user->id, $item->user_id);
        $this->assertSame('todo', $item->type);

        $this->actingAs($user)
            ->patchJson(route('my-work.items.update', $item), ['body' => 'Call the field office at 2 PM'])
            ->assertOk()
            ->assertJsonPath('item.body', 'Call the field office at 2 PM');

        $this->actingAs($user)
            ->patchJson(route('my-work.items.toggle', $item))
            ->assertOk()
            ->assertJsonPath('item.status', 'done');
        $this->assertNotNull($item->fresh()->done_at);

        $this->actingAs($user)
            ->deleteJson(route('my-work.items.destroy', $item))
            ->assertOk();
        $this->assertSoftDeleted('personal_todos', ['id' => $item->id]);

        $this->actingAs($user)
            ->postJson(route('my-work.items.restore', $item->id))
            ->assertOk();
        $this->assertNotSoftDeleted('personal_todos', ['id' => $item->id]);
    }

    // A new note gets the default "manila" colour; reorder sets positions and moves the cards to the target column.
    public function test_owner_can_add_note_and_reorder_board(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->postJson(route('my-work.items.store'), ['type' => 'note', 'body' => 'OR numbers 4411-4420 missing'])
            ->assertCreated()
            ->assertJsonPath('item.color', 'manila');

        $a = PersonalTodo::create(['user_id' => $user->id, 'body' => 'A']);
        $b = PersonalTodo::create(['user_id' => $user->id, 'body' => 'B']);

        $this->actingAs($user)
            ->postJson(route('my-work.reorder'), ['ids' => [$b->id, $a->id], 'status' => 'in_progress'])
            ->assertOk();

        $this->assertSame(0, $b->fresh()->position);
        $this->assertSame('in_progress', $a->fresh()->status);
    }

    public function test_page_renders_for_owner(): void
    {
        $user = User::factory()->create();
        PersonalTodo::create(['user_id' => $user->id, 'body' => 'Check the deposit slip']);
        PersonalTodo::create(['user_id' => $user->id, 'type' => 'note', 'body' => 'Reviewer prefers PDF', 'color' => 'sage']);
        $this->makeTask($user, 'For Revision');

        $this->actingAs($user)
            ->get(route('my-work.index'))
            ->assertOk()
            ->assertSee('Check the deposit slip')
            ->assertSee('Returned to me')
            ->assertSee('Personal note. Not part of the official record.');
    }

    public function test_other_user_gets_403(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $item = PersonalTodo::create(['user_id' => $owner->id, 'body' => 'Private']);

        $this->actingAs($other)->patchJson(route('my-work.items.update', $item), ['body' => 'x'])->assertForbidden();
        $this->actingAs($other)->patchJson(route('my-work.items.toggle', $item))->assertForbidden();
        $this->actingAs($other)->deleteJson(route('my-work.items.destroy', $item))->assertForbidden();
        $this->actingAs($other)->postJson(route('my-work.reorder'), ['ids' => [$item->id]])->assertForbidden();

        $item->delete();
        $this->actingAs($other)->postJson(route('my-work.items.restore', $item->id))->assertForbidden();

        $this->assertSame('Private', $item->fresh()->body);
    }

    public function test_pending_task_can_be_started_by_drag(): void
    {
        $user = User::factory()->create();
        $task = $this->makeTask($user, 'Pending');

        $this->actingAs($user)
            ->postJson(route('my-work.tasks.move', $task), ['to' => 'in_progress'])
            ->assertOk()
            ->assertJsonPath('action', 'moved');

        $this->assertSame('In Progress', $task->fresh()->status->name);
    }

    // Forwarding for review needs the task page's form, so the move answers "open" and leaves the status unchanged.
    public function test_for_review_drop_opens_task_page(): void
    {
        $user = User::factory()->create();
        $task = $this->makeTask($user, 'In Progress');

        $this->actingAs($user)
            ->postJson(route('my-work.tasks.move', $task), ['to' => 'for_review'])
            ->assertOk()
            ->assertJsonPath('action', 'open');

        $this->assertSame('In Progress', $task->fresh()->status->name);
    }

    public function test_illegal_task_move_returns_422(): void
    {
        // An In Progress task cannot be dragged straight to Done or back to the open column.
        $user = User::factory()->create();
        $task = $this->makeTask($user, 'In Progress');

        $this->actingAs($user)
            ->postJson(route('my-work.tasks.move', $task), ['to' => 'done'])
            ->assertStatus(422)
            ->assertJsonPath('ok', false);

        $this->actingAs($user)
            ->postJson(route('my-work.tasks.move', $task), ['to' => 'open'])
            ->assertStatus(422);

        $this->assertSame('In Progress', $task->fresh()->status->name);
    }

    public function test_linking_a_task_not_assigned_to_you_is_rejected(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $mine = $this->makeTask($user, 'In Progress');
        $theirs = $this->makeTask($other, 'In Progress');
        $note = PersonalTodo::create(['user_id' => $user->id, 'type' => 'note', 'body' => 'Check figures']);

        $this->actingAs($user)
            ->patchJson(route('my-work.items.update', $note), ['task_id' => $theirs->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors('task_id');

        $this->actingAs($user)
            ->postJson(route('my-work.items.store'), ['body' => 'Follow up', 'task_id' => $theirs->id])
            ->assertStatus(422);

        $this->actingAs($user)
            ->patchJson(route('my-work.items.update', $note), ['task_id' => $mine->id])
            ->assertOk();

        $this->assertSame($mine->id, $note->fresh()->task_id);
    }

    // A For Review task past its due date is shown under "With reviewers", not counted as overdue.
    public function test_for_review_tasks_are_not_counted_as_overdue(): void
    {
        $user = User::factory()->create();
        $task = $this->makeTask($user, 'For Review');
        $task->forceFill(['due_date' => now()->subDays(5)->toDateString()])->save();

        $this->actingAs($user)
            ->get(route('my-work.index'))
            ->assertOk()
            ->assertSee('With reviewers')
            ->assertViewHas('mw', fn ($mw) => $mw['counts']['overdue'] === 0 && $mw['withReviewers']->count() === 1);
    }

    public function test_task_chip_links_only_when_the_task_can_be_opened(): void
    {
        $user = User::factory()->create();
        $creator = User::factory()->create();
        $newAssignee = User::factory()->create();

        $open = $this->makeTask($user, 'In Progress');
        $gone = $this->makeTask($user, 'In Progress');

        PersonalTodo::create(['user_id' => $user->id, 'body' => 'Check open task', 'task_id' => $open->id]);
        PersonalTodo::create(['user_id' => $user->id, 'body' => 'Check reassigned task', 'task_id' => $gone->id]);

        // Reassigned away: the user no longer created, holds or reviews it.
        $gone->forceFill(['created_by' => $creator->id, 'assigned_to' => $newAssignee->id])->save();
        DB::table('task_assignments')->where('task_id', $gone->id)->delete();

        $html = $this->actingAs($user)->get(route('my-work.index', ['view' => 'todo']))->assertOk()->getContent();

        $this->assertStringContainsString('href="' . route('tasks.show', $open->id) . '" class="mw-chip"', $html);
        $this->assertStringNotContainsString('href="' . route('tasks.show', $gone->id) . '"', $html);
        $this->assertStringContainsString('mw-chip--locked', $html);
        $this->assertStringContainsString('No access', $html);
    }

    public function test_document_chip_falls_back_to_the_logbook_with_its_classification(): void
    {
        // A Staff role with documents.view only, so the user can open the logbook but not this document.
        $roleId = DB::table('roles')->insertGetId(['name' => 'Staff', 'is_system' => false, 'created_at' => now(), 'updated_at' => now()]);
        $permissionId = DB::table('permissions')->where('name', 'documents.view')->value('id')
            ?? DB::table('permissions')->insertGetId(['name' => 'documents.view', 'module' => 'Documents', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('permission_role')->insert(['permission_id' => $permissionId, 'role_id' => $roleId]);

        $user = User::factory()->create();
        $user->roles()->attach($roleId);
        $owner = User::factory()->create();

        // A document the user can no longer see (not theirs, not their unit).
        $documentId = DB::table('documents')->insertGetId([
            'title' => 'Memo to the municipal assessors',
            'subject' => 'Memo to the municipal assessors',
            'classification' => 'Outgoing',
            'document_code' => 'O-2026-11-0004',
            'uploaded_by' => $owner->id,
            'tracking_status' => 'Received',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        PersonalTodo::create(['user_id' => $user->id, 'body' => 'Follow up the memo', 'document_id' => $documentId]);

        $this->actingAs($user)
            ->get(route('my-work.index', ['view' => 'todo']))
            ->assertOk()
            ->assertSee('href="' . e(route('documents.index', ['classification' => 'Outgoing', 'search' => 'O-2026-11-0004'])) . '"', false)
            ->assertDontSee('href="' . route('documents.show', $documentId) . '"', false);
    }

    public function test_page_uses_the_shared_page_header_and_solid_icons(): void
    {
        $user = User::factory()->create();
        PersonalTodo::create(['user_id' => $user->id, 'body' => 'Check the deposit slip']);
        PersonalTodo::create(['user_id' => $user->id, 'type' => 'note', 'body' => 'Reviewer prefers PDF']);
        $this->makeTask($user, 'In Progress');

        $this->actingAs($user)
            ->get(route('my-work.index'))
            ->assertOk()
            ->assertSee('class="x-page-header mw-header"', false)
            ->assertSee('Tasks, to-dos and notes')
            ->assertDontSee('fa-regular', false);
    }

    public function test_task_move_by_non_assignee_is_forbidden(): void
    {
        $assignee = User::factory()->create();
        $other = User::factory()->create();
        $task = $this->makeTask($assignee, 'Pending');

        $this->actingAs($other)
            ->postJson(route('my-work.tasks.move', $task), ['to' => 'in_progress'])
            ->assertForbidden();
    }
}
