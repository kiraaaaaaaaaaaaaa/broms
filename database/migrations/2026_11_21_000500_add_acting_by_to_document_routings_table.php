<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Act as" on the document routing history: each hop has up to four stamps
 * (routed_by, received_by, acted_by, released_by), possibly by different
 * people, so each stamp gets its own acting column. It holds the
 * administrator who pressed the button while acting as the stamp's user
 * (App\Services\Impersonation::actorId()); null for people in their own
 * account. Written by DocumentRoutingController next to each stamp.
 */
return new class extends Migration
{
    /** One acting column per stamp on a routing hop. */
    public const COLUMNS = [
        'routed_acting_by',
        'received_acting_by',
        'acted_acting_by',
        'released_acting_by',
    ];

    /**
     * Add each missing acting column as a nullable foreign key to users.
     */
    public function up(): void
    {
        if (! Schema::hasTable('document_routings')) {
            return;
        }

        foreach (self::COLUMNS as $column) {
            if (Schema::hasColumn('document_routings', $column)) {
                continue;
            }

            Schema::table('document_routings', function (Blueprint $table) use ($column) {
                $table->foreignId($column)->nullable()->constrained('users')->nullOnDelete();
            });
        }
    }

    /**
     * Drop each acting column that exists.
     */
    public function down(): void
    {
        if (! Schema::hasTable('document_routings')) {
            return;
        }

        foreach (self::COLUMNS as $column) {
            if (! Schema::hasColumn('document_routings', $column)) {
                continue;
            }

            Schema::table('document_routings', function (Blueprint $table) use ($column) {
                $table->dropConstrainedForeignId($column);
            });
        }
    }
};
