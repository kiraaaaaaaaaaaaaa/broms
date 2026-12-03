<?php

namespace App\Notifications;

use App\Models\PersonalTodo;
use App\Notifications\Concerns\SendsWebPush;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

/** Morning reminder for the user's own to-do that is due today (bro360:send-upcoming-reminders). */
class PersonalTodoReminder extends Notification implements ShouldQueue
{
    use Queueable, SendsWebPush;

    public function __construct(public PersonalTodo $todo)
    {
    }

    /** Bell entry, plus Web Push when the user has a subscribed device. */
    public function via(object $notifiable): array
    {
        return $this->withWebPush($notifiable);
    }

    /**
     * Bell payload (type todo_due_today) linking to My Work. The message
     * quotes the to-do text, flattened to one line and cut to 120 characters.
     */
    public function toDatabase(object $notifiable): array
    {
        // The body may hold markup and line breaks; the bell and the push
        // show plain single-line text.
        $text = Str::limit(trim(preg_replace('/\s+/', ' ', strip_tags((string) $this->todo->body))), 120);

        return [
            'type' => 'todo_due_today',
            'todo_id' => $this->todo->id,
            'due_date' => $this->todo->due_date?->toDateString(),
            'message' => ($text !== '' ? '"' . $text . '"' : 'One of your to-dos') . ' is due today.',
            'url' => route('my-work.index', [], false),
        ];
    }

    /** Array form; the same payload as toDatabase(). */
    public function toArray(object $notifiable): array
    {
        return $this->toDatabase($notifiable);
    }
}
