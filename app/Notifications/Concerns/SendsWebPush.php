<?php

namespace App\Notifications\Concerns;

use App\Notifications\NotificationPresenter;
use NotificationChannels\WebPush\WebPushChannel;
use NotificationChannels\WebPush\WebPushMessage;

/**
 * Also delivers a database notification to the user's phones/browsers
 * (Web Push), when they turned notifications on for at least one device.
 *
 * The push uses the same title and message as the bell (NotificationPresenter),
 * and tapping it opens notifications.open for this notification, which marks
 * it read and redirects to the task or document.
 *
 * Classes using this must implement ShouldQueue so sending never slows a
 * request; the push goes through the queue worker.
 */
trait SendsWebPush
{
    /**
     * Channel list for via(): the given channels, plus WebPushChannel when
     * the user can receive a push.
     *
     * @param  list<string>  $channels
     */
    protected function withWebPush(object $notifiable, array $channels = ['database']): array
    {
        if (self::wantsWebPush($notifiable)) {
            $channels[] = WebPushChannel::class;
        }

        return $channels;
    }

    /**
     * True when VAPID keys are configured and the user has at least one
     * push subscription. Without VAPID keys no push can be signed, so the
     * channel is left out.
     */
    public static function wantsWebPush(object $notifiable): bool
    {
        return method_exists($notifiable, 'pushSubscriptions')
            && filled(config('webpush.vapid.public_key'))
            && filled(config('webpush.vapid.private_key'))
            && $notifiable->pushSubscriptions()->exists();
    }

    /**
     * Builds the device push from the toDatabase() payload: the presenter's
     * title and message, the app icon, and a tag of type + record id so a
     * newer push about the same record replaces the older one on the device.
     */
    public function toWebPush(object $notifiable, mixed $notification = null): WebPushMessage
    {
        $data = $this->toDatabase($notifiable);
        $type = (string) ($data['type'] ?? 'notification');
        $recordId = $data['document_id'] ?? $data['task_id'] ?? $data['activity_id'] ?? $data['todo_id'] ?? null;

        // With a bell entry, open it (marks it read, then redirects); a
        // push-only notification goes straight to its page.
        $hasBellEntry = $this->id && in_array('database', $this->via($notifiable), true);

        $url = $hasBellEntry
            ? route('notifications.open', $this->id, false)
            : parse_url(NotificationPresenter::url($data), PHP_URL_PATH);

        return (new WebPushMessage)
            ->title(NotificationPresenter::title($data))
            ->body(NotificationPresenter::message($data))
            ->icon('/app-icons/icon-192.png')
            ->tag($type . ($recordId ? '-' . $recordId : ''))
            ->data(['url' => $url ?: '/notifications'])
            // Keep trying for up to a day if the phone is offline.
            ->options(['TTL' => 86400, 'urgency' => 'normal']);
    }
}
