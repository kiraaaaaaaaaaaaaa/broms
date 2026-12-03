<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Output categories under a program (removed with their program). Every PAP
 * references one (paps.output_category_id).
 */
return new class extends Migration
{
    /**
     * Create the output_categories table unless it already exists.
     */
    public function up(): void
    {
        if (! Schema::hasTable('output_categories')) {
            Schema::create('output_categories', function (Blueprint $table) {
                $table->id();
                $table->foreignId('program_id')
                    ->constrained('programs')
                    ->cascadeOnDelete();
                // Validated as globally unique (Rule::unique('output_categories', 'code')).
                $table->string('code', 60)->nullable()->unique();
                $table->string('name', 180);
                $table->text('description')->nullable();
                $table->boolean('is_active')->default(true)->index();

                // OutputCategory sets $timestamps = false; keep audit columns
                // filled by the database.
                $table->timestamp('created_at')->nullable()->useCurrent();
                $table->timestamp('updated_at')->nullable()->useCurrent()->useCurrentOnUpdate();

                $table->index('name');
            });
        }
    }

    /**
     * Drop the output_categories table.
     */
    public function down(): void
    {
        Schema::dropIfExists('output_categories');
    }
};
