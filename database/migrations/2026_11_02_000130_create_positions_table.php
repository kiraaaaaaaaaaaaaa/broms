<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Job positions (title, optional salary grade). Users hold a position, and a
 * workflow stage can name a position as its reviewer.
 */
return new class extends Migration
{
    /**
     * Create the positions table unless it already exists.
     */
    public function up(): void
    {
        if (! Schema::hasTable('positions')) {
            Schema::create('positions', function (Blueprint $table) {
                $table->id();
                $table->string('title', 180);
                $table->string('salary_grade', 30)->nullable();
                $table->boolean('is_active')->default(true)->index();
                $table->timestamps();

                $table->index('title');
            });
        }
    }

    /**
     * Drop the positions table.
     */
    public function down(): void
    {
        Schema::dropIfExists('positions');
    }
};
