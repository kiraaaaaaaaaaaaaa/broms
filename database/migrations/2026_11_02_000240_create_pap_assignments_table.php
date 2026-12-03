<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Users assigned to a PAP, one row per (PAP, user). No code writes to this
 * table yet; it exists for the Pap::assignments() relation.
 */
return new class extends Migration
{
    /**
     * Users assigned to a PAP (Pap::assignments() hasMany via pap_id).
     * The model is an empty stub, so the columns are a minimal, inferred design.
     */
    public function up(): void
    {
        if (Schema::hasTable('pap_assignments')) {
            return;
        }

        Schema::create('pap_assignments', function (Blueprint $table) {
            $table->id();

            $table->foreignId('pap_id')->constrained('paps')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();

            // e.g. Focal, Alternate Focal, Member (free text; no fixed set in code).
            $table->string('role', 50)->nullable();
            $table->text('remarks')->nullable();

            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamps();

            $table->unique(['pap_id', 'user_id']);
        });
    }

    /**
     * Drop the pap_assignments table.
     */
    public function down(): void
    {
        Schema::dropIfExists('pap_assignments');
    }
};
