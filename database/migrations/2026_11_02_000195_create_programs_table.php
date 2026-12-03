<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Programs: the top of the PAP classification. Output categories belong to a
 * program, and every PAP references one (paps.program_id).
 */
return new class extends Migration
{
    /**
     * Create the programs table unless it already exists.
     */
    public function up(): void
    {
        if (! Schema::hasTable('programs')) {
            Schema::create('programs', function (Blueprint $table) {
                $table->id();
                $table->string('code', 60)->nullable()->unique();
                $table->string('name', 180);
                $table->text('description')->nullable();
                $table->boolean('is_active')->default(true)->index();
                $table->timestamps();

                $table->index('name');
            });
        }
    }

    /**
     * Drop the programs table.
     */
    public function down(): void
    {
        Schema::dropIfExists('programs');
    }
};
