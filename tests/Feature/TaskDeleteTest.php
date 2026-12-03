<?php

namespace Tests\Feature;

use App\Models\GoogleDriveSetting;
use App\Models\Task;
use App\Models\TaskAttachment;
use App\Models\TaskRouting;
use App\Models\User;
use App\Services\GoogleDriveService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

/**
 * Task deletion: soft delete by creators holding tasks.delete (Drive files
 * kept), the admin-only permanent delete that trashes Drive files and
 * removes local uploads, Drive failures or a missing Drive connection never
 * blocking it, and the admin deleted-tasks list and restore.
 *
 * Fixtures: no seeders. setUp() inserts the task statuses; roles and
 * permissions are created on demand, and GoogleDriveService is replaced by
 * an in-memory fake (fakeDrive()).
 */
class TaskDeleteTest extends TestCase
{
    use RefreshDatabase;

    /** Drive file ids the fake service was asked to trash. */
    private array $trashed = [];

    /**
     * Inserts the task statuses the controller and makeTask() need.
     */
    protected function setUp(): void
    {
        parent::setUp();

        foreach (['Pending', 'In Progress', 'For Review', 'Completed', 'Cancelled'] as $i => $name) {
            DB::table('task_statuses')->updateOrInsert(['name' => $name], [
                'sort_order' => $i + 1,
                'is_active' => true,
                'is_terminal' => in_array($name, ['Completed', 'Cancelled'], true),
            ]);
        }
    }

    /** Give the user's roles one permission (creating the permission when missing). */
    private function grant(User $user, string $permission): User
    {
        $permissionId = DB::table('permissions')->where('name', $permission)->value('id')
            ?? DB::table('permissions')->insertGetId([
                'name' => $permission, 'created_at' => now(), 'updated_at' => now(),
            ]);

        foreach ($user->roles()->pluck('roles.id') as $roleId) {
            DB::table('permission_role')->insertOrIgnore(['permission_id' => $permissionId, 'role_id' => $roleId]);
        }

        return $user->fresh();
    }

    /**
     * Creates a user holding $role (created when missing, with no permissions),
     * or no role when $role is null.
     */
    private function userWithRole(?string $role = null): User
    {
        $user = User::factory()->create();

        if ($role) {
            $roleId = DB::table('roles')->where('name', $role)->value('id')
                ?? DB::table('roles')->insertGetId([
                    'name' => $role, 'is_system' => false, 'created_at' => now(), 'updated_at' => now(),
                ]);
            $user->roles()->attach($roleId);
        }

        return $user;
    }

    /**
     * An In Progress task created by and assigned to $creator, with one Drive
     * attachment and a received routing slip with a Drive receiving photo (two
     * Drive files in all).
     */
    private function makeTask(User $creator): Task
    {
        $task = Task::create([
            'pap_id' => 1,
            'title' => 'Submit RPT collection summary to MFBM',
            'assigned_to' => $creator->id,
            'created_by' => $creator->id,
            'status_id' => DB::table('task_statuses')->where('name', 'In Progress')->value('id'),
            'priority' => 'Normal',
            'due_date' => now()->addDays(3)->toDateString(),
        ]);

        TaskAttachment::create([
            'task_id' => $task->id,
            'uploaded_by' => $creator->id,
            'original_name' => 'RPT-summary-Q3.pdf',
            'file_path' => 'google-drive',
            'google_drive_file_id' => 'drive-attachment-1',
            'mime_type' => 'application/pdf',
            'file_size' => 2048,
        ]);

        TaskRouting::create([
            'task_id' => $task->id,
            'destination_type' => 'office',
            'destination_id' => 1,
            'review_order' => 1,
            'status' => 'Received',
            'qr_token' => 'qr-'.$task->id,
            'receiving_photo_drive_id' => 'drive-photo-1',
            'receiving_photo_name' => 'receiving-copy.jpg',
        ]);

        return $task;
    }

    /** Swap in a GoogleDriveService that records trash calls instead of calling Google. */
    private function fakeDrive(bool $fail = false): void
    {
        // The anonymous subclass reports back through recordTrashed().
        $test = $this;

        $this->app->instance(GoogleDriveService::class, new class($test, $fail) extends GoogleDriveService
        {
            /**
             * Keeps the test case (to report trashed ids) and whether trashFile() should fail.
             */
            public function __construct(private TaskDeleteTest $test, private bool $fail) {}

            /**
             * Records the id, or throws like an unreachable Drive API when $fail is set.
             */
            public function trashFile(string $fileId): void
            {
                if ($this->fail) {
                    throw new RuntimeException('Drive API unavailable');
                }

                $this->test->recordTrashed($fileId);
            }
        });
    }

