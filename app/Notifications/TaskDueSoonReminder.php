<?php

namespace App\Notifications;

use App\Models\Task;
use App\Notifications\Concerns\SendsWebPush;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/** Morning reminder that an assigned task is due today or tomorrow (bro360:send-upcoming-reminders). */
class TaskDueSoonReminder extends Notification implements ShouldQueue
{
    use Queueable, SendsWebPush;

    /**
     * @param  int  $daysUntilDue  0 = due today, 1 = due tomorrow
     * @param  ?string  $controlNo  task control number, computed once by the command
     */
    public function __construct(
        public Task $task,
        public int $daysUntilDue,
        public ?string $controlNo = null,
    ) {
    }

    /** Bell entry, plus Web Push when the user has a subscribed device. */
    public function via(object $notifiable): array
    {
        return $this->withWebPush($notifiable);
    }

    /**
     * Bell payload (type task_due_today / task_due_tomorrow): task id,
     * title, control number, due date and a "due today/tomorrow" message.
     */
    public function toDatabase(object $notifiable): array
    {
        $label = ($this->controlNo ? $this->controlNo . ' ' : '') . '"' . $this->task->title . '"';
        $when = $this->daysUntilDue === 0
            ? 'today'
            : 'tomorrow, ' . $this->task->due_date?->format('M j');

        return [
            'type' => $this->daysUntilDue === 0 ? 'task_due_today' : 'task_due_tomorrow',
            'task_id' => $this->task->id,
            'task_title' => $this->task->title,
            'control_no' => $this->controlNo,
            'due_date' => $this->task->due_date?->toDateString(),
            'message' => $label . ' is due ' . $when . '.',
        ];
    }

    /** Array form; the same payload as toDatabase(). */
    public function toArray(object $notifiable): array
    {
        return $this->toDatabase($notifiable);
    }
}
