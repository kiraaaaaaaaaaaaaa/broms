<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One uploaded file version of a registered document (table
 * document_versions), numbered per document by version_no.
 *
 * Files are first saved on the private local disk and then moved to Google
 * Drive when it is connected (App\Services\DocumentFileStore). `storage`
 * says where the file lives now, and file_path is the local disk path for
 * STORAGE_LOCAL or the Drive file id for STORAGE_DRIVE. DocumentController
 * uses effectiveMimeType() to decide whether a version can be previewed and
 * what Content-Type to send on download.
 */
class DocumentVersion extends Model
{
    protected $table = 'document_versions';

    public $timestamps = false;

    protected $fillable = [
        'document_id',
        'version_no',
        'file_path',
        'original_name',
        'file_size',
        'change_notes',
        'uploaded_by',
        'created_at',
        'storage',
        'mime_type',
    ];

    /** File is on Google Drive; file_path holds the Drive file id. */
    public const STORAGE_DRIVE = 'drive';

    /** File is on LOCAL_DISK; file_path holds the disk path. */
    public const STORAGE_LOCAL = 'local';

    /** Private disk used when Google Drive is not connected or fails. */
    public const LOCAL_DISK = 'local';

    /**
     * Attribute casts.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
            'file_size' => 'integer',
            'version_no' => 'integer',
        ];
    }

    /** The document this version belongs to. */
    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class, 'document_id');
    }

    /** User who uploaded this version. */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    /** True when the file is still on the BROMS server rather than Google Drive. */
    public function isLocal(): bool
    {
        return $this->storage === self::STORAGE_LOCAL;
    }

    /**
     * MIME type for preview / Content-Type. Version rows written before
     * mime_type existed have NULL there: fall back to the file extension
     * of this version, then to the parent document's type.
     */
    public function effectiveMimeType(): ?string
    {
        if ($this->mime_type) {
            return $this->mime_type;
        }

        // Only the previewable types are mapped; anything else falls through to the document.
        $fromExtension = match (strtolower(pathinfo((string) $this->original_name, PATHINFO_EXTENSION))) {
            'pdf' => 'application/pdf',
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            default => null,
        };

        return $fromExtension ?? $this->document?->mime_type;
    }

    /** "1.4 MB", "820 KB"; a dash when the size is unknown. */
    public function sizeLabel(): string
    {
        $bytes = (int) $this->file_size;

        if ($bytes <= 0) {
            return '—';
        }

        if ($bytes < 1024 * 1024) {
            return number_format($bytes / 1024, 0).' KB';
        }

        return number_format($bytes / 1024 / 1024, 1).' MB';
    }
}
