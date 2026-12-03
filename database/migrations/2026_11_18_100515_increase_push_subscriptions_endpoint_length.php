<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use NotificationChannels\WebPush\PushSubscription;

/**
 * Package follow-up (laravel-notification-channels/webpush) that widens
 * endpoint to PushSubscription::ENDPOINT_MAX_LENGTH as ASCII. The create
 * migration with the same timestamp already uses that length, so here up()
 * only rebuilds the column and its unique index. The unique index is
 * dropped first and re-added with the changed column.
 */
return new class extends Migration
{
    /**
     * Drop the endpoint unique index, then redefine endpoint as an ASCII
     * string of ENDPOINT_MAX_LENGTH with a fresh unique index.
     */
    public function up(): void
    {
        $connection = config('webpush.database_connection');
        $table = config('webpush.table_name');

        Schema::connection($connection)->table($table, function (Blueprint $blueprint): void {
            $blueprint->dropUnique(['endpoint']);
        });

        Schema::connection($connection)->table($table, function (Blueprint $blueprint): void {
            $blueprint->string('endpoint', PushSubscription::ENDPOINT_MAX_LENGTH)
                ->charset('ascii')
                ->unique()
                ->change();
        });
    }

    /**
     * Reverse the migrations.
     *
     * Shrinks endpoint back to 500 characters; fails if a stored endpoint
     * is longer than that.
     */
    public function down(): void
    {
        $connection = config('webpush.database_connection');
        $table = config('webpush.table_name');

        Schema::connection($connection)->table($table, function (Blueprint $blueprint): void {
            $blueprint->dropUnique(['endpoint']);
        });

        Schema::connection($connection)->table($table, function (Blueprint $blueprint): void {
            $blueprint->string('endpoint', 500)
                ->unique()
                ->change();
        });
    }
};
