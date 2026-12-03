<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use NotificationChannels\WebPush\PushSubscription;

/**
 * Web Push subscriptions (published from laravel-notification-channels/webpush):
 * one row per browser endpoint a subscribable model (User, via
 * HasPushSubscriptions) registered for push notifications. Table name and
 * connection come from config/webpush.php.
 */
return new class extends Migration
{
    /**
     * Create the subscriptions table on the configured connection and table
     * name (webpush.database_connection / webpush.table_name). There is no
     * exists-guard, so it fails if the table is already present.
     *
     * @return void
     */
    public function up()
    {
        /** @var string|null $connection */
        $connection = config('webpush.database_connection');
        /** @var string $tableName */
        $tableName = config('webpush.table_name');

        Schema::connection($connection)->create($tableName, function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->morphs('subscribable', 'push_subscriptions_subscribable_morph_idx');
            $table->string('endpoint', PushSubscription::ENDPOINT_MAX_LENGTH)
                ->charset('ascii')
                ->unique();
            $table->string('public_key')->nullable();
            $table->string('auth_token')->nullable();
            $table->string('content_encoding')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Drop the configured subscriptions table, removing all stored browser
     * subscriptions.
     *
     * @return void
     */
    public function down()
    {
        /** @var string|null $connection */
        $connection = config('webpush.database_connection');
        /** @var string $tableName */
        $tableName = config('webpush.table_name');

        Schema::connection($connection)->dropIfExists($tableName);
    }
};
