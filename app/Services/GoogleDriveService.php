<?php

namespace App\Services;

use App\Models\FiscalYear;
use App\Models\GoogleDriveSetting;
use App\Models\Pap;
use App\Models\PapActivity;
use Google\Client;
use Google\Service\Drive;
use Google\Service\Drive\DriveFile;
use Google\Service\Exception;
use Illuminate\Http\UploadedFile;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

/**
 * File storage on the single, central Google Drive account BROMS is
 * connected to (google_drive_settings, one row; connected by an
 * administrator through the Google Drive settings page).
 *
 * Keeps the BROMS folder tree and records each folder id on its owner row
 * so it is only searched for once (offices that started under the old name
 * keep their "BRO360" root folder, see ROOT_FOLDER_NAMES):
 *
 *   BROMS/                                   google_drive_settings.root_folder_id
 *     FY {year}/                             fiscal_years.google_drive_folder_id
 *       {PAP code} - {PAP name}/             paps.google_drive_folder_id
 *         Activities/{activity title}/       paps.google_drive_activities_folder_id,
 *                                            pap_activities.google_drive_folder_id
 *           Liaison Proof/
 *         General Documents/                 paps.google_drive_general_folder_id
 *           Liaison Proof/
 *         Proof of Liaison/                  paps.google_drive_proof_folder_id
 *       General Documents/Incoming|Outgoing|Digital Files/
 *     General Tasks/FY {year}/[Liaison Proof/]
 *
 * Used by PapController (folders for a new PAP), TaskController (task
 * attachments, liaison proofs, downloads, trashing), DocumentFileStore
 * (incoming / outgoing / digital documents) and GoogleDriveFolderController
 * (root folder). It does no permission checks of its own: callers authorize
 * the user first. Drive API errors are not caught here (except a missing
 * registered root folder), so callers wrap calls and report failures.
 */
class GoogleDriveService
{
    /**
     * Names the root folder is looked up by, in order: the current name
     * first, then "BRO360", the system's former name, so an office folder
     * created before the rename is reused instead of duplicated. A new root
     * folder always gets the first name.
     */
    public const ROOT_FOLDER_NAMES = ['BROMS', 'BRO360'];

    /**
     * Retrieve the central Google Drive settings.
     *
     * @throws RuntimeException when no account has been connected yet
     */
    private function getCentralSetting(): GoogleDriveSetting
    {
        $setting = GoogleDriveSetting::current();

        if (! $setting) {
            throw new RuntimeException(
                'No central Google Drive account is connected. Please connect an account first.'
            );
        }

        return $setting;
    }

    /**
     * Get an authenticated Google Drive client for the central account (or
     * the given settings row). When the stored access token has expired it is
     * refreshed with the refresh token and the new token is saved back to
     * google_drive_settings.
     *
     * @throws RuntimeException when no account is connected, the stored token
     *                          is unreadable, the refresh token is missing, or
     *                          Google refuses the refresh (reconnect needed)
     */
    public function getClient(
        ?GoogleDriveSetting $setting = null
    ): Client {

        $setting = $setting ?? $this->getCentralSetting();

        $client = new Client;

        $client->setClientId(config('services.google_drive.client_id'));
        $client->setClientSecret(config('services.google_drive.client_secret'));
        $client->setRedirectUri(config('services.google_drive.redirect_uri'));

        // drive.file only: BROMS sees just the files and folders it created
        // (or that were opened with it), never the rest of the account. The
        // folder searches below therefore only find the folders BROMS created.
        $client->setScopes([
            Drive::DRIVE_FILE,
            'https://www.googleapis.com/auth/userinfo.email',
            'openid',
        ]);

        // The model automatically decrypts this value.
        $accessToken = json_decode(
            $setting->access_token,
            true
        );

        if (! is_array($accessToken)) {
            throw new RuntimeException(
                'Invalid stored Google access token. Please reconnect your Google account.'
            );
        }

        // Preserve the separately stored refresh token.
        if ($setting->refresh_token) {
            $accessToken['refresh_token'] = $setting->refresh_token;
        }

        $client->setAccessToken($accessToken);

        // Refresh expired access token.
        if ($client->isAccessTokenExpired()) {

            if (! $setting->refresh_token) {
                throw new RuntimeException(
                    'Google refresh token is missing. Please reconnect your Google account.'
                );
            }

            $newToken = $client->fetchAccessTokenWithRefreshToken(
                $setting->refresh_token
            );

            if (isset($newToken['error'])) {
                throw new RuntimeException(
                    'Unable to refresh Google access token: '
                        .($newToken['error_description'] ?? $newToken['error'])
                );
            }

            // Preserve existing token details if Google does not return them.
            $updatedToken = array_merge($accessToken, $newToken);

            $updatedToken['refresh_token'] = $setting->refresh_token;

            $client->setAccessToken($updatedToken);

            // Saving triggers automatic encryption through the model cast.
            $setting->access_token = json_encode($updatedToken);

            $setting->expires_at = now()->addSeconds(
                (int) ($newToken['expires_in'] ?? 3600)
            );

            $setting->save();
        }

        return $client;
    }

