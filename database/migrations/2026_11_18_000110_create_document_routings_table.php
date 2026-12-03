<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per routing hop of a document (Track C).
 *
 * document_links is NOT reused: it is a polymorphic "related record" link
 * (task, PAP, activity) with no stamps or status. Routing needs from/to
 * units, received/acted/released stamps and a status per hop.
 *
 * from_* / to_*: *_type is office | division | unit | user. As on
 * documents.holder_*, the higher-level ids are denormalised so the
 * hierarchy checks (Sector Head / Division Head / Supervisor) are plain
 * column compares.
 *
 * status: Routed -> Received -> Acted -> Released | Filed, or Returned.
 */
return new class extends Migration
{
    /**
     * Create the table; skipped when it already exists.
     */
    public function up(): void
    {
        if (Schema::hasTable('document_routings')) {
            return;
        }

        Schema::create('document_routings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_id')->constrained('documents')->cascadeOnDelete();
            $table->unsignedInteger('sequence');

            $table->string('from_type', 12)->nullable();
            $table->foreignId('from_office_id')->nullable()->constrained('offices')->nullOnDelete();
            $table->foreignId('from_division_id')->nullable()->constrained('divisions')->nullOnDelete();
            $table->foreignId('from_unit_id')->nullable()->constrained('organizational_units')->nullOnDelete();
            $table->foreignId('from_user_id')->nullable()->constrained('users')->nullOnDelete();

            $table->string('to_type', 12);
            $table->foreignId('to_office_id')->nullable()->constrained('offices')->nullOnDelete();
            $table->foreignId('to_division_id')->nullable()->constrained('divisions')->nullOnDelete();
            $table->foreignId('to_unit_id')->nullable()->constrained('organizational_units')->nullOnDelete();
            $table->foreignId('to_user_id')->nullable()->constrained('users')->nullOnDelete();

            $table->string('action_requested', 40);
            $table->text('remarks')->nullable();

            $table->foreignId('routed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('routed_at');

            $table->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('received_at')->nullable();

            $table->foreignId('acted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('acted_at')->nullable();
            $table->text('action_taken')->nullable();

            $table->foreignId('released_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('released_at')->nullable();

            // Remarks given when the hop was filed or returned.
            $table->text('closing_remarks')->nullable();

            $table->string('status', 20)->default('Routed')->index();
            $table->timestamps();

            $table->unique(['document_id', 'sequence']);
            $table->index(['to_type', 'to_unit_id']);
            $table->index(['to_division_id']);
            $table->index(['to_office_id']);
            $table->index(['to_user_id']);
        });
    }

    /**
     * Drop the table.
     */
    public function down(): void
    {
        Schema::dropIfExists('document_routings');
    }
};
