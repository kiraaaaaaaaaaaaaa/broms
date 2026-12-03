<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * PAP lifecycle lookup: Draft, Approved, Ongoing, Completed, Cancelled.
 *
 * Table pap_statuses, referenced by paps.status_id. The PAP form offers
 * active statuses ordered by sort_order; status pills use the shared tones
 * from pill().
 */
class PapStatus extends Model
{
    protected $table = 'pap_statuses';

    protected $fillable = [
        'name',
        'description',
        'color',
        'sort_order',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    /** PAPs currently in this status. */
    public function paps(): HasMany
    {
        return $this->hasMany(Pap::class, 'status_id');
    }

    /**
     * Arguments for <x-status> so PAP statuses reuse the shared pill tones:
     * [status the component understands, label to show]. An unknown or
     * custom status gets the neutral Pending tone with its own name.
     *
     * @return array{0:string, 1:string}
     */
    public static function pill(?string $name): array
    {
        $name = $name ?: 'Unspecified';

        return match ($name) {
            'Draft' => ['Pending', 'Draft'],
            'Approved' => ['Received', 'Approved'],
            'Ongoing' => ['In Progress', 'Ongoing'],
            'Completed' => ['Completed', 'Completed'],
            'Cancelled' => ['Cancelled', 'Cancelled'],
            default => ['Pending', $name],
        };
    }
}
