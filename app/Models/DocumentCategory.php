<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Lookup of document categories (table document_categories), picked when a
 * document is registered in the Documents module. DocumentController only
 * offers active categories in its forms, but keeps a document's current
 * category selectable on edit even after it is deactivated. Seeded by
 * DocumentCategorySeeder.
 */
class DocumentCategory extends Model
{
    protected $table = 'document_categories';

    public $timestamps = false;

    protected $fillable = [
        'name',
        'description',
        'is_active',
    ];

    /**
     * Attribute casts.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    /** Documents filed under this category (documents.category_id). */
    public function documents(): HasMany
    {
        return $this->hasMany(Document::class, 'category_id');
    }
}
