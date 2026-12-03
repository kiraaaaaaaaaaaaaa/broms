<?php

namespace App\Notifications;

use App\Models\Task;
use App\Notifications\Concerns\SendsWebPush;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * Daily reminder for an overdue task (bro360:send-overdue-reminders).
 * Sent to the assignee, and to their supervisor once the task is more than
 * three days late ($forSupervisor = true).
 */
class TaskOverdueReminder extends Notification implements ShouldQueue
{
    use Queueable, SendsWebPush;

    /**
     * @param  bool  $forSupervisor  true for the copy sent to a supervisor (names the assignee)
     * @param  ?string  $assigneeName  shown in the supervisor's message
     * @param  ?string  $controlNo  task control number, computed once by the command
     */
    public function __construct(
        public Task $task,
        public int $daysOverdue,
        public bool $forSupervisor = false,
        public ?string $assigneeName = null,
        public ?string $controlNo = null,
    ) {
    }

    /** Bell entry, plus Web Push when the user has a subscribed device. */
    public function via(object $notifiable): array
    {
        return $this->withWebPush($notifiable);
    }

    /**
     * Bell payload (type task_overdue, or task_overdue_supervisor for the
     * supervisor copy): task id, title, control number, due date, days
     * overdue and a message worded for the recipient.
     */
    public function toDatabase(object $notifiable): array
    {
        $days = $this->daysOverdue . ' ' . ($this->daysOverdue === 1 ? 'day' : 'days');
        $label = ($this->controlNo ? $this->controlNo . ' ' : '') . '"' . $this->task->title . '"';

        $message = $this->forSupervisor
            ? $label . ' assigned to ' . ($this->assigneeName ?? 'your staff') . ' is ' . $days . ' overdue.'
            : $label . ' is ' . $days . ' overdue. It was due ' . $this->task->due_date?->format('M j, Y') . '.';

        return [
            'type' => $this->forSupervisor ? 'task_overdue_supervisor' : 'task_overdue',
            'task_id' => $this->task->id,
            'task_title' => $this->task->title,
            'control_no' => $this->controlNo,
            'due_date' => $this->task->due_date?->toDateString(),
            'days_overdue' => $this->daysOverdue,
            'assignee_name' => $this->assigneeName,
            'message' => $message,
        ];
    }

    /** Array form; the same payload as toDatabase(). */
    public function toArray(object $notifiable): array
    {
        return $this->toDatabase($notifiable);
    }
}