    /**
     * Create or retrieve the central "BROMS" root folder and return its id.
     * Uses the registered folder while it still exists and is not trashed;
     * otherwise reuses a "BROMS" (or legacy "BRO360") folder found on the
     * account or creates a "BROMS" one (findOrCreateRootFolder), and saves
     * the id to google_drive_settings.root_folder_id.
     */
    public function ensureRootFolder(
        ?GoogleDriveSetting $setting = null
    ): string {

        $setting = $setting ?? $this->getCentralSetting();

        $client = $this->getClient($setting);

        $drive = new Drive($client);

        // Check the registered root folder first.
        if ($setting->root_folder_id) {

            try {
                $folder = $drive->files->get(
                    $setting->root_folder_id,
                    ['fields' => 'id,name,mimeType,trashed']
                );

                if (
                    $folder->getMimeType() === 'application/vnd.google-apps.folder'
                    && ! $folder->getTrashed()
                ) {
                    return $folder->getId();
                }
            } catch (Exception $e) {
                // Registered folder is unavailable.
                // Continue to search or create a replacement.
            }
        }

        $folderId = $this->findOrCreateRootFolder($drive);

        // Save the central root folder ID.
        $setting->root_folder_id = $folderId;
        $setting->save();

        return $folderId;
    }

    /**
     * Id of the root folder on the account: the first non-trashed folder
     * named "BROMS", else one named "BRO360" (the former name), else a new
     * "BROMS" folder created here. Searches see only folders this app made
     * (drive.file scope). Does not save the id; ensureRootFolder() does.
     */
    public function findOrCreateRootFolder(Drive $drive): string
    {
        foreach (self::ROOT_FOLDER_NAMES as $name) {
            $results = $drive->files->listFiles([
                'q' => "name = '{$name}' and mimeType = 'application/vnd.google-apps.folder' and trashed = false",
                'spaces' => 'drive',
                'pageSize' => 100,
                'fields' => 'files(id,name)',
            ]);

            $files = $results->getFiles();

            if (count($files) > 0) {
                return $files[0]->getId();
            }
        }

        // None found: create a new root folder under the current name.
        $folder = new DriveFile([
            'name' => self::ROOT_FOLDER_NAMES[0],
            'mimeType' => 'application/vnd.google-apps.folder',
        ]);

        return $drive->files->create($folder, [
            'fields' => 'id,name',
        ])->getId();
    }

