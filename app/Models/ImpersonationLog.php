<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One "Act as" visit (App\Services\Impersonation). Written when an
 * administrator starts acting as someone and closed (ended_at, end_reason)
 * when they return to their own account. Listed in Settings > Access >
 * Act-as history.
 *
 * last_seen_at is refreshed about once a minute while the visit is active
 * (Impersonation::LOG_SEEN_EVERY), so Impersonation::closeStale() can close
 * a visit nobody stopped as idle. Rows are written only by
 * App\Services\Impersonation.
 */
class ImpersonationLog extends Model
{
    /** The administrator chose to return to their own account. */
    public const END_MANUAL = 'manual';

    /** The administrator signed out while acting. */
    public const END_LOGOUT = 'logout';

    /** No request for Impersonation::IDLE_MINUTES (also used by closeStale()). */
    public const END_IDLE = 'idle';

    /**
     * Stopped because the session no longer matched the log row, or the
     * administrator may no longer act as the target.
     */
    public const END_REVOKED = 'revoked';

    /** Plain labels for end_reason. */
    public const END_LABELS = [
        self::END_MANUAL => 'Returned to own account',
        self::END_LOGOUT => 'Signed out',
        self::END_IDLE => 'Stopped after no activity',
        self::END_REVOKED => 'Stopped: access changed',
    ];

    protected $table = 'impersonation_logs';

    protected $fillable = [
        'impersonator_id',
        'target_id',
        'reason',
        'ip',
        'user_agent',
        'started_at',
        'last_seen_at',
        'ended_at',
        'end_reason',
    ];

    /**
     * Attribute casts.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'ended_at' => 'datetime',
        ];
    }

    /** The administrator who acted as someone else. */
    public function impersonator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'impersonator_id');
    }

    /** The user whose account was used. */
    public function target(): BelongsTo
    {
        return $this->belongsTo(User::class, 'target_id');
    }

    /**
     * Plain-language reason the visit ended (END_LABELS); an unknown stored
     * reason is shown capitalised, and null means the visit is still open.
     */
    public function endLabel(): ?string
    {
        if ($this->end_reason === null) {
            return null;
        }

        return self::END_LABELS[$this->end_reason] ?? ucfirst((string) $this->end_reason);
    }

    /** "1 h 05 min", "12 min", "under a minute"; null while still open. */
    public function durationLabel(): ?string
    {
        if (! $this->ended_at || ! $this->started_at) {
            return null;
        }

        $minutes = (int) floor($this->started_at->diffInSeconds($this->ended_at, true) / 60);

        if ($minutes < 1) {
            return 'under a minute';
        }

        $hours = intdiv($minutes, 60);
        $rest = $minutes % 60;

        return $hours > 0 ? sprintf('%d h %02d min', $hours, $rest) : $minutes.' min';
    }
}
