<?php

namespace App\Models;

use App\Services\IdGenerator;
use App\Support\Roles;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Gate;

/**
 * A registered document (Incoming / Outgoing / Digital logbook entry).
 *
 * Visibility (scopeVisibleTo, DocumentPolicy::view) is derived from the
 * Sector > Division > Section hierarchy, not from the legacy `visibility`
 * column (kept for old rows, no longer used for access):
 *   - administrators see everything;
 *   - the uploader and the current holder person;
 *   - members of the owning unit and of every unit it was routed to
 *     (a hop to a section -> that section's members; to a division -> the
 *     division's members; to a sector -> the sector's members; to a person
 *     -> that person);
 *   - heads above those units: Supervisor (their section, or their
 *     division when they have no section), Division Head (their division),
 *     Sector Head (their sector / office);
 *   - anyone who routed, received or sent on one of its hops.
 *
 * Table: documents (soft deletes). The document moves through
 * TRANSITIONS as DocumentRouting hops; the holder_* columns say who has it
 * now and owner_* which unit registered it. The file columns (file_path,
 * original_name, mime_type, file_size, file_storage) mirror the latest
 * DocumentVersion, stored locally or on Google Drive (DocumentFileStore).
 * Used by DocumentController, DocumentRoutingController and DocumentPolicy.
 */
class Document extends Model
{
    use SoftDeletes;

    /** Role names that see and act on every document. */
    public const ADMIN_ROLES = Roles::ADMIN;

    /** Logbook a document belongs to; also picks its control-number prefix. */
    public const CLASSIFICATIONS = ['Incoming', 'Outgoing', 'Digital'];

    /** Default number prefixes; the ones in use are set in Settings > Numbering (IdGenerator). */
    public const PREFIXES = ['Incoming' => 'I', 'Outgoing' => 'O', 'Digital' => 'D'];

    /** tracking_status values. */
    public const STATUS_RECEIVED = 'Received';

    public const STATUS_ROUTED = 'Routed';

    public const STATUS_ACTED = 'Acted';

    public const STATUS_RELEASED = 'Released';

    public const STATUS_FILED = 'Filed';

    public const STATUS_RETURNED = 'Returned';

    public const STATUSES = ['Received', 'Routed', 'Acted', 'Released', 'Filed', 'Returned'];

    /** Statuses in which the document is still moving. */
    public const OPEN_STATUSES = ['Received', 'Routed', 'Acted', 'Returned'];

    /**
     * A document that is Routed or Received with no further action for more
     * than this many days is flagged "Overdue". Calendar days for now; the
     * office target is 3 working days (needs a holiday calendar).
     */
    public const OVERDUE_DAYS = 3;

    /**
     * Allowed routing actions per document status. Anything else is an
     * illegal transition (HTTP 422).
     *
     * Every document has a current hop: registration writes hop 1
     * ("logged in" at the owning unit, already Received). "return" sends
     * the document back to the previous holder as a new hop, which that
     * holder must mark received; it is not allowed on hop 1.
     */
    public const TRANSITIONS = [
        'Received' => ['route', 'act', 'release', 'file', 'return'],
        'Routed' => ['receive', 'return'],
        'Acted' => ['route', 'release', 'file'],
        'Returned' => ['receive'],
        'Released' => [],
        'Filed' => [],
    ];

    /** Status pill tones for statuses <x-status> does not map itself. */
    public const STATUS_TONES = [
        'Routed' => 'x-status--review',
        'Acted' => 'x-status--progress',
        'Filed' => 'x-status--success',
    ];

    protected $table = 'documents';

    protected $fillable = [
        'category_id',
        'title',
        'description',
        'original_name',
        'file_path',
        'mime_type',
        'file_size',
        'uploaded_by',
        'visibility',
        'classification',
        'document_code',
        'document_number',
        'subject',
        'document_date',
        'date_received',
        'sender',
        'recipient',
        'owner_office_id',
        'owner_division_id',
        'owner_unit_id',
        'tracking_status',
        'holder_type',
        'holder_office_id',
        'holder_division_id',
        'holder_unit_id',
        'holder_user_id',
        'status_changed_at',
        'released_at',
        'filed_at',
        'file_storage',
    ];

