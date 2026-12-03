<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One change to a budget line or ledger entry (budget_audit_logs).
 * Rows are written by PapController and never edited. They feed the PAP
 * page's budget change log and its activity history. record_type /
 * record_id point at the BudgetAllocation or BudgetTransaction changed;
 * changes holds field => {old, new} pairs (old null for an addition, new
 * null for a deletion). No updated_at.
 */
class BudgetAuditLog extends Model
{
    // acting_by while an administrator acts as the user ("Act as").
    use Concerns\RecordsActingBy;

    public const TYPE_ALLOCATION = 'allocation';
    public const TYPE_TRANSACTION = 'transaction';

    public const CREATED = 'created';
    public const UPDATED = 'updated';
    public const DELETED = 'deleted';

    /** Columns that are money, for display with ₱. */
    public const MONEY_FIELDS = ['allocated_amount', 'amount'];

    /** Plain labels for the fields shown in the change log. */
    public const FIELD_LABELS = [
        'fund_source_id' => 'Fund source',
        'expense_class' => 'Expense class',
        'object_code' => 'Object code',
        'particulars' => 'Particulars',
        'allocated_amount' => 'Allotment',
        'remarks' => 'Remarks',
        'type' => 'Type',
        'transaction_date' => 'Date',
        'reference_no' => 'Reference no.',
        'amount' => 'Amount',
        'budget_allocation_id' => 'Budget line',
    ];

    protected $table = 'budget_audit_logs';

    public $timestamps = false;

    protected $fillable = [
        'pap_id',
        'record_type',
        'record_id',
        'action',
        'label',
        'changes',
        'user_id',
        'created_at',
    ];

    /** changes is stored as JSON (field => {old, new}); created_at is a datetime. */
    protected function casts(): array
    {
        return [
            'changes' => 'array',
            'created_at' => 'datetime',
        ];
    }

    /** The account the change was made as (see actorName() for acting). */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * Write one log row for $record. The record type comes from its class,
     * pap_id from the record, and the label (cut to the 255-character
     * column) defaults to labelFor().
     *
     * @param  string  $action  self::CREATED, self::UPDATED or self::DELETED
     * @param  array<string, array{old: mixed, new: mixed}>|null  $changes
     */
    public static function record(Model $record, string $action, ?array $changes, ?User $user, ?string $label = null): self
    {
        $type = $record instanceof BudgetTransaction ? self::TYPE_TRANSACTION : self::TYPE_ALLOCATION;

        return self::create([
            'pap_id' => $record->getAttribute('pap_id'),
            'record_type' => $type,
            'record_id' => $record->getKey(),
            'action' => $action,
            'label' => mb_substr((string) ($label ?? self::labelFor($record)), 0, 255),
            'changes' => $changes,
            'user_id' => $user?->id,
            'created_at' => now(),
        ]);
    }

    /**
     * Readable name of the changed record: "Obligation ORS-123" for a
     * ledger entry, the line label for a budget line, else "Class #id".
     */
    public static function labelFor(Model $record): string
    {
        if ($record instanceof BudgetTransaction) {
            return trim($record->type . ' ' . ($record->reference_no ?? ''));
        }

        return $record instanceof BudgetAllocation ? $record->label() : class_basename($record) . ' #' . $record->getKey();
    }

    /**
     * Old -> new for the given fields, comparing normalised values so
     * "250000" vs "250000.00" or a Carbon date vs "2026-11-03" are not
     * reported as changes.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return array<string, array{old: mixed, new: mixed}>
     */
    public static function diff(array $before, array $after): array
    {
        $changes = [];

        foreach ($after as $field => $new) {
            $old = $before[$field] ?? null;

            if (self::normalise($field, $old) !== self::normalise($field, $new)) {
                $changes[$field] = ['old' => self::normalise($field, $old), 'new' => self::normalise($field, $new)];
            }
        }

        return $changes;
    }

    /**
     * Comparable / storable form of a value: null for blank, money as a
     * 2-decimal string, dates as Y-m-d, other scalars as strings.
     */
    public static function normalise(string $field, mixed $value): mixed
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (in_array($field, self::MONEY_FIELDS, true)) {
            return number_format((float) $value, 2, '.', '');
        }

        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        return is_scalar($value) ? (string) $value : $value;
    }

    /** "Added", "Edited" or "Deleted" for the history list. */
    public function actionLabel(): string
    {
        return match ($this->action) {
            self::CREATED => 'Added',
            self::UPDATED => 'Edited',
            self::DELETED => 'Deleted',
            default => ucfirst((string) $this->action),
        };
    }

    /** "Entry" for a ledger entry, "Budget line" for an allocation. */
    public function recordLabel(): string
    {
        return $this->record_type === self::TYPE_TRANSACTION ? 'Entry' : 'Budget line';
    }
}
