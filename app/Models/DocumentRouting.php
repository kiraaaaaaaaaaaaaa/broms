<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One routing hop of a document: from a unit/person to a unit/person, with
 * Received / Acted / Released stamps. See the migration
 * 2026_11_18_000110_create_document_routings_table for the column notes.
 *
 * Table document_routings, ordered per document by `sequence`. The first hop
 * (sequence 1, no origin) is written by DocumentController when a document is
 * registered; later hops and their stamps are written by
 * DocumentRoutingController (route, receive, act, release, file, return).
 * from_type / to_type are holder levels: "office" (shown as sector),
 * "division", "unit" or "user", with the matching *_id columns filled.
 * The *_acting_by columns record the administrator behind a stamp made
 * through "Act as".
 */
class DocumentRouting extends Model
{
    public const STATUS_ROUTED = 'Routed';

    public const STATUS_RECEIVED = 'Received';

    public const STATUS_ACTED = 'Acted';

    public const STATUS_RELEASED = 'Released';

    public const STATUS_FILED = 'Filed';

    public const STATUS_RETURNED = 'Returned';

    /** Choices for action_requested; DocumentRoutingController validates against this list. */
    public const ACTIONS_REQUESTED = [
        'For information',
        'For action',
        'For signature',
        'For comment',
        'For filing',
    ];

    protected $table = 'document_routings';

    protected $fillable = [
        'document_id', 'sequence',
        'from_type', 'from_office_id', 'from_division_id', 'from_unit_id', 'from_user_id',
        'to_type', 'to_office_id', 'to_division_id', 'to_unit_id', 'to_user_id',
        'action_requested', 'remarks',
        'routed_by', 'routed_at',
        'received_by', 'received_at',
        'acted_by', 'acted_at', 'action_taken',
        'released_by', 'released_at',
        'closing_remarks', 'status',
        'routed_acting_by', 'received_acting_by', 'acted_acting_by', 'released_acting_by',
    ];

    /**
     * Attribute casts.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sequence' => 'integer',
            'routed_at' => 'datetime',
            'received_at' => 'datetime',
            'acted_at' => 'datetime',
            'released_at' => 'datetime',
        ];
    }

    /** The document this hop belongs to. */
    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }

    /** Origin office (sector). */
    public function fromOffice(): BelongsTo
    {
        return $this->belongsTo(Office::class, 'from_office_id');
    }

    /** Origin division. */
    public function fromDivision(): BelongsTo
    {
        return $this->belongsTo(Division::class, 'from_division_id');
    }

    /** Origin organizational unit (section). */
    public function fromUnit(): BelongsTo
    {
        return $this->belongsTo(OrganizationalUnit::class, 'from_unit_id');
    }

    /** Origin person, when the hop came from a named user. */
    public function fromUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'from_user_id');
    }

    /** Destination office (sector). */
    public function toOffice(): BelongsTo
    {
        return $this->belongsTo(Office::class, 'to_office_id');
    }

    /** Destination division. */
    public function toDivision(): BelongsTo
    {
        return $this->belongsTo(Division::class, 'to_division_id');
    }

    /** Destination organizational unit (section). */
    public function toUnit(): BelongsTo
    {
        return $this->belongsTo(OrganizationalUnit::class, 'to_unit_id');
    }

    /** Destination person, when routed to a named user. */
    public function toUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'to_user_id');
    }

    /** User who routed the document on this hop. */
    public function routedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'routed_by');
    }

    /** User who stamped the hop as received. */
    public function receivedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    /** User who stamped the hop as acted on. */
    public function actedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acted_by');
    }

    /** User who released the document from this hop. */
    public function releasedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'released_by');
    }

    /**
     * The administrator who pressed the button while acting as the stamp's
     * user ("Act as", App\Services\Impersonation); null otherwise. The
     * received / acted / released variants below work the same way.
     */
    public function routedActingBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'routed_acting_by');
    }

    /** Administrator behind the Received stamp while acting as received_by. */
    public function receivedActingBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_acting_by');
    }

    /** Administrator behind the Acted stamp while acting as acted_by. */
    public function actedActingBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acted_acting_by');
    }

    /** Administrator behind the Released stamp while acting as released_by. */
    public function releasedActingBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'released_acting_by');
    }

    /** Display name of the destination, e.g. "Assessment Section". */
    public function toLabel(): string
    {
        return Document::targetLabel(
            $this->to_type,
            $this->toOffice,
            $this->toDivision,
            $this->toUnit,
            $this->toUser
        );
    }

    /** Display name of the origin. */
    public function fromLabel(): string
    {
        return Document::targetLabel(
            $this->from_type,
            $this->fromOffice,
            $this->fromDivision,
            $this->fromUnit,
            $this->fromUser
        );
    }

    /**
     * Destination as a holder array (same shape as Document::holderTarget()).
     *
     * @return array{type: ?string, office_id: ?int, division_id: ?int, unit_id: ?int, user_id: ?int}
     */
    public function toTarget(): array
    {
        return [
            'type' => $this->to_type,
            'office_id' => $this->to_office_id,
            'division_id' => $this->to_division_id,
            'unit_id' => $this->to_unit_id,
            'user_id' => $this->to_user_id,
        ];
    }

    /**
     * Origin as a holder array.
     *
     * @return array{type: ?string, office_id: ?int, division_id: ?int, unit_id: ?int, user_id: ?int}
     */
    public function fromTarget(): array
    {
        return [
            'type' => $this->from_type,
            'office_id' => $this->from_office_id,
            'division_id' => $this->from_division_id,
            'unit_id' => $this->from_unit_id,
            'user_id' => $this->from_user_id,
        ];
    }

    /**
     * Initials for a stamp, e.g. "Jamal Usman" -> "JU". Used by the routing
     * stamp partial and the routing slip: at most three letters, name
     * suffixes (Jr, Sr, II, III) skipped, and a dash when there is no user.
     */
    public static function initials(?User $user): string
    {
        if (! $user || ! $user->name) {
            return '—';
        }

        return collect(preg_split('/\s+/', trim($user->name)))
            ->filter()
            ->reject(fn ($part) => in_array(strtolower(rtrim($part, '.')), ['jr', 'sr', 'ii', 'iii'], true))
            ->map(fn ($part) => mb_strtoupper(mb_substr($part, 0, 1)))
            ->take(3)
            ->implode('');
    }
}
