<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Number counters for App\Services\IdGenerator: one row per entity
 * (incoming, outgoing, digital, task, pap) and scope_key ("2026",
 * "2026-11" or "all", from the reset rule). Replaces document_sequences
 * (prefix + year), whose rows are copied over so document numbers carry on
 * where they stopped. document_sequences is left in place, unused.
 */
return new class extends Migration
{
    /** document_sequences prefix => IdGenerator entity. */
    private const PREFIX_TO_ENTITY = ['I' => 'incoming', 'O' => 'outgoing', 'D' => 'digital'];

    /**
     * Create id_sequences if missing, then copy each document_sequences row
     * into the matching entity/year counter, keeping the higher last_number
     * when that counter already exists.
     */
    public function up(): void
    {
        if (! Schema::hasTable('id_sequences')) {
            Schema::create('id_sequences', function (Blueprint $table) {
                $table->id();
                $table->string('entity', 30);
                $table->string('scope_key', 20);
                $table->unsignedInteger('last_number')->default(0);
                $table->timestamps();

                $table->unique(['entity', 'scope_key']);
            });
        }

        if (! Schema::hasTable('document_sequences')) {
            return;
        }

        foreach (DB::table('document_sequences')->get() as $row) {
            $entity = self::PREFIX_TO_ENTITY[$row->prefix] ?? null;

            if ($entity === null) {
                continue;
            }

            $existing = DB::table('id_sequences')
                ->where('entity', $entity)
                ->where('scope_key', (string) $row->year)
                ->first();

            if ($existing) {
                DB::table('id_sequences')->where('id', $existing->id)->update([
                    'last_number' => max((int) $existing->last_number, (int) $row->last_number),
                    'updated_at' => now(),
                ]);

                continue;
            }

            DB::table('id_sequences')->insert([
                'entity' => $entity,
                'scope_key' => (string) $row->year,
                'last_number' => (int) $row->last_number,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    /**
     * Drop id_sequences; document_sequences was not changed by up().
     */
    public function down(): void
    {
        Schema::dropIfExists('id_sequences');
    }
};
