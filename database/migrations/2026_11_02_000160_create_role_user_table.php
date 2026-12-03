<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pivot that gives users their roles (many-to-many). A row is removed when
 * either its role or its user is deleted.
 */
return new class extends Migration
{
    /**
     * Create the role_user pivot unless it already exists.
     */
    public function up(): void
    {
        if (! Schema::hasTable('role_user')) {
            Schema::create('role_user', function (Blueprint $table) {
                $table->foreignId('role_id')
                    ->constrained('roles')
                    ->cascadeOnDelete();
                $table->foreignId('user_id')
                    ->constrained('users')
                    ->cascadeOnDelete();

                // Role::users() reads ->withPivot('created_at'), but sync()
                // is called without withTimestamps(), so default in the DB.
                $table->timestamp('created_at')->nullable()->useCurrent();
                $table->timestamp('updated_at')->nullable()->useCurrent()->useCurrentOnUpdate();

                $table->primary(['role_id', 'user_id']);
                $table->index('user_id');
            });
        }
    }

    /**
     * Drop the role_user pivot, removing every role assignment.
     */
    public function down(): void
    {
        Schema::dropIfExists('role_user');
    }
};