    /** Document and receipt dates as dates, file_size as an integer and the status / release / filing timestamps as datetimes. */
    protected function casts(): array
    {
        return [
            'document_date' => 'date',
            'date_received' => 'date',
            'file_size' => 'integer',
            'status_changed_at' => 'datetime',
            'released_at' => 'datetime',
            'filed_at' => 'datetime',
        ];
    }

    /* ------------------------------------------------------------------
     | Relations
     * ------------------------------------------------------------------ */

    /** Document category (DocumentCategory). */
    public function category(): BelongsTo
    {
        return $this->belongsTo(DocumentCategory::class, 'category_id');
    }

    /** Who registered the document. */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    /** Uploaded file versions, newest first. */
    public function versions(): HasMany
    {
        return $this->hasMany(DocumentVersion::class, 'document_id')
            ->orderByDesc('version_no');
    }

    /** The highest version_no, as a single relation (eager-loadable). */
    public function latestVersion(): HasOne
    {
        return $this->hasOne(DocumentVersion::class, 'document_id')->ofMany('version_no', 'max');
    }

    /** Routing hops in order; hop 1 is the registration. */
    public function routings(): HasMany
    {
        return $this->hasMany(DocumentRouting::class, 'document_id')->orderBy('sequence');
    }

    /** Links to related tasks and PAPs. */
    public function links(): HasMany
    {
        return $this->hasMany(DocumentLink::class, 'document_id');
    }

    /** Audit trail rows (views, downloads, edits, deletion). */
    public function accessLogs(): HasMany
    {
        return $this->hasMany(DocumentAccessLog::class, 'document_id');
    }

    /** Sector (office) that owns the document. */
    public function ownerOffice(): BelongsTo
    {
        return $this->belongsTo(Office::class, 'owner_office_id');
    }

    /** Division that owns the document, if any. */
    public function ownerDivision(): BelongsTo
    {
        return $this->belongsTo(Division::class, 'owner_division_id');
    }

    /** Section that owns the document, if any. */
    public function ownerUnit(): BelongsTo
    {
        return $this->belongsTo(OrganizationalUnit::class, 'owner_unit_id');
    }

    /** Sector (office) of the current holder. */
    public function holderOffice(): BelongsTo
    {
        return $this->belongsTo(Office::class, 'holder_office_id');
    }

    /** Division of the current holder, if any. */
    public function holderDivision(): BelongsTo
    {
        return $this->belongsTo(Division::class, 'holder_division_id');
    }

    /** Section of the current holder, if any. */
    public function holderUnit(): BelongsTo
    {
        return $this->belongsTo(OrganizationalUnit::class, 'holder_unit_id');
    }