    /**
     * Find a non-trashed folder with this exact name directly inside the
     * parent folder, or create it there, and return its id. When several
     * folders share the name, the first one Drive returns is used.
     */
    public function findOrCreateFolder(
        string $name,
        string $parentFolderId
    ): string {

        $setting = $this->getCentralSetting();

        $drive = new Drive($this->getClient($setting));

        // Escape characters used in Google Drive search queries. Names come
        // from user input (PAP and activity titles), so an apostrophe must not
        // end the quoted string and change the query.
        $escapedName = str_replace(
            ['\\', "'"],
            ['\\\\', "\\'"],
            $name
        );

        $escapedParent = str_replace(
            ['\\', "'"],
            ['\\\\', "\\'"],
            $parentFolderId
        );

        $query = "name = '{$escapedName}'"
            ." and '{$escapedParent}' in parents"
            ." and mimeType = 'application/vnd.google-apps.folder'"
            .' and trashed = false';

        $results = $drive->files->listFiles([
            'q' => $query,
            'spaces' => 'drive',
            'pageSize' => 100,
            'fields' => 'files(id,name)',
        ]);

        $files = $results->getFiles();

        if (count($files) > 0) {
            return $files[0]->getId();
        }

        // Create folder inside its specified parent.
        $folder = new DriveFile([
            'name' => $name,
            'mimeType' => 'application/vnd.google-apps.folder',
            'parents' => [$parentFolderId],
        ]);

        $createdFolder = $drive->files->create($folder, [
            'fields' => 'id,name',
        ]);

        return $createdFolder->getId();
    }

    /**
     * Create or retrieve the "FY {year}" folder under the root folder and
     * return its id. The id is saved on fiscal_years.google_drive_folder_id
     * and reused as-is afterwards (not re-checked against Drive).
     */
    public function ensureFiscalYearFolder(
        FiscalYear $fiscalYear
    ): string {

        // Reuse an existing registered folder.
        if ($fiscalYear->google_drive_folder_id) {
            return $fiscalYear->google_drive_folder_id;
        }

        $rootFolderId = $this->ensureRootFolder();

        $folderName = 'FY '.$fiscalYear->year;

        $folderId = $this->findOrCreateFolder(
            $folderName,
            $rootFolderId
        );

        $fiscalYear->google_drive_folder_id = $folderId;
        $fiscalYear->save();

        return $folderId;
    }

    /**
     * Create or retrieve the PAP's folder ("{PAP code} - {name}", or the name
     * alone without a code) inside its fiscal year folder and return its id.
     * The id is saved on paps.google_drive_folder_id and reused afterwards.
     *
     * @throws RuntimeException when the PAP has no fiscal year
     */
    public function ensurePapFolder(Pap $pap): string
    {
        $pap->loadMissing('fiscalYear');

        if (! $pap->fiscalYear) {
            throw new RuntimeException(
                'The PAP does not have an assigned fiscal year.'
            );
        }

        // Reuse an existing registered folder.
        if ($pap->google_drive_folder_id) {
            return $pap->google_drive_folder_id;
        }

        $fiscalYearFolderId = $this->ensureFiscalYearFolder(
            $pap->fiscalYear
        );

        $folderName = $pap->pap_code
            ? $pap->pap_code.' - '.$pap->name
            : $pap->name;

        $folderId = $this->findOrCreateFolder(
            $folderName,
            $fiscalYearFolderId
        );

        $pap->google_drive_folder_id = $folderId;
        $pap->save();

        return $folderId;
    }

    /**
     * Create or retrieve the General Documents folders
     * under the existing fiscal year folder.
     *
     * Unlike the PAP folders, these ids are not stored: every call looks the
     * folders up again by name. Used for incoming, outgoing and digital
     * documents (uploadGeneralDocument).
     *
     * @return array{general_documents: string, incoming: string, outgoing: string, digital: string} folder ids
     */
    public function ensureGeneralDocumentFolders(
        FiscalYear $fiscalYear
    ): array {

        // Reuse the existing BROMS fiscal year folder.
        $fiscalYearFolderId = $this->ensureFiscalYearFolder(
            $fiscalYear
        );

        // Create or retrieve General Documents.
        $generalFolderId = $this->findOrCreateFolder(
            'General Documents',
            $fiscalYearFolderId
        );

        // Create or retrieve classification folders.
        $incomingFolderId = $this->findOrCreateFolder(
            'Incoming',
            $generalFolderId
        );

        $outgoingFolderId = $this->findOrCreateFolder(
            'Outgoing',
            $generalFolderId
        );

        $digitalFolderId = $this->findOrCreateFolder(
            'Digital Files',
            $generalFolderId
        );

        return [
            'general_documents' => $generalFolderId,
            'incoming' => $incomingFolderId,
            'outgoing' => $outgoingFolderId,
            'digital' => $digitalFolderId,
        ];
    }

