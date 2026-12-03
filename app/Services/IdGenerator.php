<?php

namespace App\Services;

use App\Models\Division;
use App\Models\FiscalYear;
use App\Models\SystemSetting;
use App\Support\Like;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use App\Models\User;
use RuntimeException;
use Throwable;

/**
 * Control numbers for documents, tasks and PAPs (Settings > System settings
 * > Numbering).
 *
 * Each kind of record has a prefix, a format and a reset rule, stored in
 * system_settings (numbering.{entity}.prefix|template|reset). A format is
 * built from tokens:
 *
 *   {PREFIX}  the prefix (I, O, D, TSK, PAP by default)
 *   {YYYY}    year, 4 digits        {YY}  year, 2 digits
 *   {MM}      month, 01-12          {FY}  fiscal year (active one by default)
 *   {DIV}     division code (letters and digits, at most 6; GEN when none)
 *   {SEQ:n}   running number, zero-padded to n digits (3-6)
 *
 * The defaults reproduce the numbers BROMS always printed:
 *   I-2026-11-0007 (documents, counter per year), TSK-2026-0043, PAP-2026-007.
 *
 * Counters live in id_sequences, one row per entity and scope_key, where the
 * scope key follows the reset rule (2026, 2026-11 or "all"). next() locks the
 * counter row (SELECT ... FOR UPDATE) and skips numbers already on file, so a
 * restored backup, an imported row, a manual PAP code or a reset counter never
 * produces a duplicate. A number is "taken" anywhere in its scope: with a
 * yearly counter, I-2026-03-0004 blocks 0004 for every month of 2026.
 *
 * Callers: Document, Task and PapController issue numbers with next();
 * SystemSettingsController validates and saves formats; SearchController,
 * DocumentController and Task search read typed codes back with matches() /
 * codesFor(); views use example() for placeholders. Static only, no state.
 */
final class IdGenerator
{
    public const INCOMING = 'incoming';

    public const OUTGOING = 'outgoing';

    public const DIGITAL = 'digital';

    public const TASK = 'task';

    public const PAP = 'pap';

    /** The three document entities, by Document::CLASSIFICATIONS value. */
    public const DOCUMENT_ENTITIES = [
        'Incoming' => self::INCOMING,
        'Outgoing' => self::OUTGOING,
        'Digital' => self::DIGITAL,
    ];

    public const RESET_YEARLY = 'yearly';

    public const RESET_MONTHLY = 'monthly';

    public const RESET_NEVER = 'never';

    /** Reset rules with plain-language labels. */
    public const RESETS = [
        self::RESET_YEARLY => 'Every year (back to 1 each January)',
        self::RESET_MONTHLY => 'Every month (back to 1 on the 1st)',
        self::RESET_NEVER => 'Never (one running number)',
    ];

    /** Tokens with plain-language help, in the order the token picker shows them. */
    public const TOKENS = [
        '{PREFIX}' => 'Prefix',
        '{YYYY}' => 'Year (2026)',
        '{YY}' => 'Year, short (26)',
        '{MM}' => 'Month (01 to 12)',
        '{FY}' => 'Fiscal year',
        '{DIV}' => 'Division code',
        '{SEQ:4}' => 'Running number (0001)',
    ];

    public const MAX_TEMPLATE = 40;

    public const MAX_PREFIX = 10;

    public const MIN_DIGITS = 3;

    public const MAX_DIGITS = 6;

    /** {DIV} is cut to this many characters. */
    public const DIV_LENGTH = 6;

    /** {DIV} for a record without a division. */
    public const DIV_FALLBACK = 'GEN';

    /** Characters allowed outside the tokens (and in prefixes): A-Z 0-9 - / _ . */
    private const ALLOWED_PATTERN = '/^[A-Z0-9\-\/_.]*$/';

