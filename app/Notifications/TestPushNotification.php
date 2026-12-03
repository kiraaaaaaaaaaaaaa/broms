<?php

namespace App\Notifications;

use App\Notifications\Concerns\SendsWebPush;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;
use NotificationChannels\WebPush\WebPushChannel;

/**
 * "Send test" on the device notification control. Push only (nothing in
 * the bell), sent right away rather than queued so the user sees it while
 * still looking at the button.
 */
class TestPushNotification extends Notification
{
    use Queueable, SendsWebPush;

    /** Web Push only, so no bell entry is created. */
    public function via(object $notifiable): array
    {
        return [WebPushChannel::class];
    }

    /**
     * Not stored (no database channel): SendsWebPush::toWebPush() reads this
     * payload to build the push title, text and link.
     */
    public function toDatabase(object $notifiable): array
    {
        return [
            'type' => 'push_test',
            'message' => 'Notifications are working on this device.',
            'url' => route('notifications.index', [], false),
        ];
    }
}
