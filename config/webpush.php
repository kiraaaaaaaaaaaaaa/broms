<?php

/*
 * Settings for the laravel-notification-channels/webpush package, which
 * sends device push notifications (public/js/push.js, public/sw.js).
 */

use NotificationChannels\WebPush\PushSubscription;

return [

    /**
     * These are the keys for authentication (VAPID).
     * These keys must be safely stored and should not change.
     *
     * Generate them once with `php artisan webpush:vapid`. Browsers subscribe
     * with the public key, so changing the keys stops existing subscriptions
     * from working. While either key is empty the app's notifications skip
     * the push channel (SendsWebPush::wantsWebPush) and push.js does not
     * subscribe; the "Send test" push (TestPushNotification) is not covered
     * by that check. The public key reaches public/js/push.js
     * through the vapid-public-key meta tag in layouts/app.blade.php.
     *   subject      contact URL or mailto: given to push services (defaults to APP_URL)
     *   public_key   VAPID_PUBLIC_KEY
     *   private_key  VAPID_PRIVATE_KEY
     *   pem_file     optional path to a PEM key file (VAPID_PEM_FILE)
     */
    'vapid' => [
        'subject' => env('VAPID_SUBJECT', env('APP_URL')),
        'public_key' => env('VAPID_PUBLIC_KEY'),
        'private_key' => env('VAPID_PRIVATE_KEY'),
        'pem_file' => env('VAPID_PEM_FILE'),
    ],

    /**
     * Model for the stored push subscriptions (the package's own model).
     */
    'model' => PushSubscription::class,

    /**
     * This is the name of the table that will be created by the migration and
     * used by the PushSubscription model shipped with this package.
     */
    'table_name' => env('WEBPUSH_DB_TABLE', 'push_subscriptions'),

    /**
     * This is the database connection that will be used by the migration and
     * the PushSubscription model shipped with this package.
     */
    'database_connection' => env('WEBPUSH_DB_CONNECTION'), // null = the app's default connection

    /**
     * The HTTP client options used to deliver push notifications (Guzzle
     * options such as a timeout; empty keeps the defaults).
     */
    'client_options' => [],

    /**
     * The automatic padding in bytes used by Minishlink\WebPush.
     * Set to false to support Firefox Android with v1 endpoint.
     */
    'automatic_padding' => env('WEBPUSH_AUTOMATIC_PADDING', true),

];
