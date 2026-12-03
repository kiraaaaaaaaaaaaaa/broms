<?php

namespace App\Http\Controllers;

use App\Models\GoogleDriveSetting;
use App\Services\GoogleDriveService;
use Illuminate\Http\Request;
use Throwable;

/**
 * Google Drive settings page: shows the central Drive connection
 * (GoogleDriveSetting) and creates the BROMS root folder that every task,
 * activity and document folder is created under.
 *
 * Only users with google-drive.manage, and never while acting as someone
 * else (route middleware in routes/web.php). Drive calls go through
 * GoogleDriveService.
 */
class GoogleDriveFolderController extends Controller
{
    /** Drive API wrapper bound to the central connection. */
    protected GoogleDriveService $googleDrive;

    /** Inject the Drive service. */
    public function __construct(GoogleDriveService $googleDrive)
    {
        $this->googleDrive = $googleDrive;
    }

    /**
     * Display central Google Drive connection and folder information.
     *
     * Route: GET /google/drive/folders (google.drive.folders.index). Returns
     * the "google-drive.index" view; $connection is null when no account
     * is connected.
     */
    public function index(Request $request)
    {
        $connection = GoogleDriveSetting::current();

        return view('google-drive.index', compact('connection'));
    }

    /**
     * Create or retrieve the central BROMS root folder. Reuses the stored
     * folder while it still exists in Drive (not trashed); otherwise
     * GoogleDriveService::ensureRootFolder() reuses a "BROMS" folder (or one
     * named "BRO360", the former name) on the account or creates a "BROMS"
     * one, and saves its id.
     *
     * Route: POST /google/drive/folders/root (google.drive.folders.root.create).
     * Redirects back with the folder id, or an error when no account is
     * connected or Drive refuses (the exception is reported to the log).
     */
    public function createRootFolder(Request $request)
    {
        $connection = GoogleDriveSetting::current();

        if (! $connection) {
            return back()->with(
                'error',
                'No central Google Drive account is connected. Please connect an account first.'
            );
        }

        try {
            $folderId = $this->googleDrive->ensureRootFolder($connection);

            return back()->with(
                'success',
                'BROMS central Google Drive folder is ready. Folder ID: '.$folderId
            );

        } catch (Throwable $e) {

            report($e);

            return back()->with(
                'error',
                'Unable to create or access the central BROMS folder. Please check the Google Drive connection and permissions.'
            );
        }
    }
}
