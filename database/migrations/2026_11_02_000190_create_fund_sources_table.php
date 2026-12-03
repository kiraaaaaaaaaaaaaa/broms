<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fund sources that PAPs and budget allocations draw from
 * (paps.fund_source_id, budget_allocations.fund_source_id).
 */
return new class extends Migration
{
    /**
     * Create the fund_sources table unless it already exists.
     */
    public function up(): void
    {
        if (! Schema::hasTable('fund_sources')) {
            Schema::create('fund_sources', function (Blueprint $table) {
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
     * Drop the fund_sources table.
     */
    public function down(): void
    {
        Schema::dropIfExists('fund_sources');
    }
};