    /**
     * Make sure the PAP folder and its "Activities", "General Documents" and
     * "Proof of Liaison" subfolders exist, storing any missing ids on the PAP.
     * Called by PapController right after a PAP is created, and before every
     * PAP-linked upload.
     *
     * @return array{activities: string, general_documents: string, proof_of_liaison: string} folder ids
     */
    public function ensurePapSubfolders(Pap $pap): array
    {
        $papFolderId = $this->ensurePapFolder($pap);

        if (! $pap->google_drive_activities_folder_id) {
            $pap->google_drive_activities_folder_id =
                $this->findOrCreateFolder('Activities', $papFolderId);
        }

        if (! $pap->google_drive_general_folder_id) {
            $pap->google_drive_general_folder_id =
                $this->findOrCreateFolder('General Documents', $papFolderId);
        }

        if (! $pap->google_drive_proof_folder_id) {
            $pap->google_drive_proof_folder_id =
                $this->findOrCreateFolder('Proof of Liaison', $papFolderId);
        }

        $pap->save();

        return [
            'activities' => $pap->google_drive_activities_folder_id,
            'general_documents' => $pap->google_drive_general_folder_id,
            'proof_of_liaison' => $pap->google_drive_proof_folder_id,
        ];
    }

    /**
     * Folder for General tasks (no PAP): {root}/General Tasks/{year label},
     * e.g. "General Tasks/FY 2026". With $subfolder (e.g. "Liaison Proof")
     * that folder is created inside it. Returns the id of the deepest folder.
     * Used by TaskController for attachments and liaison proofs of General
     * tasks; the ids are looked up by name each time, not stored.
     */
    public function ensureGeneralTaskFolder(string $yearLabel, ?string $subfolder = null): string
    {
        $generalFolderId = $this->findOrCreateFolder('General Tasks', $this->ensureRootFolder());
        $yearFolderId = $this->findOrCreateFolder($yearLabel, $generalFolderId);

        return $subfolder ? $this->findOrCreateFolder($subfolder, $yearFolderId) : $yearFolderId;
    }

    /**
     * Upload a file into a Drive folder; returns the stored file's details.
     * The file keeps the name it had on the uploader's computer.
     *
     * @return array{id:string, name:string, mime_type:?string, size:mixed, web_view_link:?string}
     */
    public function uploadToFolder(UploadedFile $file, string $folderId): array
    {
        $drive = new Drive($this->getClient());

        $uploadedFile = $drive->files->create(
            new DriveFile([
                'name' => $file->getClientOriginalName(),
                'parents' => [$folderId],
            ]),
            [
                'data' => file_get_contents($file->getRealPath()),
                'mimeType' => $file->getMimeType() ?: 'application/octet-stream',
                'uploadType' => 'multipart',
                'fields' => 'id,name,mimeType,size,webViewLink',
            ]
        );

        return [
            'id' => $uploadedFile->getId(),
            'name' => $uploadedFile->getName(),
            'mime_type' => $uploadedFile->getMimeType(),
            'size' => $uploadedFile->getSize(),
            'web_view_link' => $uploadedFile->getWebViewLink(),
        ];
    }