    /** The person holding the document, when holder_type is "user". */
    public function holderUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'holder_user_id');
    }

    /* ------------------------------------------------------------------
     | Visibility
     * ------------------------------------------------------------------ */

    /** Whether $user holds one of ADMIN_ROLES (sees every document). */
    public static function isAdmin(User $user): bool
    {
        return $user->hasAnyRoleName(self::ADMIN_ROLES);
    }

    /**
     * Documents $user may open, following the rules in the class comment.
     * The logbook list uses it, and DocumentPolicy::view runs it for a
     * single document, so the hierarchy rules live in this one place.
     */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if (self::isAdmin($user)) {
            return $query;
        }

        $userId = (int) $user->id;

        return $query->where(function (Builder $q) use ($user, $userId) {
            $q->where('uploaded_by', $userId)
                ->orWhere('holder_user_id', $userId)
                ->orWhere(fn (Builder $o) => self::whereCovers($o, 'owner_', null, $user))
                ->orWhere(fn (Builder $o) => self::whereCovers($o, 'holder_', 'holder_type', $user))
                ->orWhereHas('routings', function (Builder $r) use ($user, $userId) {
                    $r->where(function (Builder $rr) use ($user, $userId) {
                        $rr->where('routed_by', $userId)
                            ->orWhere('received_by', $userId)
                            ->orWhere('from_user_id', $userId)
                            ->orWhere(fn (Builder $t) => self::whereCovers($t, 'to_', 'to_type', $user));
                    });
                });
        });
    }

    /**
     * SQL form of coversTarget(): the user is a member of the target unit,
     * or a head above it. $prefix is "owner_", "holder_" or "to_".
     * Without a type column (owner_*), the most specific non-null id is
     * the owning level.
     */
    private static function whereCovers(Builder $q, string $prefix, ?string $typeColumn, User $user): void
    {
        $roles = $user->roleNames();
        $unit = $user->organizational_unit_id;
        $division = $user->division_id;
        $office = $user->office_id;

        // Always start from a false condition so an empty user matches nothing.
        $q->whereRaw('1 = 0');

        if ($typeColumn) {
            $q->orWhere(fn ($w) => $w->where($typeColumn, 'user')->where($prefix.'user_id', $user->id));
            if ($unit) {
                $q->orWhere(fn ($w) => $w->where($typeColumn, 'unit')->where($prefix.'unit_id', $unit));
            }
            if ($division) {
                $q->orWhere(fn ($w) => $w->where($typeColumn, 'division')->where($prefix.'division_id', $division));
            }
            if ($office) {
                $q->orWhere(fn ($w) => $w->where($typeColumn, 'office')->where($prefix.'office_id', $office));
            }
        } else {
            if ($unit) {
                $q->orWhere($prefix.'unit_id', $unit);
            }
            if ($division) {
                $q->orWhere(fn ($w) => $w->whereNull($prefix.'unit_id')->where($prefix.'division_id', $division));
            }
            if ($office) {
                $q->orWhere(fn ($w) => $w->whereNull($prefix.'unit_id')->whereNull($prefix.'division_id')->where($prefix.'office_id', $office));
            }
        }

        if (in_array('Supervisor', $roles, true)) {
            if ($unit) {
                $q->orWhere($prefix.'unit_id', $unit);
            } elseif ($division) {
                $q->orWhere($prefix.'division_id', $division);
            }
        }

        if (in_array('Division Head', $roles, true) && $division) {
            $q->orWhere($prefix.'division_id', $division);
        }

        if (in_array('Sector Head', $roles, true) && $office) {
            $q->orWhere($prefix.'office_id', $office);
        }
    }

    /**
     * PHP form of whereCovers() for one target array
     * ['type', 'office_id', 'division_id', 'unit_id', 'user_id'].
     */
    public static function coversTarget(User $user, array $target): bool
    {
        if (self::isAdmin($user)) {
            return true;
        }

        $same = fn ($a, $b) => $a !== null && $b !== null && (int) $a === (int) $b;

        $type = $target['type'] ?? null;
        $unit = $user->organizational_unit_id;
        $division = $user->division_id;
        $office = $user->office_id;

        $member = match ($type) {
            'user' => $same($target['user_id'] ?? null, $user->id),
            'unit' => $same($target['unit_id'] ?? null, $unit),
            'division' => $same($target['division_id'] ?? null, $division),
            'office' => $same($target['office_id'] ?? null, $office),
            default => false,
        };

        if ($member) {
            return true;
        }

        $roles = $user->roleNames();

        if (in_array('Supervisor', $roles, true)) {
            if ($unit ? $same($target['unit_id'] ?? null, $unit) : $same($target['division_id'] ?? null, $division)) {
                return true;
            }
        }

        if (in_array('Division Head', $roles, true) && $same($target['division_id'] ?? null, $division)) {
            return true;
        }

        return in_array('Sector Head', $roles, true) && $same($target['office_id'] ?? null, $office);
    }

    /** Owner unit as a target array (type = most specific level set). */
    public function ownerTarget(): array
    {
        return [
            'type' => $this->owner_unit_id ? 'unit' : ($this->owner_division_id ? 'division' : ($this->owner_office_id ? 'office' : null)),
            'office_id' => $this->owner_office_id,
            'division_id' => $this->owner_division_id,
            'unit_id' => $this->owner_unit_id,
            'user_id' => null,
        ];
    }

    /** Current holder as a target array (same shape as ownerTarget()). */
    public function holderTarget(): array
    {
        return [
            'type' => $this->holder_type,
            'office_id' => $this->holder_office_id,
            'division_id' => $this->holder_division_id,
            'unit_id' => $this->holder_unit_id,
            'user_id' => $this->holder_user_id,
        ];
    }

    /**
     * Build a target array from a type and id, filling the higher levels.
     * Returns null when the record does not exist or is inactive, so a
     * document can only be sent to active units and people.
     *
     * @param  string  $type  "office", "division", "unit" or "user"
     */
    public static function resolveTarget(string $type, int $id): ?array
    {
        switch ($type) {
            case 'office':
                $office = Office::where('is_active', true)->find($id);

                return $office ? ['type' => 'office', 'office_id' => $office->id, 'division_id' => null, 'unit_id' => null, 'user_id' => null] : null;

            case 'division':
                $division = Division::where('is_active', true)->find($id);

                return $division ? ['type' => 'division', 'office_id' => $division->office_id, 'division_id' => $division->id, 'unit_id' => null, 'user_id' => null] : null;

            case 'unit':
                $unit = OrganizationalUnit::with('division')->where('is_active', true)->find($id);

                return $unit ? ['type' => 'unit', 'office_id' => $unit->division?->office_id, 'division_id' => $unit->division_id, 'unit_id' => $unit->id, 'user_id' => null] : null;

            case 'user':
                $person = User::where('is_active', true)->find($id);

                return $person ? ['type' => 'user', 'office_id' => $person->office_id, 'division_id' => $person->division_id, 'unit_id' => $person->organizational_unit_id, 'user_id' => $person->id] : null;
        }

        return null;
    }

    /**
     * Who is told when the document arrives at $target (routed there, or
     * returned there): the person for a person; the section's members for
     * a section; for a division, its Division Head(s) and the members
     * placed in the division without a section; for a sector, its Sector
     * Head(s) and the members placed in the sector without a division.
     * Only active people who can open the document (DocumentPolicy::view),
     * never $except (the person who routed or returned it).
     *
     * @return Collection<int, User>
     */
    public function notifyRecipients(array $target, ?User $except = null): Collection
    {
        $id = fn (string $key) => isset($target[$key]) ? (int) $target[$key] : null;

        $query = User::query()->where('is_active', true);

        switch ($target['type'] ?? null) {
            case 'user':
                $query->whereKey($id('user_id'));
                break;

            case 'unit':
                $query->where('organizational_unit_id', $id('unit_id'));
                break;

            case 'division':
                $division = $id('division_id');
                $query->where('division_id', $division)->where(function (Builder $q) {
                    $q->whereNull('organizational_unit_id')
                        ->orWhereHas('roles', fn (Builder $r) => $r->where('name', 'Division Head'));
                });
                break;

            case 'office':
                $office = $id('office_id');
                $query->where('office_id', $office)->where(function (Builder $q) {
                    $q->whereNull('division_id')
                        ->orWhereHas('roles', fn (Builder $r) => $r->where('name', 'Sector Head'));
                });
                break;

            default:
                return new Collection;
        }

        // The 200 cap bounds the per-person policy checks that follow.
        return $query
            ->when($except, fn (Builder $q) => $q->whereKeyNot($except->getKey()))
            ->orderBy('id')
            ->limit(200)
            ->get()
            ->filter(fn (User $person) => Gate::forUser($person)->allows('view', $this))
            ->values();
    }

    /**
     * Owner / holder columns for a newly registered document: owner_* copy
     * the registering user's sector, division and section, and the document
     * is held at their most specific unit (holder_type section, else
     * division, else sector). A user with no placement holds it personally
     * (holder_type 'user'), and the owner columns stay empty.
     */
    public static function ownershipFor(User $user): array
    {
        $type = $user->organizational_unit_id ? 'unit' : ($user->division_id ? 'division' : ($user->office_id ? 'office' : 'user'));

        return [
            'owner_office_id' => $user->office_id,
            'owner_division_id' => $user->division_id,
            'owner_unit_id' => $user->organizational_unit_id,
            'holder_type' => $type,
            'holder_office_id' => $user->office_id,
            'holder_division_id' => $user->division_id,
            'holder_unit_id' => $user->organizational_unit_id,
            'holder_user_id' => $type === 'user' ? $user->id : null,
        ];
    }

    /** Holder columns for a target array. */
    public static function holderColumns(array $target): array
    {
        return [
            'holder_type' => $target['type'],
            'holder_office_id' => $target['office_id'],
            'holder_division_id' => $target['division_id'],
            'holder_unit_id' => $target['unit_id'],
            'holder_user_id' => $target['user_id'],
        ];
    }

    /* ------------------------------------------------------------------
     | Display helpers
     * ------------------------------------------------------------------ */

    /** Name of a holder or destination by type, with a fallback when missing. */
    public static function targetLabel(?string $type, ?Office $office, ?Division $division, ?OrganizationalUnit $unit, ?User $user): string
    {
        return match ($type) {
            'user' => $user?->name ?? 'Unknown person',
            'unit' => $unit?->name ?? 'Unknown section',
            'division' => $division?->name ?? 'Unknown division',
            'office' => $office?->name ?? 'Unknown sector',
            default => '—',
        };
    }

    /** "Assessment Section" / "Jamal Usman" — who has it now. */
    public function holderLabel(): string
    {
        return self::targetLabel($this->holder_type, $this->holderOffice, $this->holderDivision, $this->holderUnit, $this->holderUser);
    }

    /** Context under the holder, e.g. "Revenue Operations Division". */
    public function holderContext(): ?string
    {
        return match ($this->holder_type) {
            'user' => $this->holderUnit?->name ?? $this->holderDivision?->name,
            'unit' => $this->holderDivision?->name,
            'division' => $this->holderOffice?->name,
            default => null,
        };
    }

    /** Name of the owning unit. */
    public function ownerLabel(): string
    {
        $t = $this->ownerTarget();

        return self::targetLabel($t['type'], $this->ownerOffice, $this->ownerDivision, $this->ownerUnit, null);
    }

    /**
     * Number shown everywhere: the control number (document_code), else the
     * document's own reference no., else "DOC-0001" from the id.
     */
    public function controlNumber(): string
    {
        return $this->document_code
            ?: ($this->document_number ?: 'DOC-'.str_pad((string) $this->id, 4, '0', STR_PAD_LEFT));
    }

    /** Subject, falling back to title on rows registered without one. */
    public function displaySubject(): string
    {
        return $this->subject ?: $this->title;
    }

    /** Tracking status; a row without one counts as Received. */
    public function status(): string
    {
        return $this->tracking_status ?: self::STATUS_RECEIVED;
    }

    /** Extra CSS class for the status pill, or "" when <x-status> maps it. */
    public function statusToneClass(): string
    {
        return self::STATUS_TONES[$this->status()] ?? '';
    }

    /** Released or Filed: the document has left the routing flow. */
    public function isClosed(): bool
    {
        return in_array($this->status(), [self::STATUS_RELEASED, self::STATUS_FILED], true);
    }

    /**
     * Why the details cannot be edited, or null when they can. Checked in
     * the controller (not the policy) so administrators, who pass every
     * Gate check, are held to it too.
     */
    public function editBlocker(): ?string
    {
        if ($this->isClosed()) {
            return "{$this->controlNumber()} is {$this->status()}, so its details are on file and can no longer be edited.";
        }

        return null;
    }

    /**
     * Why the document cannot be deleted, or null when it can. Only a
     * document that is still at its first hop (just logged in, never
     * routed, released or filed) can be deleted.
     */
    public function deleteBlocker(): ?string
    {
        $hops = $this->relationLoaded('routings') ? $this->routings->count() : $this->routings()->count();

        if ($hops > 1) {
            return "Documents that have been routed can't be deleted; file or return them instead.";
        }

        if ($this->isClosed()) {
            return "{$this->controlNumber()} is {$this->status()}. Released and filed documents stay on file and can't be deleted.";
        }

        return null;
    }

    /**
     * Routing actions allowed from the current status (TRANSITIONS).
     *
     * @return array<int, string>
     */
    public function allowedActions(): array
    {
        return self::TRANSITIONS[$this->status()] ?? [];
    }

    /** Whether $action is a legal transition from the current status. */
    public function allows(string $action): bool
    {
        return in_array($action, $this->allowedActions(), true);
    }

    /** When the document entered the office (or was registered). */
    public function inOfficeSince(): CarbonInterface
    {
        return $this->date_received ?? $this->created_at ?? now();
    }

    /** Days from arrival until release / filing, or until today while open. */
    public function daysInOffice(): int
    {
        $end = $this->released_at ?? $this->filed_at ?? now();

        return max(0, (int) $this->inOfficeSince()->copy()->startOfDay()->diffInDays($end->copy()->startOfDay()));
    }

    /** Whole days since the last status change (or registration). */
    public function daysSinceLastAction(): int
    {
        $since = $this->status_changed_at ?? $this->created_at ?? now();

        return max(0, (int) $since->copy()->startOfDay()->diffInDays(now()->startOfDay()));
    }

    /**
     * Routed or Received with no status change for more than OVERDUE_DAYS.
     * Same rule as scopeOverdue().
     */
    public function isOverdue(): bool
    {
        return in_array($this->status(), [self::STATUS_ROUTED, self::STATUS_RECEIVED], true)
            && ($this->status_changed_at ?? $this->created_at)?->lt(now()->subDays(self::OVERDUE_DAYS));
    }

    /** SQL form of isOverdue(), for counts, filters and badges. */
    public function scopeOverdue(Builder $query): Builder
    {
        $cutoff = now()->subDays(self::OVERDUE_DAYS);

        return $query->whereIn('tracking_status', [self::STATUS_ROUTED, self::STATUS_RECEIVED])
            ->where(function (Builder $q) use ($cutoff) {
                $q->where('status_changed_at', '<', $cutoff)
                    ->orWhere(fn ($w) => $w->whereNull('status_changed_at')->where('created_at', '<', $cutoff));
            });
    }

    /** Logbook date by direction: received (in), released (out), dated (digital). */
    public function logbookDate(): ?CarbonInterface
    {
        return match ($this->classification) {
            'Incoming' => $this->date_received ?? $this->created_at,
            'Outgoing' => $this->released_at ?? $this->document_date ?? $this->created_at,
            default => $this->document_date ?? $this->created_at,
        };
    }

    /* ------------------------------------------------------------------
     | Control numbers
     * ------------------------------------------------------------------ */

    /**
     * Next control number, e.g. I-2026-11-0007, in the format set in
     * Settings > System settings > Numbering (App\Services\IdGenerator; by
     * default prefix, year, month and a 4-digit sequence per prefix per
     * year). MUST be called inside a DB transaction: the counter row is
     * locked until commit, and numbers already on file (trashed rows
     * included, any month of the counter's year) are skipped.
     *
     * @param  array{division?: mixed, fiscal_year?: int|null}  $ctx  values for {DIV} / {FY}
     */
    public static function nextControlNumber(string $classification, ?CarbonInterface $at = null, array $ctx = []): string
    {
        $entity = IdGenerator::DOCUMENT_ENTITIES[$classification] ?? IdGenerator::DIGITAL;

        return IdGenerator::next($entity, ['date' => $at ?? now()] + $ctx);
    }
}
