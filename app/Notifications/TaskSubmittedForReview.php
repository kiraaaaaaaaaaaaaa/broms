<?php

namespace App\Notifications;

use App\Models\Task;
use App\Notifications\Concerns\RecordsActingAdmin;
use App\Notifications\Concerns\SendsWebPush;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * A task is waiting on the recipient's review. Sent by TaskController:
 *   - submitForReview: to the internal reviewers picked for the
 *     submission, after the transaction;
 *   - resubmitForReview: to the reviewers who had returned the task.
 *
 * The bell entry is written synchronously; the device push is queued.
 */
class TaskSubmittedForReview extends Notification implements ShouldQueue
{
    use Queueable, RecordsActingAdmin, SendsWebPush;

    protected Task $task;

    protected string $senderName;

    /**
     * @param  string  $senderName  name of the user who submitted or resubmitted the task
     */
    public function __construct(Task $task, string $senderName)
    {
        $this->task = $task;
        $this->senderName = $senderName;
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

    /** Bell payload (type task_submitted_for_review): task id, title, control number and sender. */
    public function toDatabase(object $notifiable): array
    {

        return $this->withActingAdmin([
            'type' => 'task_submitted_for_review',
            'task_id' => $this->task->id,
            'task_title' => $this->task->title,
            'control_no' => $this->task->controlNumber(),
            'sender_name' => $this->senderName,
            'message' => $this->senderName.' submitted a task for your review.',
            'submitted_at' => now()->toDateTimeString(),
        ]);
    }
}
