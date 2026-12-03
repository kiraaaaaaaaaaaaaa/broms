<?php

namespace App\Notifications;

use App\Models\Task;
use App\Notifications\Concerns\RecordsActingAdmin;
use App\Notifications\Concerns\SendsWebPush;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A new task was assigned to the recipient. Sent by TaskController@store to
 * every user picked as an assignee when the task is created.
 *
 * The bell entry is written synchronously; the device push is queued.
 */
class TaskAssigned extends Notification implements ShouldQueue
{
    use Queueable, RecordsActingAdmin, SendsWebPush;

    protected Task $task;

    protected string $assignerName;

    /**
     * @param  string  $assignerName  name of the user who created the task
     */
    public function __construct(Task $task, string $assignerName)
    {
        $this->task = $task;
        $this->assignerName = $assignerName;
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

    /**
     * Bell entry, plus Web Push when the user has a subscribed device.
     * Mail is not a channel, so toMail() is not used.
     */
    public function via(object $notifiable): array
    {
        return $this->withWebPush($notifiable);
    }

    /** Bell payload (type task_assigned): task id, title, control number and assigner. */
    public function toDatabase(object $notifiable): array
    {
        return $this->withActingAdmin([
            'type' => 'task_assigned',
            'task_id' => $this->task->id,
            'task_title' => $this->task->title,
            'control_no' => $this->task->controlNumber(),
            'sender_name' => $this->assignerName,
            'message' => $this->assignerName.' assigned a task to you.',
            'assigned_at' => now()->toDateTimeString(),
        ]);
    }

    /**
     * E-mail version of the assignment. Only sent if 'mail' is added to
     * via(); it is not today. The subject and sign-off use the system name
     * from config('bro360.brand').
     */
    public function toMail(object $notifiable): MailMessage
    {
        $brand = config('bro360.brand');

        return (new MailMessage)
            ->subject('New Task Assigned - '.$brand['short'])
            ->greeting('Hello '.$notifiable->name.',')
            ->line($this->assignerName.' assigned a task to you.')
            ->line('Task: '.$this->task->title)
            ->action('View Task', route('tasks.show', $this->task->id))
            ->line('Please log in to '.$brand['short'].' to review your assigned task.')
            ->salutation('Regards, '.$brand['name']);
    }
}