    /**
     * Upload a task attachment to the PAP's General Documents folder. Used
     * for PAP tasks that are not linked to an activity (TaskController).
     *
     * @return array{id:string, name:string, mime_type:?string, size:mixed, web_view_link:?string}
     */
    public function uploadTaskAttachment(
        UploadedFile $file,
        Pap $pap
    ): array {

        // Ensure the PAP folders exist.
        $folders = $this->ensurePapSubfolders($pap);

        $folderId = $folders['general_documents'];

        // Get authenticated central Drive client.
        $drive = new Drive($this->getClient());

        // Prepare file metadata.
        $fileMetadata = new DriveFile([
            'name' => $file->getClientOriginalName(),
            'parents' => [$folderId],
        ]);

        // Upload the file to Google Drive.
        $uploadedFile = $drive->files->create(
            $fileMetadata,
            [
                'data' => file_get_contents($file->getRealPath()),
                'mimeType' => $file->getMimeType() ?: 'application/octet-stream',
                'uploadType' => 'multipart',
                'fields' => 'id,name,mimeType,size,webViewLink',
            ]
        );

        return [
            'id' => $uploadedFile->getId(),
            'name' => $uploadedFile->getName(),
            'mime_type' => $uploadedFile->getMimeType(),
            'size' => $uploadedFile->getSize(),
            'web_view_link' => $uploadedFile->getWebViewLink(),
        ];
    }

    /**
     * Upload a task attachment into the activity's own folder under the PAP's
     * "Activities" folder (named after the activity title; created and stored on
     * pap_activities.google_drive_folder_id the first time). Used for tasks
     * linked to an activity (TaskController).
     *
     * Aborts with 404 when the activity does not belong to the PAP.
     *
     * @return array{id:string, name:string, mime_type:?string, size:mixed, web_view_link:?string}
     */
    public function uploadActivityAttachment(
        UploadedFile $file,
        Pap $pap,
        PapActivity $activity
    ): array {

        // Ensure the PAP folders exist.
        $folders = $this->ensurePapSubfolders($pap);

        // Verify that the activity belongs to this PAP.
        abort_unless(
            (int) $activity->pap_id === (int) $pap->id,
            404
        );

        // Find or create the activity's dedicated folder.
        if (! $activity->google_drive_folder_id) {
            $activityFolderId = $this->findOrCreateFolder(
                $activity->title,
                $folders['activities']
            );

            $activity->google_drive_folder_id = $activityFolderId;
            $activity->save();
        }

        $drive = new Drive($this->getClient());

        $fileMetadata = new DriveFile([
            'name' => $file->getClientOriginalName(),
            'parents' => [$activity->google_drive_folder_id],
        ]);

        $uploadedFile = $drive->files->create(
            $fileMetadata,
            [
                'data' => file_get_contents($file->getRealPath()),
                'mimeType' => $file->getMimeType() ?: 'application/octet-stream',
                'uploadType' => 'multipart',
                'fields' => 'id,name,mimeType,size,webViewLink',
            ]
        );

        return [
            'id' => $uploadedFile->getId(),
            'name' => $uploadedFile->getName(),
            'mime_type' => $uploadedFile->getMimeType(),
            'size' => $uploadedFile->getSize(),
            'web_view_link' => $uploadedFile->getWebViewLink(),
        ];
    }

    /**
     * Fetch a Drive file's raw contents (the whole file, in memory). Used to
     * stream task attachments and document versions back to the browser; the
     * caller checks access first.
     */
    public function downloadFile(string $fileId): string
    {
        $drive = new Drive($this->getClient());

        /** @var ResponseInterface $response */
        $response = $drive->files->get($fileId, [
            'alt' => 'media',
        ]);

        return $response->getBody()->getContents();
    }

