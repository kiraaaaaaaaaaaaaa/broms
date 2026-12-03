<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Control-number counters, one row per classification prefix (I/O/D) and
 * year. The row was locked (SELECT ... FOR UPDATE) inside the
 * registration transaction so two clerks could not get the same number.
 * Superseded by id_sequences (2026_11_20_000100), which copied these rows;
 * numbering no longer reads or writes this table.
 */
return new class extends Migration
{
    /**
     * Create the table; skipped when it already exists.
     */
    public function up(): void
    {
        if (Schema::hasTable('document_sequences')) {
            return;
        }

        Schema::create('document_sequences', function (Blueprint $table) {
            $table->id();
            $table->string('prefix', 2);
            $table->unsignedSmallInteger('year');
            $table->unsignedInteger('last_number')->default(0);
            $table->timestamps();

            $table->unique(['prefix', 'year']);
        });
    }

    /**
     * Drop the table.
     */
    public function down(): void
    {
        Schema::dropIfExists('document_sequences');
    }
};
