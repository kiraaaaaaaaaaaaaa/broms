<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A per-user Google Drive OAuth connection (table google_drive_connections).
 *
 * Not used by the live Drive integration: BROMS stores files on one central
 * account held in GoogleDriveSetting. No code writes these rows; the table is
 * only reached through User::googleDriveConnection() and is cleared of other
 * users' rows by SystemModeService when data is reset. Tokens are encrypted
 * at rest and hidden from serialization.
 */
class GoogleDriveConnection extends Model
{
    protected $table = 'google_drive_connections';

    protected $fillable = [
        'user_id',
        'google_user_id',
        'google_email',
        'access_token',
        'refresh_token',
        'expires_at',
        'scopes',
        'connected_at',
        'root_folder_id',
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

    /** The BROMS user who owns this connection. */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
