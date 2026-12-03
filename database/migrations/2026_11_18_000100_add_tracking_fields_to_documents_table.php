<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Document tracking (Track C).
 *
 * - sender / recipient: "From" on incoming, "To" on outgoing records.
 * - owner_*: the unit that registered the document (Sector > Division >
 *   Section). Visibility is derived from this plus the routing hops.
 * - holder_*: who has the document now. holder_type is one of
 *   office | division | unit | user; the lower-level ids are filled for
 *   the higher levels too (a section holder also stores its division and
 *   sector) so hierarchy checks are a single column compare.
 * - tracking_status: Received | Routed | Acted | Released | Filed | Returned.
 * - status_changed_at: drives the "Overdue" flag and "days with holder".
 */
return new class extends Migration
{
    /**
     * Add the sender/recipient, owner and holder/tracking columns (each group
     * guarded), then backfill owner and holder on existing documents.
     */
    public function up(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            if (! Schema::hasColumn('documents', 'sender')) {
                $table->string('sender', 255)->nullable();
            }
            if (! Schema::hasColumn('documents', 'recipient')) {
                $table->string('recipient', 255)->nullable();
            }
        });

        Schema::table('documents', function (Blueprint $table) {
            if (! Schema::hasColumn('documents', 'owner_office_id')) {
                $table->foreignId('owner_office_id')->nullable()->constrained('offices')->nullOnDelete();
                $table->foreignId('owner_division_id')->nullable()->constrained('divisions')->nullOnDelete();
                $table->foreignId('owner_unit_id')->nullable()->constrained('organizational_units')->nullOnDelete();
            }
        });

        Schema::table('documents', function (Blueprint $table) {
            if (! Schema::hasColumn('documents', 'tracking_status')) {
                $table->string('tracking_status', 20)->default('Received')->index();
                $table->string('holder_type', 12)->nullable();
                $table->foreignId('holder_office_id')->nullable()->constrained('offices')->nullOnDelete();
                $table->foreignId('holder_division_id')->nullable()->constrained('divisions')->nullOnDelete();
                $table->foreignId('holder_unit_id')->nullable()->constrained('organizational_units')->nullOnDelete();
                $table->foreignId('holder_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->dateTime('status_changed_at')->nullable()->index();
                $table->dateTime('released_at')->nullable();
                $table->dateTime('filed_at')->nullable();
                // drive | local (where the latest version's file lives)
                $table->string('file_storage', 10)->nullable();
            }
        });

        // Backfill existing rows: owner and holder = the uploader's units.
        // holder_type is the most specific level the uploader belongs to;
        // rows with a file are marked as stored on Drive. Only rows with no
        // owner yet are touched, so a re-run does not overwrite anything.
        $users = DB::table('users')->get(['id', 'office_id', 'division_id', 'organizational_unit_id'])->keyBy('id');

        foreach (DB::table('documents')->whereNull('owner_office_id')->whereNull('owner_division_id')->whereNull('owner_unit_id')->get(['id', 'uploaded_by', 'created_at', 'file_path']) as $doc) {
            $u = $doc->uploaded_by ? ($users[$doc->uploaded_by] ?? null) : null;

            $type = match (true) {
                $u && $u->organizational_unit_id => 'unit',
                $u && $u->division_id => 'division',
                $u && $u->office_id => 'office',
                default => null,
            };

            DB::table('documents')->where('id', $doc->id)->update([
                'owner_office_id' => $u?->office_id,
                'owner_division_id' => $u?->division_id,
                'owner_unit_id' => $u?->organizational_unit_id,
                'holder_type' => $type,
                'holder_office_id' => $u?->office_id,
                'holder_division_id' => $u?->division_id,
                'holder_unit_id' => $u?->organizational_unit_id,
                'status_changed_at' => $doc->created_at,
                'file_storage' => $doc->file_path ? 'drive' : null,
            ]);
        }
    }

    /**
     * Drop the foreign keys first, then the plain columns. Backfilled values
     * are lost.
     */
    public function down(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            foreach (['owner_office_id', 'owner_division_id', 'owner_unit_id', 'holder_office_id', 'holder_division_id', 'holder_unit_id', 'holder_user_id'] as $fk) {
                if (Schema::hasColumn('documents', $fk)) {
                    $table->dropConstrainedForeignId($fk);
                }
            }
        });

        Schema::table('documents', function (Blueprint $table) {
            foreach (['sender', 'recipient', 'tracking_status', 'holder_type', 'status_changed_at', 'released_at', 'filed_at', 'file_storage'] as $column) {
                if (Schema::hasColumn('documents', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
