<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Document registry fields for registering incoming, outgoing and digital
 * documents: classification, system control number (document_code), the
 * reference number printed on the paper, subject, document date and date
 * received. Each column is guarded so partially migrated databases work.
 */
return new class extends Migration
{
    /**
     * Add each registry column that does not exist yet.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('documents', 'classification')) {
            Schema::table('documents', function (Blueprint $table) {
                // Document classification
                $table->enum('classification', ['Incoming', 'Outgoing', 'Digital'])
                    ->nullable()
                    ->after('category_id');
            });
        }

        if (! Schema::hasColumn('documents', 'document_code')) {
            Schema::table('documents', function (Blueprint $table) {
                // System-generated control number, e.g. I-2026-11-0007
                // (Document::nextControlNumber() / App\Services\IdGenerator)
                $table->string('document_code', 20)
                    ->nullable()
                    ->unique()
                    ->after('classification');
            });
        }

        if (! Schema::hasColumn('documents', 'document_number')) {
            Schema::table('documents', function (Blueprint $table) {
                // Reference number printed on the document
                $table->string('document_number', 150)
                    ->nullable()
                    ->after('document_code');
            });
        }

        if (! Schema::hasColumn('documents', 'subject')) {
            Schema::table('documents', function (Blueprint $table) {
                $table->string('subject', 500)
                    ->nullable()
                    ->after('document_number');
            });
        }

        foreach (['document_date', 'date_received'] as $column) {
            if (! Schema::hasColumn('documents', $column)) {
                Schema::table('documents', function (Blueprint $table) use ($column) {
                    $table->date($column)->nullable();
                });
            }
        }
    }

    /**
     * Drop the document_code unique index (if present), then whichever
     * registry columns exist.
     */
    public function down(): void
    {
        $indexes = array_column(Schema::getIndexes('documents'), 'name');

        if (in_array('documents_document_code_unique', $indexes, true)) {
            Schema::table('documents', function (Blueprint $table) {
                $table->dropUnique(['document_code']);
            });
        }

        $columns = array_values(array_filter(
            ['classification', 'document_code', 'document_number', 'subject', 'document_date', 'date_received'],
            fn ($column) => Schema::hasColumn('documents', $column)
        ));

        if ($columns) {
            Schema::table('documents', function (Blueprint $table) use ($columns) {
                $table->dropColumn($columns);
            });
        }
    }
};
