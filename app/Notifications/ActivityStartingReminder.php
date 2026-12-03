<?php

namespace App\Notifications;

use App\Models\PapActivity;
use App\Notifications\Concerns\SendsWebPush;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/** Morning reminder to the focal person that an activity starts today or tomorrow (bro360:send-upcoming-reminders). */
class ActivityStartingReminder extends Notification implements ShouldQueue
{
    use Queueable, SendsWebPush;

    /**
     * @param  int  $daysUntilStart  0 = starts today, 1 = starts tomorrow
     */
    public function __construct(
        public PapActivity $activity,
        public int $daysUntilStart,
    ) {
    }

    /** Bell entry, plus Web Push when the user has a subscribed device. */
    public function via(object $notifiable): array
    {
        return $this->withWebPush($notifiable);
    }

    /**
     * Bell payload: type (activity_starts_today / _tomorrow), the activity
     * id and title, start date, a message naming the day and location, and
     * a relative link to the activity page.
     */
    public function toDatabase(object $notifiable): array
    {
        $when = $this->daysUntilStart === 0
            ? 'today'
            : 'tomorrow, ' . $this->activity->start_date?->format('M j');
        $where = filled($this->activity->location) ? ' at ' . $this->activity->location : '';

        return [
            'type' => $this->daysUntilStart === 0 ? 'activity_starts_today' : 'activity_starts_tomorrow',
            'activity_id' => $this->activity->id,
            'activity_title' => $this->activity->title,
            'start_date' => $this->activity->start_date?->toDateString(),
            'message' => '"' . $this->activity->title . '" starts ' . $when . $where . '.',
            // A same-site path; NotificationPresenter::url() keeps only the path.
            'url' => route('activities.show', $this->activity->id, false),
        ];
    }

    /** Array form; the same payload as toDatabase(). */
    public function toArray(object $notifiable): array
    {
        return $this->toDatabase($notifiable);
    }
}
