<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The central Google Drive account BROMS stores files on (table
 * google_drive_settings, a single row with id 1).
 *
 * Written by GoogleDriveController's OAuth callback when an administrator
 * (or a holder of the google-drive.manage gate) connects Drive; read through
 * current() by GoogleDriveService, DocumentFileStore, GoogleDriveFolderController,
 * TaskController and DashboardMetrics. root_folder_id is the "BROMS" folder
 * (named "BRO360" on accounts set up before the rename) at the top of the
 * Drive folder tree. Tokens are encrypted at rest and
 * hidden from serialization.
 */
class GoogleDriveSetting extends Model
{
    protected $table = 'google_drive_settings';

    protected $fillable = [
        'connected_by',
        'google_user_id',
        'google_email',
        'access_token',
        'refresh_token',
        'expires_at',
        'scopes',
        'root_folder_id',
        'connected_at',
    ];

    protected $hidden = [
        'access_token',
        'refresh_token',
    ];

    /**
     * Attribute casts; OAuth tokens use Laravel's encrypted cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'refresh_token' => 'encrypted',
            'expires_at' => 'datetime',
            'connected_at' => 'datetime',
        ];
    }

    /** The BROMS user who connected the Drive account. */
    public function connectedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'connected_by');
    }

    /**
     * The central Drive connection, or null when Google Drive has not been
     * connected (callers then keep files on the BROMS server).
     */
    public static function current(): ?self
    {
        return static::query()->first();
    }
}
