<?php

namespace App\Services;

use App\Models\Document;
use App\Models\DocumentVersion;
use App\Models\FiscalYear;
use App\Models\GoogleDriveSetting;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * File handling for registered documents (Track C).
 *
 * Order of operations, so a Drive failure never loses the record:
 *   1. storeLocal(): copy the upload to the private 'local' disk
 *      (storage/app/private/documents/...) BEFORE the DB transaction.
 *   2. The controller writes the document / version rows in a transaction
 *      (and calls discardLocal() if it rolls back).
 *   3. pushToDrive(): AFTER commit, if Google Drive is connected, upload
 *      the file and switch the version to storage = drive. On any failure
 *      the local copy stays and a warning is returned for the user.
 *
 * Used by DocumentController (register, upload version, preview, download).
 * Collaborators: GoogleDriveService for Drive I/O, GoogleDriveSetting for
 * the connection, FiscalYear to pick the Drive folder.
 */
class DocumentFileStore
{
    public function __construct(private GoogleDriveService $drive) {}

    /**
     * Saves the upload under documents/{Y}/{m}/ on the private local disk
     * with a random UUID name (the original name is kept only as metadata,
     * so user-supplied names never reach the file system).
     *
     * @return array{path: string, original_name: string, mime_type: string, size: int}
     *
     * @throws RuntimeException when the disk refuses the write
     */
    public function storeLocal(UploadedFile $file): array
    {
        $extension = strtolower($file->getClientOriginalExtension() ?: $file->guessExtension() ?: 'bin');
        $name = Str::uuid()->toString().'.'.$extension;
        $directory = 'documents/'.now()->format('Y/m');

        $path = Storage::disk(DocumentVersion::LOCAL_DISK)->putFileAs($directory, $file, $name);

        if (! $path) {
            throw new RuntimeException('The file could not be saved on the server.');
        }

        return [
            'path' => $path,
            'original_name' => $file->getClientOriginalName(),
            'mime_type' => $file->getMimeType() ?: 'application/octet-stream',
            'size' => (int) $file->getSize(),
        ];
    }

    /**
     * Deletes a file saved by storeLocal() when the DB transaction that
     * should have recorded it failed. Null-safe.
     *
     * @param  array{path?: string}|null  $stored  storeLocal() result
     */
    public function discardLocal(?array $stored): void
    {
        if ($stored && ! empty($stored['path'])) {
            Storage::disk(DocumentVersion::LOCAL_DISK)->delete($stored['path']);
        }
    }

    /**
     * Whether a Google Drive connection is stored. Any error (e.g. the
     * settings table missing) counts as not connected, so uploads fall back
     * to local storage instead of failing.
     */
    public function driveConnected(): bool
    {
        try {
            return GoogleDriveSetting::current() !== null;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Upload a committed local version to Google Drive. Returns null on
     * success, or a plain-language notice explaining where the file is.
     *
     * The Drive file goes into the fiscal year's General Documents folder
     * for the document's classification (GoogleDriveService::
     * uploadGeneralDocument names it from the control number, plus " vN"
     * for later versions, the document number and the original name). On
     * success the version row is switched to the Drive file id, the local
     * copy is deleted and the document row is re-synced.
     */
    public function pushToDrive(Document $document, DocumentVersion $version, UploadedFile $file): ?string
    {
        if (! $this->driveConnected()) {
            return 'Google Drive is not connected, so the file was saved on the BROMS server. It can still be previewed and downloaded here.';
        }

        $fiscalYear = $this->fiscalYearFor($document);

        if (! $fiscalYear) {
            return 'No fiscal year covers this document date, so the file was saved on the BROMS server instead of Google Drive.';
        }

        try {
            $uploaded = $this->drive->uploadGeneralDocument(
                $file,
                $fiscalYear,
                $document->classification ?: 'Digital',
                $document->controlNumber().($version->version_no > 1 ? ' v'.$version->version_no : ''),
                $document->document_number ?: $document->controlNumber()
            );
        } catch (Throwable $e) {
            report($e);

            return 'The Google Drive upload failed ('.Str::limit($e->getMessage(), 140).'). The record is saved and the file is kept on the BROMS server.';
        }

        $localPath = $version->file_path;

        $version->forceFill([
            'storage' => DocumentVersion::STORAGE_DRIVE,
            'file_path' => $uploaded['id'],
        ])->save();

        Storage::disk(DocumentVersion::LOCAL_DISK)->delete($localPath);

        $this->syncDocument($document, $version);

        return null;
    }

    /** Copy the latest version's file fields onto the document row. */
    public function syncDocument(Document $document, DocumentVersion $version): void
    {
        // versions() is ordered newest first. If a newer version was added
        // meanwhile, the document row already points at it; leave it alone.
        $latest = $document->versions()->first();

        if ($latest && $latest->id !== $version->id) {
            return;
        }

        $document->forceFill([
            'file_path' => $version->file_path,
            'original_name' => $version->original_name,
            'mime_type' => $version->mime_type,
            'file_size' => $version->file_size,
            'file_storage' => $version->storage,
        ])->save();
    }

    /**
     * Raw bytes of a version, from the local disk or Google Drive. Used by
     * the preview and download actions.
     *
     * @throws RuntimeException when the file is unavailable
     */
    public function contents(DocumentVersion $version): string
    {
        if ($version->isLocal()) {
            $disk = Storage::disk(DocumentVersion::LOCAL_DISK);

            if (! $disk->exists($version->file_path)) {
                throw new RuntimeException('The stored file is missing from the server.');
            }

            return (string) $disk->get($version->file_path);
        }

        return $this->drive->downloadFile($version->file_path);
    }

    /**
     * Fiscal year whose date range covers the document date (else date
     * received, else today); falls back to the fiscal year numbered with
     * that calendar year. Null when neither exists.
     */
    private function fiscalYearFor(Document $document): ?FiscalYear
    {
        $date = $document->document_date ?? $document->date_received ?? now();

        return FiscalYear::whereDate('start_date', '<=', $date)
            ->whereDate('end_date', '>=', $date)
            ->first()
            ?? FiscalYear::where('year', (int) $date->format('Y'))->first();
    }
}
