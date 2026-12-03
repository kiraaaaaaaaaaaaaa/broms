<?php

namespace App\Notifications;

use App\Models\Task;
use App\Notifications\Concerns\RecordsActingAdmin;
use App\Notifications\Concerns\SendsWebPush;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * A task's primary assignee was changed to the recipient. Sent by
 * TaskController@reassign to the new assignee after the reassignment
 * commits (DB::afterCommit).
 *
 * The bell entry is written synchronously; the device push is queued.
 */
class TaskReassigned extends Notification implements ShouldQueue
{
    use Queueable, RecordsActingAdmin, SendsWebPush;

    protected Task $task;

    protected string $previousAssignee;

    protected string $newAssignee;

    protected string $reassignedBy;

    /**
     * @param  string  $previousAssignee  name of the former primary assignee
     * @param  string  $newAssignee  name of the new primary assignee (the recipient)
     * @param  string  $reassignedBy  name of the user who made the change
     */
    public function __construct(
        Task $task,
        string $previousAssignee,
        string $newAssignee,
        string $reassignedBy
    ) {
        $this->task = $task;
        $this->previousAssignee = $previousAssignee;
        $this->newAssignee = $newAssignee;
        $this->reassignedBy = $reassignedBy;
        $this->captureActingAdmin();
    }

    /**
     * The bell entry is written right away, as before; only the device
     * push waits for the queue worker.
     */
    public function viaConnections(): array
    {
        return ['database' => 'sync'];
    }

    /** Bell entry, plus Web Push when the user has a subscribed device. */
    public function via(object $notifiable): array
    {
        return $this->withWebPush($notifiable);
    }

    /**
     * Bell payload (type task_reassigned): task id, title, control number,
     * previous and new assignee, and who reassigned it.
     */
    public function toDatabase(object $notifiable): array
    {
        return $this->withActingAdmin([
            'type' => 'task_reassigned',
            'task_id' => $this->task->id,
            'task_title' => $this->task->title,
            'control_no' => $this->task->controlNumber(),
            'previous_assignee' => $this->previousAssignee,
            'new_assignee' => $this->newAssignee,
            'reassigned_by' => $this->reassignedBy,
            'message' => $this->reassignedBy.' reassigned a task to you.',
            'reassigned_at' => now()->toDateTimeString(),
        ]);
    }
}