    /**
     * Upload a liaison proof photo for a PAP task into a "Liaison Proof"
     * subfolder: inside the activity's folder when the task is linked to an
     * activity, otherwise inside the PAP's General Documents folder. Used by
     * TaskController when a liaison routing update carries a photo.
     *
     * Aborts with 404 when the activity does not belong to the PAP.
     *
     * @return array{id:string, name:string, mime_type:?string, size:mixed, web_view_link:?string}
     */
    public function uploadLiaisonProof(
        UploadedFile $file,
        Pap $pap,
        ?PapActivity $activity = null
    ): array {

        // Ensure the PAP folders exist.
        $folders = $this->ensurePapSubfolders($pap);

        // Default destination: General Documents.
        $parentFolderId = $folders['general_documents'];

        // If linked to an activity, use its dedicated folder.
        if ($activity) {

            abort_unless(
                (int) $activity->pap_id === (int) $pap->id,
                404
            );

            // Create the activity folder if it does not exist.
            if (! $activity->google_drive_folder_id) {
                $activity->google_drive_folder_id =
                    $this->findOrCreateFolder(
                        $activity->title,
                        $folders['activities']
                    );

                $activity->save();
            }

            $parentFolderId = $activity->google_drive_folder_id;
        }

        // Create or find the Liaison Proof subfolder.
        $liaisonFolderId = $this->findOrCreateFolder(
            'Liaison Proof',
            $parentFolderId
        );

        $drive = new Drive($this->getClient());

        $fileMetadata = new DriveFile([
            'name' => $file->getClientOriginalName(),
            'parents' => [$liaisonFolderId],
        ]);

        $uploadedFile = $drive->files->create(
            $fileMetadata,
            [
                'data' => file_get_contents($file->getRealPath()),
                'mimeType' => $file->getMimeType() ?: 'application/octet-stream',
                'uploadType' => 'multipart',
                'fields' => 'id,name,mimeType,size,webViewLink',
            ]
        );

        return [
            'id' => $uploadedFile->getId(),
            'name' => $uploadedFile->getName(),
            'mime_type' => $uploadedFile->getMimeType(),
            'size' => $uploadedFile->getSize(),
            'web_view_link' => $uploadedFile->getWebViewLink(),
        ];
    }

    /**
     * Upload an incoming, outgoing, or digital document
     * to its designated General Documents folder.
     *
     * The Drive file is named "{document code} - {document number} - {original
     * name}". Called by DocumentFileStore.
     *
     * @param  string  $classification  Incoming, Outgoing or Digital
     * @return array{id:string, name:string, mime_type:?string, size:mixed, web_view_link:?string, folder_id:string, original_name:string}
     *
     * @throws RuntimeException for any other classification
     */
    public function uploadGeneralDocument(
        UploadedFile $file,
        FiscalYear $fiscalYear,
        string $classification,
        string $documentCode,
        string $documentNumber
    ): array {

        $folders = $this->ensureGeneralDocumentFolders($fiscalYear);

        $folderKey = match ($classification) {
            'Incoming' => 'incoming',
            'Outgoing' => 'outgoing',
            'Digital' => 'digital',
            default => throw new RuntimeException(
                'Invalid document classification.'
            ),
        };

        $folderId = $folders[$folderKey];

        // Preserve the original filename and extension.
        $originalName = $file->getClientOriginalName();

        // Build the standardized Google Drive filename.
        $driveFileName = $documentCode
            .' - '
            .$documentNumber
            .' - '
            .$originalName;

        $drive = new Drive($this->getClient());

        $fileMetadata = new DriveFile([
            'name' => $driveFileName,
            'parents' => [$folderId],
        ]);

        $uploadedFile = $drive->files->create(
            $fileMetadata,
            [
                'data' => file_get_contents($file->getRealPath()),
                'mimeType' => $file->getMimeType()
                    ?: 'application/octet-stream',
                'uploadType' => 'multipart',
                'fields' => 'id,name,mimeType,size,webViewLink',
            ]
        );

        return [
            'id' => $uploadedFile->getId(),
            'name' => $uploadedFile->getName(),
            'mime_type' => $uploadedFile->getMimeType(),
            'size' => $uploadedFile->getSize(),
            'web_view_link' => $uploadedFile->getWebViewLink(),
            'folder_id' => $folderId,
            'original_name' => $originalName,
        ];
    }
}