    /**
     * Called by the fake Drive service for each file it is asked to trash.
     */
    public function recordTrashed(string $fileId): void
    {
        $this->trashed[] = $fileId;
    }

    /**
     * Stores a Google Drive connection so the delete code tries to trash files.
     */
    private function connectDrive(): void
    {
        GoogleDriveSetting::create([
            'google_email' => 'bro360.records@example.test',
            'access_token' => json_encode(['access_token' => 'test-token']),
            'refresh_token' => 'test-refresh',
        ]);
    }

    public function test_creator_delete_is_soft_and_keeps_drive_files(): void
    {
        $this->fakeDrive();
        $this->connectDrive();
        $creator = $this->grant($this->userWithRole('Division Head'), 'tasks.delete');
        $task = $this->makeTask($creator);

        $this->actingAs($creator)
            ->delete(route('tasks.destroy', $task))
            ->assertRedirect(route('tasks.index'))
            ->assertSessionHas('success', 'Task "Submit RPT collection summary to MFBM" deleted. Its files are kept on Google Drive.');

        $this->assertSoftDeleted('tasks', ['id' => $task->id]);
        $this->assertDatabaseHas('task_attachments', ['task_id' => $task->id]);
        $this->assertDatabaseHas('task_activity_logs', ['task_id' => $task->id, 'action' => 'Task Deleted']);
        $this->assertSame([], $this->trashed);
    }

    public function test_creator_without_tasks_delete_permission_gets_403(): void
    {
        // No seeders run here: the Staff role holds no permissions, so no tasks.delete.
        $creator = $this->userWithRole('Staff');
        $task = $this->makeTask($creator);

        $this->actingAs($creator)->delete(route('tasks.destroy', $task))->assertForbidden();

        $this->assertNotSoftDeleted('tasks', ['id' => $task->id]);
    }

    public function test_other_staff_cannot_delete_task(): void
    {
        $creator = $this->userWithRole('Staff');
        $other = $this->userWithRole('Staff');
        $task = $this->makeTask($creator);

        $this->actingAs($other)->delete(route('tasks.destroy', $task))->assertForbidden();

        $this->assertNotSoftDeleted('tasks', ['id' => $task->id]);
    }

    public function test_permanent_delete_is_admin_only(): void
    {
        $this->fakeDrive();
        $creator = $this->userWithRole('Staff');
        $task = $this->makeTask($creator);

        $this->actingAs($creator)
            ->delete(route('tasks.force-destroy', $task->id))
            ->assertForbidden();

        $this->assertDatabaseHas('tasks', ['id' => $task->id]);
        $this->assertSame([], $this->trashed);
    }

    public function test_permanent_delete_trashes_drive_files_and_removes_rows(): void
    {
        $this->fakeDrive();
        $this->connectDrive();
        $admin = $this->userWithRole('System Administrator');
        $task = $this->makeTask($this->userWithRole('Staff'));

        // Works on a task that was already soft-deleted.
        $task->delete();

        // Back to the deleted list the admin came from.
        $this->actingAs($admin)
            ->delete(route('tasks.force-destroy', $task->id))
            ->assertRedirect(route('tasks.index', ['show' => 'deleted']))
            ->assertSessionHas('success', 'Task "Submit RPT collection summary to MFBM" deleted permanently.');

        $this->assertDatabaseMissing('tasks', ['id' => $task->id]);
        $this->assertDatabaseMissing('task_attachments', ['task_id' => $task->id]);
        $this->assertDatabaseMissing('task_routings', ['task_id' => $task->id]);
        $this->assertEqualsCanonicalizing(['drive-attachment-1', 'drive-photo-1'], $this->trashed);
    }