    /**
     * Defaults and storage per entity. "max" is the length of the column the
     * number is saved in.
     */
    public const ENTITIES = [
        self::INCOMING => [
            'label' => 'Incoming documents',
            'prefix' => 'I',
            'template' => '{PREFIX}-{YYYY}-{MM}-{SEQ:4}',
            'reset' => self::RESET_YEARLY,
            'table' => 'documents',
            'column' => 'document_code',
            'max' => 20,
        ],
        self::OUTGOING => [
            'label' => 'Outgoing documents',
            'prefix' => 'O',
            'template' => '{PREFIX}-{YYYY}-{MM}-{SEQ:4}',
            'reset' => self::RESET_YEARLY,
            'table' => 'documents',
            'column' => 'document_code',
            'max' => 20,
        ],
        self::DIGITAL => [
            'label' => 'Digital documents',
            'prefix' => 'D',
            'template' => '{PREFIX}-{YYYY}-{MM}-{SEQ:4}',
            'reset' => self::RESET_YEARLY,
            'table' => 'documents',
            'column' => 'document_code',
            'max' => 20,
        ],
        self::TASK => [
            'label' => 'Tasks',
            'prefix' => 'TSK',
            'template' => '{PREFIX}-{YYYY}-{SEQ:4}',
            'reset' => self::RESET_YEARLY,
            'table' => 'tasks',
            'column' => 'task_code',
            'max' => 40,
        ],
        self::PAP => [
            'label' => 'PAPs (programs, activities and projects)',
            'prefix' => 'PAP',
            'template' => '{PREFIX}-{YYYY}-{SEQ:3}',
            'reset' => self::RESET_YEARLY,
            'table' => 'paps',
            'column' => 'pap_code',
            'max' => 100,
        ],
    ];

    private const TOKEN_PATTERN = '/\{(PREFIX|YYYY|YY|MM|FY|DIV|SEQ(?::(\d+))?)\}/';

    private const SEQUENCES = 'id_sequences';

    /* ------------------------------------------------------------------
     | Issuing numbers
     * ------------------------------------------------------------------ */

