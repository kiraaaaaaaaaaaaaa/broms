<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\Task;
use App\Models\User;
use App\Notifications\NotificationPresenter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Notifications page and NotificationController@open: URLs are built at
 * render time from the stored ids (legacy absolute URLs keep only their
 * path), titles are readable, the unread filter, Mark all read and the
 * empty states.
 *
 * Fixtures: none seeded. Notification rows are inserted directly by
 * notify(); tasks, documents and users are created per test.
 */
class NotificationCenterTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Inserts a raw notifications row for $user, bypassing the Notification
     * classes, so tests can store legacy payloads (absolute URLs, odd types).
     * Returns the new notification id.
     */
    private function notify(User $user, array $data, bool $read = false, ?string $at = null): string
    {
        $id = (string) Str::uuid();

        DB::table('notifications')->insert([
            'id' => $id,
            'type' => 'App\\Notifications\\Legacy',
            'notifiable_type' => User::class,
            'notifiable_id' => $user->id,
            'data' => json_encode($data),
            'read_at' => $read ? now() : null,
            'created_at' => $at ?? now(),
            'updated_at' => $at ?? now(),
        ]);

        return $id;
    }

    /**
     * Creates a Pending task (creating the Pending status if no seeder ran)
     * assigned to $assignee and created by $creator, or by the assignee.
     */
    private function task(User $assignee, ?User $creator = null): Task
    {
        $statusId = DB::table('task_statuses')->where('name', 'Pending')->value('id')
            ?? DB::table('task_statuses')->insertGetId(['name' => 'Pending', 'sort_order' => 1, 'is_active' => true, 'is_terminal' => false]);

        return Task::create([
            'pap_id' => 1,
            'title' => 'Prepare tax map',
            'assigned_to' => $assignee->id,
            'created_by' => ($creator ?? $assignee)->id,
            'status_id' => $statusId,
            'priority' => 'Normal',
        ]);
    }

    /** A user whose role can view documents (documents.view). */
    private function documentReader(): User
    {
        $roleId = DB::table('roles')->insertGetId(['name' => 'Staff', 'is_system' => false, 'created_at' => now(), 'updated_at' => now()]);
        $permissionId = DB::table('permissions')->insertGetId(['name' => 'documents.view', 'module' => 'Documents', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('permission_role')->insert(['permission_id' => $permissionId, 'role_id' => $roleId]);

        $user = User::factory()->create();
        $user->roles()->attach($roleId);

        return $user;
    }

    /**
     * Creates a minimal Incoming document uploaded by $uploader.
     */
    private function document(User $uploader): Document
    {
        return Document::forceCreate([
            'title' => 'Letter from the City Treasurer',
            'subject' => 'Letter from the City Treasurer',
            'classification' => 'Incoming',
            'uploaded_by' => $uploader->id,
        ]);
    }

    /**
     * Returns the HTML of the page's own notifications list (ol.ntf-list), so
     * assertions ignore the topbar dropdown, which also lists notifications.
     */
    private function pageList(string $html): string
    {
        $start = strpos($html, 'class="ntf-list"');
        $this->assertNotFalse($start, 'The notifications list is not on the page.');

        return substr($html, $start, strpos($html, '</ol>', $start) - $start);
    }

    public function test_open_builds_the_task_url_from_the_id_and_marks_it_read(): void
    {
        $user = User::factory()->create();
        $task = $this->task($user);

        // An old row: absolute URL on another host, plus the task id.
        $id = $this->notify($user, [
            'type' => 'task_assigned',
            'task_id' => $task->id,
            'task_title' => 'Prepare tax map',
            'message' => 'Ana assigned a task to you.',
            'url' => 'http://localhost:8000/tasks/' . $task->id,
        ]);

        $this->actingAs($user)
            ->get(route('notifications.open', $id))
            ->assertRedirect(route('tasks.show', $task->id));

        $this->assertNotNull(DB::table('notifications')->where('id', $id)->value('read_at'));
    }

    public function test_open_builds_the_document_url_from_the_id(): void
    {
        $user = $this->documentReader();
        $document = $this->document($user);

        $id = $this->notify($user, ['type' => 'document_routed', 'document_id' => $document->id, 'control_no' => 'I-2026-11-0007']);

        $this->actingAs($user)
            ->get(route('notifications.open', $id))
            ->assertRedirect(route('documents.show', $document->id));
    }

    public function test_open_on_a_deleted_task_goes_back_to_the_list_with_a_message(): void
    {
        $user = User::factory()->create();
        $task = $this->task($user);
        $id = $this->notify($user, ['type' => 'task_assigned', 'task_id' => $task->id, 'task_title' => 'Prepare tax map']);

        $task->delete();
        $this->assertSoftDeleted('tasks', ['id' => $task->id]);

        $this->actingAs($user)
            ->get(route('notifications.open', $id))
            ->assertRedirect(route('notifications.index'))
            ->assertSessionHas('error', 'That task was deleted or is no longer assigned to you.');

        // Still marked read, so it stops showing as unread.
        $this->assertNotNull(DB::table('notifications')->where('id', $id)->value('read_at'));
    }

    /**
     * The notification's owner is no longer the task's assignee or creator.
     */
    public function test_open_on_a_task_reassigned_away_goes_back_to_the_list(): void
    {
        $previous = User::factory()->create();
        $creator = User::factory()->create();
        $task = $this->task(User::factory()->create(), $creator);
        $id = $this->notify($previous, ['type' => 'task_assigned', 'task_id' => $task->id]);

        $this->actingAs($previous)
            ->get(route('notifications.open', $id))
            ->assertRedirect(route('notifications.index'))
            ->assertSessionHas('error');
    }

    public function test_open_on_a_deleted_or_unshared_document_goes_back_to_the_list(): void
    {
        $user = $this->documentReader();

        $deleted = $this->document($user);
        $deletedId = $this->notify($user, ['type' => 'document_routed', 'document_id' => $deleted->id]);
        $deleted->delete();

        $this->actingAs($user)
            ->get(route('notifications.open', $deletedId))
            ->assertRedirect(route('notifications.index'))
            ->assertSessionHas('error', 'That document was deleted or is no longer shared with you.');

        // Someone else's document, never routed to this user.
        $other = $this->document(User::factory()->create());
        $otherId = $this->notify($user, ['type' => 'document_returned', 'document_id' => $other->id]);

        $this->actingAs($user)
            ->get(route('notifications.open', $otherId))
            ->assertRedirect(route('notifications.index'))
            ->assertSessionHas('error');
    }

    public function test_a_legacy_absolute_url_keeps_only_its_path(): void
    {
        $user = User::factory()->create();

        $id = $this->notify($user, ['message' => 'Old', 'url' => 'http://localhost:8000/tasks/5?tab=reviews#comments']);

        $this->actingAs($user)
            ->get(route('notifications.open', $id))
            ->assertRedirect(url('/tasks/5?tab=reviews#comments'));
    }

    public function test_a_stored_url_never_leads_off_site(): void
    {
        $this->assertSame('/phish', NotificationPresenter::legacyPath('https://evil.example/phish'));
        // A protocol-relative URL keeps only its path, on this host.
        $this->assertSame('/phish', NotificationPresenter::legacyPath('//evil.example/phish'));
        $this->assertNull(NotificationPresenter::legacyPath('http://localhost//evil.example/phish'));
        $this->assertNull(NotificationPresenter::legacyPath('javascript:alert(1)'));
        $this->assertNull(NotificationPresenter::legacyPath('/\\evil.example'));
        $this->assertNull(NotificationPresenter::legacyPath(null));

        $user = User::factory()->create();
        $id = $this->notify($user, ['message' => 'Odd', 'url' => 'javascript:alert(1)']);

        $this->actingAs($user)
            ->get(route('notifications.open', $id))
            ->assertRedirect(route('notifications.index'));
    }

    /**
     * Opening or marking another user's notification is forbidden and leaves it unread.
     */
    public function test_someone_elses_notification_cannot_be_opened_or_marked(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $id = $this->notify($owner, ['type' => 'task_assigned', 'task_id' => 1]);

        $this->actingAs($other)->get(route('notifications.open', $id))->assertForbidden();
        $this->actingAs($other)->patch(route('notifications.read', $id))->assertForbidden();

        $this->assertNull(DB::table('notifications')->where('id', $id)->value('read_at'));
    }

    public function test_list_shows_readable_titles_and_links_through_open(): void
    {
        $user = User::factory()->create();

        $types = [
            'task_assigned' => 'Task assigned to you',
            'task_reassigned' => 'Task reassigned to you',
            'task_returned' => 'Task returned for revision',
            'task_submitted_for_review' => 'Task waiting on your review',
            'task_overdue' => 'Your task is overdue',
            'task_overdue_supervisor' => 'Staff task overdue',
        ];

        $ids = [];
        foreach (array_keys($types) as $i => $type) {
            $ids[$type] = $this->notify($user, [
                'type' => $type,
                'task_id' => $i + 1,
                'task_title' => 'Task ' . $i,
                'control_no' => sprintf('TSK-2026-%04d', $i + 1),
                'message' => 'Message ' . $i,
            ], at: now()->subMinutes($i)->toDateTimeString());
        }

        $ids['document_returned'] = $this->notify($user, [
            'type' => 'document_returned',
            'document_id' => 3,
            'control_no' => 'I-2026-11-0003',
            'subject' => 'Letter from the City Treasurer',
            'to_type' => 'user',
            'to_label' => $user->name,
            'remarks' => 'Wrong unit.',
            'message' => 'Returned.',
        ]);

        $response = $this->actingAs($user)->get(route('notifications.index'))->assertOk();

        foreach ($types as $type => $title) {
            $response->assertSee($title)
                ->assertSee('href="' . route('notifications.open', $ids[$type]) . '"', false);
        }

        $response->assertSee('Document returned to you')
            ->assertSee('I-2026-11-0003')
            ->assertSee('Wrong unit.')
            ->assertSee('Mark all read')
            ->assertDontSee('System Notification')
            ->assertDontSee('View Task')
            // No stored absolute URL is printed.
            ->assertDontSee('localhost:8000/tasks', false);
    }

    public function test_unread_filter_and_mark_all_read(): void
    {
        $user = User::factory()->create();
        $unread = $this->notify($user, ['type' => 'task_assigned', 'task_id' => 1, 'task_title' => 'Unread task']);
        $read = $this->notify($user, ['type' => 'task_returned', 'task_id' => 2, 'task_title' => 'Read task'], read: true);

        $html = $this->actingAs($user)->get(route('notifications.index', ['filter' => 'unread']))
            ->assertOk()
            ->assertSee('Unread notifications')
            ->assertSee('aria-current="page"', false)
            ->getContent();

        // The page list (the topbar dropdown also lists recent ones).
        $list = $this->pageList($html);
        $this->assertStringContainsString(route('notifications.open', $unread), $list);
        $this->assertStringNotContainsString(route('notifications.open', $read), $list);

        $this->actingAs($user)
            ->from(route('notifications.index', ['filter' => 'unread']))
            ->patch(route('notifications.markAllAsRead'))
            ->assertRedirect(route('notifications.index', ['filter' => 'unread']))
            ->assertSessionHas('success', '1 notification marked as read.');

        $this->assertSame(0, $user->unreadNotifications()->count());

        $this->actingAs($user)->get(route('notifications.index', ['filter' => 'unread']))
            ->assertOk()
            ->assertSee('No unread notifications')
            ->assertSee('Show all notifications')
            ->assertDontSee('Mark all read');
    }

    public function test_empty_list_uses_the_empty_state(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('notifications.index'))
            ->assertOk()
            ->assertSee('No notifications yet')
            ->assertSee('x-empty', false);
    }

    public function test_an_unknown_filter_falls_back_to_all(): void
    {
        $user = User::factory()->create();
        $read = $this->notify($user, ['type' => 'task_assigned', 'task_id' => 1], read: true);

        $this->actingAs($user)->get(route('notifications.index', ['filter' => 'bogus']))
            ->assertOk()
            ->assertSee('All notifications')
            ->assertSee(route('notifications.open', $read), false);
    }

    /**
     * Every task notification class stores ids only; the presenter builds the URL and title.
     */
    public function test_task_notifications_no_longer_store_an_absolute_url(): void
    {
        $assignee = User::factory()->create();
        $statusId = DB::table('task_statuses')->where('name', 'Pending')->value('id')
            ?? DB::table('task_statuses')->insertGetId(['name' => 'Pending', 'sort_order' => 1, 'is_active' => true, 'is_terminal' => false]);

        $task = \App\Models\Task::create([
            'pap_id' => 1,
            'title' => 'Prepare collection report',
            'assigned_to' => $assignee->id,
            'created_by' => $assignee->id,
            'status_id' => $statusId,
            'priority' => 'Normal',
        ]);

        foreach ([
            new \App\Notifications\TaskAssigned($task, 'Ana'),
            new \App\Notifications\TaskReassigned($task, 'Ben', 'Cy', 'Ana'),
            new \App\Notifications\TaskReturnedToAssignee($task, 'Ana', 'Fix totals'),
            new \App\Notifications\TaskSubmittedForReview($task, 'Ana'),
            new \App\Notifications\TaskOverdueReminder($task, 2),
        ] as $notification) {
            $data = $notification->toDatabase($assignee);

            $this->assertArrayNotHasKey('url', $data, $notification::class);
            $this->assertSame($task->id, $data['task_id']);
            $this->assertSame(route('tasks.show', $task->id), NotificationPresenter::url($data));
            $this->assertNotSame('Notification', NotificationPresenter::title($data));
        }
    }
}