    public function test_drive_failure_never_blocks_permanent_delete(): void
    {
        $this->fakeDrive(fail: true);
        $this->connectDrive();
        $admin = $this->userWithRole('Super Administrator');
        $task = $this->makeTask($this->userWithRole('Staff'));

        $this->actingAs($admin)
            ->delete(route('tasks.force-destroy', $task->id))
            ->assertRedirect(route('tasks.index'))
            ->assertSessionHas('warning', fn ($message) => str_contains($message, '2 files could not be moved to the Drive trash')
                && str_contains($message, 'task #'.$task->id));

        $this->assertDatabaseMissing('tasks', ['id' => $task->id]);
    }

    /**
     * Without a Drive connection, Drive files are left with a warning, while a local upload is still deleted.
     */
    public function test_permanent_delete_without_drive_connection_skips_drive_and_removes_local_file(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        Storage::disk('local')->put('task-attachments/old-scan.pdf', 'scan');

        $this->fakeDrive();
        $admin = $this->userWithRole('System Administrator');
        $creator = $this->userWithRole('Staff');
        $task = $this->makeTask($creator);

        TaskAttachment::create([
            'task_id' => $task->id,
            'uploaded_by' => $creator->id,
            'original_name' => 'old-scan.pdf',
            'file_path' => 'task-attachments/old-scan.pdf',
            'mime_type' => 'application/pdf',
            'file_size' => 4,
        ]);

        $this->actingAs($admin)
            ->delete(route('tasks.force-destroy', $task->id))
            ->assertRedirect(route('tasks.index'))
            ->assertSessionMissing('success')
            ->assertSessionHas('warning', fn ($message) => str_contains($message, '2 Drive files were left in the BROMS Drive folder because Google Drive is not connected')
                && ! str_contains($message, 'could not be moved'));

        $this->assertDatabaseMissing('tasks', ['id' => $task->id]);
        $this->assertSame([], $this->trashed);
        Storage::disk('local')->assertMissing('task-attachments/old-scan.pdf');
    }

    /**
     * Download and preview links stop working once the task is soft-deleted.
     */
    public function test_attachment_links_of_a_soft_deleted_task_return_404(): void
    {
        $creator = $this->userWithRole('Staff');
        $task = $this->makeTask($creator);
        $attachment = TaskAttachment::where('task_id', $task->id)->firstOrFail();

        $task->delete();

        $this->actingAs($creator)
            ->get(route('tasks.attachments.download', $attachment))
            ->assertNotFound();

        $this->actingAs($creator)
            ->get(route('tasks.attachments.preview', $attachment))
            ->assertNotFound();
    }

    /**
     * A non-admin asking for ?show=deleted gets the normal list.
     */
    public function test_admin_can_list_deleted_tasks_others_cannot(): void
    {
        $admin = $this->userWithRole('System Administrator');
        $creator = $this->userWithRole('Staff');
        $live = $this->makeTask($creator);
        $trashed = $this->makeTask($creator);
        $trashed->delete();

        $this->actingAs($admin)
            ->get(route('tasks.index', ['show' => 'deleted']))
            ->assertOk()
            ->assertViewHas('showingDeleted', true)
            ->assertViewHas('deletedCount', 1)
            ->assertViewHas('tasks', fn ($tasks) => $tasks->pluck('id')->all() === [$trashed->id]);

        // A non-admin asking for the deleted list gets the normal list.
        $this->actingAs($creator)
            ->get(route('tasks.index', ['show' => 'deleted']))
            ->assertOk()
            ->assertViewHas('showingDeleted', false)
            ->assertViewHas('deletedCount', 0)
            ->assertViewHas('tasks', fn ($tasks) => $tasks->pluck('id')->all() === [$live->id]);
    }

    public function test_admin_can_restore_a_deleted_task(): void
    {
        $admin = $this->userWithRole('Super Administrator');
        $creator = $this->userWithRole('Staff');
        $task = $this->makeTask($creator);
        $task->delete();

        $this->actingAs($creator)
            ->patch(route('tasks.restore', $task->id))
            ->assertForbidden();
        $this->assertSoftDeleted('tasks', ['id' => $task->id]);

        $this->actingAs($admin)
            ->patch(route('tasks.restore', $task->id))
            ->assertRedirect(route('tasks.index', ['show' => 'deleted']))
            ->assertSessionHas('success', 'Task "Submit RPT collection summary to MFBM" restored.');

        $this->assertNotSoftDeleted('tasks', ['id' => $task->id]);
        $this->assertDatabaseHas('task_activity_logs', ['task_id' => $task->id, 'action' => 'Task Restored']);
    }
}
