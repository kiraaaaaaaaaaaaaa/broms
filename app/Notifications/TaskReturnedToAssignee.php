<?php

namespace App\Notifications;

use App\Models\Task;
use App\Notifications\Concerns\RecordsActingAdmin;
use App\Notifications\Concerns\SendsWebPush;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * A reviewer returned the task for revision. Sent by
 * TaskController@reviewerAction to the task's primary assignee when the
 * review status becomes Returned, with the reviewer's remarks.
 *
 * The bell entry is written synchronously; the device push is queued.
 */
class TaskReturnedToAssignee extends Notification implements ShouldQueue
{
    use Queueable, RecordsActingAdmin, SendsWebPush;

    protected Task $task;

    protected string $reviewerName;

    protected string $remarks;

    /**
     * @param  string  $remarks  the reviewer's reason for returning the task
     */
    public function __construct(
        Task $task,
        string $reviewerName,
        string $remarks
    ) {
        $this->task = $task;
        $this->reviewerName = $reviewerName;
        $this->remarks = $remarks;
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

    /** Bell payload (type task_returned): task id, title, control number, reviewer and remarks. */
    public function toDatabase(object $notifiable): array
    {
        return $this->withActingAdmin([
            'type' => 'task_returned',
            'task_id' => $this->task->id,
            'task_title' => $this->task->title,
            'control_no' => $this->task->controlNumber(),
            'reviewer_name' => $this->reviewerName,
            'message' => $this->reviewerName.' returned a task for revision.',
            'remarks' => $this->remarks,
            'returned_at' => now()->toDateTimeString(),
        ]);
    }
}