    /**
     * The next number for an entity, reserved on the counter. Runs in a
     * transaction (nested in the caller's when there is one, so the counter
     * row stays locked until the record itself is saved).
     *
     * Context: date (CarbonInterface, default now), division (Division, id or
     * code; for {DIV}), fiscal_year (year as int; for {FY}, default the active
     * fiscal year).
     *
     * @param  array{date?: CarbonInterface|null, division?: mixed, fiscal_year?: int|string|null}  $ctx
     */
    public static function next(string $entity, array $ctx = []): string
    {
        $settings = self::settings($entity);
        $values = self::values($settings, $ctx);
        $scope = self::scopeKey($settings, $values);

        return DB::transaction(function () use ($entity, $settings, $values, $scope) {
            // Lock first, insert only when missing: an INSERT IGNORE on every
            // call takes a shared lock and two clerks upgrading it deadlock.
            $lockRow = fn () => DB::table(self::SEQUENCES)
                ->where('entity', $entity)
                ->where('scope_key', $scope)
                ->lockForUpdate()
                ->first();

            $row = $lockRow();

            if (! $row) {
                DB::table(self::SEQUENCES)->insertOrIgnore([
                    'entity' => $entity,
                    'scope_key' => $scope,
                    'last_number' => 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                $row = $lockRow();
            }

            $next = (int) $row->last_number + 1;

            // The counter can lag behind the records (backup restore, import,
            // manual PAP code, format change), so step past numbers in use.
            while (self::taken($entity, $settings, $values, $next)) {
                $next++;
            }

            DB::table(self::SEQUENCES)->where('id', $row->id)->update([
                'last_number' => $next,
                'updated_at' => now(),
            ]);

            $code = self::render($settings, $values, $next);
            $meta = self::meta($entity);

            // Never hand out a number the column cannot hold (the database
            // would refuse or cut it). The counter update rolls back with it.
            if (strlen($code) > $meta['max']) {
                throw new RuntimeException("The running number for {$meta['label']} has grown too long ({$code}). Ask the system administrator to shorten the number format under Settings > Numbering.");
            }

            return $code;
        });
    }

    /**
     * The number next() would hand out now, without reserving it (for "Next
     * number will be ..." hints). Another person may take it first.
     *
     * @param  array{date?: CarbonInterface|null, division?: mixed, fiscal_year?: int|string|null}  $ctx
     */
    public static function peek(string $entity, array $ctx = []): string
    {
        $settings = self::settings($entity);
        $values = self::values($settings, $ctx);

        return self::render($settings, $values, self::peekNumber($entity, $ctx));
    }

    /**
     * The running number peek() would use: the counter plus one, stepped past
     * numbers already on file. Reads without locking, so it is only a hint.
     *
     * @param  array{date?: CarbonInterface|null, division?: mixed, fiscal_year?: int|string|null}  $ctx
     */
    public static function peekNumber(string $entity, array $ctx = []): int
    {
        $settings = self::settings($entity);
        $values = self::values($settings, $ctx);

        try {
            $last = (int) DB::table(self::SEQUENCES)
                ->where('entity', $entity)
                ->where('scope_key', self::scopeKey($settings, $values))
                ->value('last_number');

            $next = $last + 1;

            while (self::taken($entity, $settings, $values, $next)) {
                $next++;
            }
        } catch (Throwable) {
            // No tables yet (fresh install): show the first number.
            $next = 1;
        }

        return $next;
    }

    /** An example number for placeholders and help text (the next one, for this person's division). */
    public static function example(string $entity): string
    {
        return self::peek($entity, ['division' => Auth::user()?->division_id]);
    }

    /* ------------------------------------------------------------------
     | Reading numbers back (search)
     * ------------------------------------------------------------------ */

    /**
     * The first configured format the code fits, or null (entities are tried
     * in ENTITIES order).
     *
     * @return array{entity: string, seq: int, values: array<string, string>, code: string}|null
     */
    public static function parse(string $code): ?array
    {
        return self::matches($code)[0] ?? null;
    }

    /**
     * Every configured format the code fits (leading zeros optional, any
     * letter case), each with the code written the way it is stored.
     *
     * @param  array<int, string>|null  $entities  limit to these entities
     * @return array<int, array{entity: string, seq: int, values: array<string, string>, code: string}>
     */
    public static function matches(string $code, ?array $entities = null): array
    {
        $code = strtoupper(trim($code));

        if ($code === '' || strlen($code) > 100) {
            return [];
        }

        $found = [];

        foreach ($entities ?? array_keys(self::ENTITIES) as $entity) {
            $settings = self::settings($entity);

            if (! preg_match(self::regex($settings), $code, $m)) {
                continue;
            }

            $values = [];

            foreach (['YYYY', 'YY', 'MM', 'FY', 'DIV'] as $token) {
                if (isset($m[$token]) && $m[$token] !== '') {
                    $values[$token] = $m[$token];
                }
            }

            $seq = (int) $m['SEQ'];

            // Running number 0 and month 00 or 13+ fit the regex but are
            // never issued, so they are not real codes.
            if ($seq < 1 || (isset($values['MM']) && ((int) $values['MM'] < 1 || (int) $values['MM'] > 12))) {
                continue;
            }

            $found[] = [
                'entity' => $entity,
                'seq' => $seq,
                'values' => $values,
                'code' => self::render($settings, $values, $seq),
            ];
        }

        return $found;
    }

    /**
     * The code as typed plus the stored spelling of every format it fits,
     * e.g. "tsk-2026-12" -> ["TSK-2026-12", "TSK-2026-0012"]. Used for
     * whereIn() lookups so a search finds records however the code was typed.
     *
     * @param  array<int, string>|null  $entities
     * @return array<int, string>
     */
    public static function codesFor(string $code, ?array $entities = null): array
    {
        $code = strtoupper(trim($code));

        if ($code === '') {
            return [];
        }

        return array_values(array_unique([
            $code,
            ...array_column(self::matches($code, $entities), 'code'),
        ]));
    }

    /* ------------------------------------------------------------------
     | Settings
     * ------------------------------------------------------------------ */

    /**
     * The saved prefix, format and reset rule for an entity, or the defaults
     * when nothing valid is saved.
     *
     * @return array{entity: string, prefix: string, template: string, reset: string}
     */
    public static function settings(string $entity): array
    {
        $defaults = self::defaults($entity);

        $prefix = SystemSetting::get("numbering.{$entity}.prefix");
        $template = SystemSetting::get("numbering.{$entity}.template");
        $reset = SystemSetting::get("numbering.{$entity}.reset");

        if ($template === null && $prefix === null && $reset === null) {
            return $defaults;
        }

        $candidate = [
            'entity' => $entity,
            'prefix' => $prefix ?? $defaults['prefix'],
            'template' => $template ?? $defaults['template'],
            'reset' => $reset ?? $defaults['reset'],
        ];

        // A broken saved value (edited by hand) must not break numbering.
        return self::validate($entity, $candidate['prefix'], $candidate['template'], $candidate['reset']) === []
            ? self::normalise($candidate)
            : $defaults;
    }

    /**
     * The built-in prefix, format and reset rule for an entity (ENTITIES).
     *
     * @return array{entity: string, prefix: string, template: string, reset: string}
     */
    public static function defaults(string $entity): array
    {
        $meta = self::meta($entity);

        return [
            'entity' => $entity,
            'prefix' => $meta['prefix'],
            'template' => $meta['template'],
            'reset' => $meta['reset'],
        ];
    }

    /** True when the entity uses its default prefix, format and reset rule. */
    public static function isDefault(string $entity): bool
    {
        $settings = self::settings($entity);
        $defaults = self::defaults($entity);

        return $settings['prefix'] === $defaults['prefix']
            && $settings['template'] === $defaults['template']
            && $settings['reset'] === $defaults['reset'];
    }

    /**
     * Save new settings (already validated). Applies to new records only.
     * Counters are not touched. They are keyed by entity and scope key, not by
     * format, so a new format continues the existing counter for the same
     * scope; a fresh counter starts only when the reset rule (or an FY-only
     * template) changes the scope key. taken() skips any number already used.
     */
    public static function save(string $entity, string $prefix, string $template, string $reset): void
    {
        self::meta($entity);

        $settings = self::normalise([
            'entity' => $entity,
            'prefix' => $prefix,
            'template' => $template,
            'reset' => $reset,
        ]);

        SystemSetting::set("numbering.{$entity}.prefix", $settings['prefix']);
        SystemSetting::set("numbering.{$entity}.template", $settings['template']);
        SystemSetting::set("numbering.{$entity}.reset", $settings['reset']);
    }

    /**
     * Plain-language problems with a prefix / format / reset rule, keyed by
     * field (prefix, template, reset). Empty when all is well. Shown on the
     * Numbering settings form and also used by settings() to ignore broken
     * saved values. At most one message per field.
     *
     * @return array<string, string>
     */
    public static function validate(string $entity, ?string $prefix, ?string $template, ?string $reset): array
    {
        $meta = self::meta($entity);
        $errors = [];

        $prefix = strtoupper(trim((string) $prefix));
        $template = self::normaliseTemplate((string) $template);
        $allowed = self::ALLOWED_PATTERN;

        if (strlen($prefix) > self::MAX_PREFIX) {
            $errors['prefix'] = 'The prefix can be at most '.self::MAX_PREFIX.' characters.';
        } elseif (! preg_match($allowed, $prefix)) {
            $errors['prefix'] = 'Use only letters A to Z, digits and - / _ . in the prefix (no spaces).';
        }

        if ($template === '') {
            $errors['template'] = 'Enter a number format, for example {PREFIX}-{YYYY}-{SEQ:4}.';
        } elseif (strlen($template) > self::MAX_TEMPLATE) {
            $errors['template'] = 'The format can be at most '.self::MAX_TEMPLATE.' characters.';
        } else {
            preg_match_all(self::TOKEN_PATTERN, $template, $tokens, PREG_SET_ORDER);
            $names = array_map(fn ($t) => str_starts_with($t[1], 'SEQ') ? 'SEQ' : $t[1], $tokens);
            $literal = preg_replace(self::TOKEN_PATTERN, '', $template);
            $seqCount = count(array_keys($names, 'SEQ', true));

            if (str_contains($literal, '{') || str_contains($literal, '}')) {
                $errors['template'] = 'The format has a part BROMS does not know. Use only the parts from the list, for example {YYYY} or {SEQ:4}.';
            } elseif (! preg_match($allowed, $literal)) {
                $errors['template'] = 'Between the parts, use only letters A to Z, digits and - / _ . (no spaces).';
            } elseif ($seqCount === 0) {
                $errors['template'] = 'Add the running number {SEQ:4}, so every record gets its own number.';
            } elseif (count($names) !== count(array_unique($names))) {
                $errors['template'] = 'Use each part only once.';
            } else {
                foreach ($tokens as $t) {
                    if (str_starts_with($t[1], 'SEQ')) {
                        $digits = (int) ($t[2] ?? 4);

                        if ($digits < self::MIN_DIGITS || $digits > self::MAX_DIGITS) {
                            $errors['template'] = 'The running number needs '.self::MIN_DIGITS.' to '.self::MAX_DIGITS.' digits, for example {SEQ:4}.';
                        }
                    }
                }

                if (! isset($errors['template']) && in_array('PREFIX', $names, true) && $prefix === '' && ! isset($errors['prefix'])) {
                    $errors['prefix'] = 'Enter a prefix, or take {PREFIX} out of the format.';
                }

                $hasYear = (bool) array_intersect(['YYYY', 'YY', 'FY'], $names);

                // A counter that resets must have the reset period printed in
                // the number; otherwise the new period's numbers would look
                // the same as the last period's and the reset would mean nothing.
                if (! isset($errors['template']) && $reset === self::RESET_YEARLY && ! $hasYear) {
                    $errors['template'] = 'To start again at 1 every year, the format needs the year: add {YYYY}, {YY} or {FY}.';
                } elseif (! isset($errors['template']) && $reset === self::RESET_MONTHLY && (! $hasYear || ! in_array('MM', $names, true))) {
                    $errors['template'] = 'To start again at 1 every month, the format needs the year and the month: add {YYYY} and {MM}.';
                }

                if (! isset($errors['template']) && ! isset($errors['prefix'])) {
                    $longest = self::longestLength($template, $prefix);

                    if ($longest > $meta['max']) {
                        $errors['template'] = "Numbers in this format can be up to {$longest} characters long (with room for the running number to grow by one digit), but {$meta['label']} allow at most {$meta['max']}. Use a shorter prefix, fewer parts or fewer digits.";
                    }
                }
            }
        }

        if (! array_key_exists((string) $reset, self::RESETS)) {
            $errors['reset'] = 'Choose when the running number starts again at 1.';
        }

        return $errors;
    }

    /**
     * Values the settings page needs to preview formats in the browser
     * (numbering.js), so the preview matches render().
     *
     * @return array<string, string>
     */
    public static function previewValues(): array
    {
        $now = now();
        $division =  Auth::user()?->division_id;

        return [
            'YYYY' => $now->format('Y'),
            'YY' => $now->format('y'),
            'MM' => $now->format('m'),
            'FY' => (string) (self::activeFiscalYear() ?? $now->format('Y')),
            'DIV' => self::divisionCode($division ?: null),
        ];
    }

    /* ------------------------------------------------------------------
     | Internals
     * ------------------------------------------------------------------ */

    /**
     * The ENTITIES entry for an entity.
     *
     * @return array{label: string, prefix: string, template: string, reset: string, table: string, column: string, max: int}
     *
     * @throws \InvalidArgumentException for an unknown entity
     */
    private static function meta(string $entity): array
    {
        if (! isset(self::ENTITIES[$entity])) {
            throw new \InvalidArgumentException("Unknown numbering entity [{$entity}].");
        }

        return self::ENTITIES[$entity];
    }

    /** Upper case, "{SEQ}" read as "{SEQ:4}". */
    private static function normaliseTemplate(string $template): string
    {
        $template = strtoupper(trim($template));

        return str_replace('{SEQ}', '{SEQ:4}', $template);
    }

    /**
     * Settings in stored form: prefix trimmed and upper case, template
     * normalised (normaliseTemplate()).
     *
     * @param  array{entity: string, prefix: string, template: string, reset: string}  $settings
     * @return array{entity: string, prefix: string, template: string, reset: string}
     */
    private static function normalise(array $settings): array
    {
        $settings['prefix'] = strtoupper(trim($settings['prefix']));
        $settings['template'] = self::normaliseTemplate($settings['template']);

        return $settings;
    }

    /**
     * Longest number a format can produce. The running number gets one digit
     * more than its set width: {SEQ:4} prints 10000 once 9999 is used, and
     * that number must still fit the column.
     */
    private static function longestLength(string $template, string $prefix): int
    {
        return strlen(preg_replace_callback(self::TOKEN_PATTERN, fn ($t) => match (true) {
            $t[1] === 'PREFIX' => $prefix,
            $t[1] === 'YYYY', $t[1] === 'FY' => '0000',
            $t[1] === 'YY', $t[1] === 'MM' => '00',
            $t[1] === 'DIV' => str_repeat('X', self::DIV_LENGTH),
            default => str_repeat('0', (int) ($t[2] ?? 4) + 1),
        }, $template));
    }

    /**
     * Token values for one record. Only the tokens the format uses are
     * looked up (no fiscal-year or division query otherwise).
     *
     * @return array<string, string>
     */
    private static function values(array $settings, array $ctx): array
    {
        $template = $settings['template'];
        $date = $ctx['date'] ?? null;
        $date = $date instanceof CarbonInterface ? $date : ($date ? Carbon::parse($date) : now());

        $values = [
            'YYYY' => $date->format('Y'),
            'YY' => $date->format('y'),
            'MM' => $date->format('m'),
        ];

        if (str_contains($template, '{FY}')) {
            $fy = $ctx['fiscal_year'] ?? null;
            $values['FY'] = (string) (is_numeric($fy) ? (int) $fy : (self::activeFiscalYear() ?? (int) $date->format('Y')));
        }

        if (str_contains($template, '{DIV}')) {
            $values['DIV'] = self::divisionCode($ctx['division'] ?? null);
        }

        return $values;
    }

    /** Counter scope for the reset rule: "2026", "2026-11" or "all". */
    private static function scopeKey(array $settings, array $values): string
    {
        // A format that prints only {FY} resets with the fiscal year, so its
        // counter is keyed by the fiscal year rather than the calendar year.
        $usesCalendarYear = str_contains($settings['template'], '{YYYY}') || str_contains($settings['template'], '{YY}');
        $year = ! $usesCalendarYear && isset($values['FY']) ? $values['FY'] : $values['YYYY'];

        return match ($settings['reset']) {
            self::RESET_MONTHLY => $year.'-'.$values['MM'],
            self::RESET_NEVER => 'all',
            default => $year,
        };
    }

    /**
     * Fill the format's tokens with the prefix, token values and the running
     * number zero-padded to its {SEQ:n} width (wider numbers are not cut).
     *
     * @param  array<string, string>  $values  token values from values() or a parsed code
     */
    private static function render(array $settings, array $values, int $seq): string
    {
        return preg_replace_callback(self::TOKEN_PATTERN, fn ($t) => match (true) {
            $t[1] === 'PREFIX' => $settings['prefix'],
            str_starts_with($t[1], 'SEQ') => str_pad((string) $seq, (int) ($t[2] ?? 4), '0', STR_PAD_LEFT),
            default => $values[$t[1]] ?? '',
        }, $settings['template']);
    }

    /**
     * True when a row (soft-deleted rows included) already holds this
     * running number anywhere in the counter's scope. Parts that change
     * inside the scope (the month in a yearly counter, the division) match
     * anything. Matching too much only skips a number; it never repeats one.
     */
    private static function taken(string $entity, array $settings, array $values, int $seq): bool
    {
        $meta = self::meta($entity);
        $reset = $settings['reset'];

        $pattern = '';
        $offset = 0;

        preg_match_all(self::TOKEN_PATTERN, $settings['template'], $all, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);

        foreach ($all as $t) {
            [$whole, $at] = $t[0];
            $pattern .= Like::escape(substr($settings['template'], $offset, $at - $offset));
            $offset = $at + strlen($whole);
            $name = $t[1][0];

            $pattern .= match (true) {
                $name === 'PREFIX' => Like::escape($settings['prefix']),
                str_starts_with($name, 'SEQ') => str_pad((string) $seq, (int) ($t[2][0] ?? 4), '0', STR_PAD_LEFT),
                $name === 'DIV' => '%',
                $name === 'MM' => $reset === self::RESET_MONTHLY ? $values['MM'] : '__',
                $name === 'YYYY', $name === 'FY' => $reset === self::RESET_NEVER ? '____' : $values[$name],
                $name === 'YY' => $reset === self::RESET_NEVER ? '__' : $values['YY'],
                default => '%',
            };
        }

        $pattern .= Like::escape(substr($settings['template'], $offset));

        // No model and no SoftDeletes scope: soft-deleted rows still keep
        // their number, so it is never handed out twice.
        $query = DB::table($meta['table']);
        $wrapped = $query->getGrammar()->wrap($meta['column']);

        return $query->whereRaw("{$wrapped} LIKE ? ESCAPE '!'", [$pattern])->exists();
    }

    /** A regex that reads codes in this format back (case-insensitive, leading zeros optional). */
    private static function regex(array $settings): string
    {
        $regex = '';
        $offset = 0;
        $template = $settings['template'];

        preg_match_all(self::TOKEN_PATTERN, $template, $all, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);

        foreach ($all as $t) {
            [$whole, $at] = $t[0];
            $regex .= preg_quote(substr($template, $offset, $at - $offset), '/');
            $offset = $at + strlen($whole);
            $name = $t[1][0];

            $regex .= match (true) {
                $name === 'PREFIX' => preg_quote($settings['prefix'], '/'),
                str_starts_with($name, 'SEQ') => '(?<SEQ>\d+)',
                $name === 'YYYY' => '(?<YYYY>\d{4})',
                $name === 'FY' => '(?<FY>\d{4})',
                $name === 'YY' => '(?<YY>\d{2})',
                $name === 'MM' => '(?<MM>\d{2})',
                $name === 'DIV' => '(?<DIV>[A-Z0-9]{1,'.self::DIV_LENGTH.'}?)',
                default => '',
            };
        }

        $regex .= preg_quote(substr($template, $offset), '/');

        return '/^'.$regex.'$/i';
    }

    /**
     * The year of the active fiscal year (the latest when several are
     * active), or null when there is none or the table is not there yet.
     */
    private static function activeFiscalYear(): ?int
    {
        try {
            $year = FiscalYear::where('status', 'Active')->orderByDesc('year')->value('year');
        } catch (Throwable) {
            return null;
        }

        return $year ? (int) $year : null;
    }

    /**
     * {DIV}: the division's code in capitals, letters and digits only, at most 6 characters.
     * Accepts a Division, a division id (int or digit string) or a code
     * string; falls back to DIV_FALLBACK when nothing usable is given.
     */
    private static function divisionCode(mixed $division): string
    {
        $code = null;

        if ($division instanceof Division) {
            $code = $division->code;
        } elseif (is_int($division) || (is_string($division) && ctype_digit($division))) {
            try {
                $code = Division::whereKey((int) $division)->value('code');
            } catch (Throwable) {
                $code = null;
            }
        } elseif (is_string($division)) {
            $code = $division;
        }

        $code = substr(preg_replace('/[^A-Z0-9]/', '', strtoupper((string) $code)), 0, self::DIV_LENGTH);

        return $code !== '' ? $code : self::DIV_FALLBACK;
    }
}
