<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A document's link to a related record (task or PAP).
 *
 * related_type holds a short key from TYPES ("task", "pap"); rows written
 * with a full class name are also understood.
 *
 * Table document_links. Created and removed from the document page
 * (DocumentController) and the PAP page (PapController); ReportService reads
 * them to list the documents linked to PAPs and tasks. This is a hand-rolled
 * polymorphic link, not an Eloquent morph relation, so related() resolves
 * the target itself.
 */
class DocumentLink extends Model
{
    /** Short related_type keys and the models they point to. */
    public const TYPES = [
        'task' => Task::class,
        'pap' => Pap::class,
    ];

    protected $table = 'document_links';

    public $timestamps = false;

    protected $fillable = [
        'document_id',
        'related_type',
        'related_id',
        'created_at',
    ];

    /**
     * Attribute casts.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
        ];
    }

    /** The document this link belongs to. */
    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class, 'document_id');
    }

    /**
     * The short type key ("task" / "pap") for this row, whether related_type
     * was stored as the key or as a full class name; null for an unknown type.
     */
    public function typeKey(): ?string
    {
        if (isset(self::TYPES[$this->related_type])) {
            return $this->related_type;
        }

        // Backwards compatibility: older rows stored the model class name.
        $key = array_search($this->related_type, self::TYPES, true);

        return $key === false ? null : $key;
    }

    /** The linked model, or null when it was deleted. */
    public function related(): ?Model
    {
        $key = $this->typeKey();

        if (! $key) {
            return null;
        }

        $class = self::TYPES[$key];

        return $class::query()->find($this->related_id);
    }
}
