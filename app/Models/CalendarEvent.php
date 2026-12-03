<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * An office calendar entry (plan Step 18): a holiday, meeting, deadline,
 * training or other date that is not a PAP activity or a task.
 *
 * Dates: starts_at / ends_at. An all-day entry stores midnight of its first
 * and last day (the last day is included, unlike FullCalendar's exclusive
 * end); a timed entry stores its real times.
 *
 * Who sees it (visibility):
 *   everyone  every signed-in user
 *   sector    users whose office_id (sector) is office_id
 *   division  users whose division_id is division_id
 * People who manage the calendar (calendar.manage; administrators pass
 * through Gate::before) see every entry so they can keep the list tidy.
 *
 * color is a key of COLORS. The page draws it with the CSS classes
 * calendar-event--{key} (public/css/calendar-events.css), built from the
 * design tokens, so dark mode restyles it.
 *
 * Table: calendar_events (soft deletes). Managed from Settings > Office
 * calendar (CalendarEventController), drawn on the calendar page
 * (CalendarController) and listed in the dashboard's upcoming list
 * (components/dashboard/upcoming-activities); CalendarEventPolicy uses
 * isVisibleTo() for single entries.
 */
class CalendarEvent extends Model
{
    use Concerns\Searchable;
    use SoftDeletes;

    /** Allowed category values. */
    public const CATEGORIES = ['Holiday', 'Meeting', 'Deadline', 'Training', 'Event', 'Other'];

    /** Palette keys => labels shown in the colour picker. */
    public const COLORS = [
        'green' => 'Green',
        'blue' => 'Blue',
        'purple' => 'Purple',
        'orange' => 'Orange',
        'red' => 'Red',
        'gray' => 'Gray',
    ];

    /** Colour used when the person leaves "Match the category". */
    public const CATEGORY_COLORS = [
        'Holiday' => 'red',
        'Meeting' => 'blue',
        'Deadline' => 'orange',
        'Training' => 'purple',
        'Event' => 'green',
        'Other' => 'gray',
    ];

    public const VISIBILITY_EVERYONE = 'everyone';

    public const VISIBILITY_SECTOR = 'sector';

    public const VISIBILITY_DIVISION = 'division';

    /** Visibility keys => plain labels. */
    public const VISIBILITIES = [
        self::VISIBILITY_EVERYONE => 'Everyone',
        self::VISIBILITY_SECTOR => 'One sector',
        self::VISIBILITY_DIVISION => 'One division',
    ];

    /** @var array<int, string> columns for scopeSearch() */
    protected array $searchColumns = ['title'];

    protected $table = 'calendar_events';

    protected $fillable = [
        'title',
        'description',
        'starts_at',
        'ends_at',
        'all_day',
        'category',
        'color',
        'location',
        'visibility',
        'office_id',
        'division_id',
        'created_by',
        'updated_by',
    ];

    protected $attributes = [
        'all_day' => true,
        'category' => 'Event',
        'color' => 'blue',
        'visibility' => self::VISIBILITY_EVERYONE,
    ];

    /** starts_at / ends_at as datetimes and all_day as a boolean. */
    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'all_day' => 'boolean',
        ];
    }

    /** Sector (office) a "sector" entry is shown to. */
    public function office(): BelongsTo
    {
        return $this->belongsTo(Office::class);
    }

    /** Division a "division" entry is shown to. */
    public function division(): BelongsTo
    {
        return $this->belongsTo(Division::class);
    }

    /** Who added the entry. */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Who last changed the entry. */
    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /* ------------------------------------------------------------------
     | Scopes
     * ------------------------------------------------------------------ */

    /** Entries $user may see on the calendar (see the class comment). */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if ($user->can('calendar.manage')) {
            return $query;
        }

        return $query->where(function (Builder $q) use ($user) {
            $q->where('calendar_events.visibility', self::VISIBILITY_EVERYONE);

            if ($user->office_id) {
                $q->orWhere(fn (Builder $s) => $s
                    ->where('calendar_events.visibility', self::VISIBILITY_SECTOR)
                    ->where('calendar_events.office_id', $user->office_id));
            }

            if ($user->division_id) {
                $q->orWhere(fn (Builder $d) => $d
                    ->where('calendar_events.visibility', self::VISIBILITY_DIVISION)
                    ->where('calendar_events.division_id', $user->division_id));
            }
        });
    }

    /**
     * Entries that touch the days $start..$end (Y-m-d, both included; either
     * may be null for an open range).
     */
    public function scopeOverlapping(Builder $query, ?string $start, ?string $end): Builder
    {
        return $query
            ->when($start, fn (Builder $q) => $q->whereDate('calendar_events.ends_at', '>=', $start))
            ->when($end, fn (Builder $q) => $q->whereDate('calendar_events.starts_at', '<=', $end));
    }

    /** Entries that have not ended yet, nearest first. */
    public function scopeUpcoming(Builder $query): Builder
    {
        return $query
            ->whereDate('calendar_events.ends_at', '>=', today()->toDateString())
            ->orderBy('calendar_events.starts_at');
    }

    /* ------------------------------------------------------------------
     | Rules and display
     * ------------------------------------------------------------------ */

    /**
     * PHP form of scopeVisibleTo() for one entry, without the calendar.manage
     * bypass (CalendarEventPolicy checks that itself).
     */
    public function isVisibleTo(User $user): bool
    {
        return match ($this->visibility) {
            self::VISIBILITY_EVERYONE => true,
            self::VISIBILITY_SECTOR => $user->office_id && (int) $user->office_id === (int) $this->office_id,
            self::VISIBILITY_DIVISION => $user->division_id && (int) $user->division_id === (int) $this->division_id,
            default => false,
        };
    }

    /** Palette key, falling back to the category's colour. */
    public function colorKey(): string
    {
        return array_key_exists((string) $this->color, self::COLORS)
            ? (string) $this->color
            : (self::CATEGORY_COLORS[$this->category] ?? 'gray');
    }

    /** "Everyone", "Sector: Revenue Operations", "Division: Assessment". */
    public function visibilityLabel(): string
    {
        return match ($this->visibility) {
            self::VISIBILITY_SECTOR => 'Sector: '.($this->office?->name ?? 'not set'),
            self::VISIBILITY_DIVISION => 'Division: '.($this->division?->name ?? 'not set'),
            default => 'Everyone',
        };
    }

    /** Plain date text, e.g. "20 Nov 2026, 9:00 AM to 11:00 AM". */
    public function whenLabel(): string
    {
        $start = $this->starts_at;
        $end = $this->ends_at ?? $start;

        if (! $start) {
            return '';
        }

        if ($this->all_day) {
            return $start->isSameDay($end)
                ? $start->display().' (all day)'
                : $start->display().' to '.$end->display();
        }

        if ($start->isSameDay($end)) {
            return $start->display().', '.$start->format('g:i A')
                .($end->equalTo($start) ? '' : ' to '.$end->format('g:i A'));
        }

        return $start->displayTime().' to '.$end->displayTime();
    }

    /**
     * Values for the Add / Edit entry form (record-dialog.js fills the
     * Edit dialog from this).
     *
     * @return array<string, mixed>
     */
    public function formRecord(): array
    {
        return [
            'calendar_event_id' => $this->id,
            'title' => $this->title,
            'category' => $this->category,
            'color' => $this->color,
            'all_day' => $this->all_day ? 1 : 0,
            'start_date' => $this->starts_at?->toDateString(),
            'start_time' => $this->all_day ? '' : $this->starts_at?->format('H:i'),
            'end_date' => $this->ends_at?->toDateString(),
            'end_time' => $this->all_day ? '' : $this->ends_at?->format('H:i'),
            'location' => $this->location,
            'description' => $this->description,
            'visibility' => $this->visibility,
            'office_id' => $this->office_id,
            'division_id' => $this->division_id,
            '_label' => $this->title,
        ];
    }

    /**
     * One FullCalendar event. All-day ends are exclusive in FullCalendar,
     * so the stored last day gets one day added.
     *
     * @param  bool  $canManage  the viewer may edit, move and delete it
     * @return array<string, mixed>
     */
    public function toCalendarEvent(bool $canManage): array
    {
        $start = $this->starts_at;
        $end = $this->ends_at ?? $start;
        $color = $this->colorKey();

        $event = [
            'id' => 'office-'.$this->id,
            'title' => $this->title,
            'start' => $this->all_day ? $start->toDateString() : $this->localIso($start),
            'end' => $this->all_day ? $end->copy()->addDay()->toDateString() : $this->localIso($end),
            'allDay' => (bool) $this->all_day,
            'classNames' => ['calendar-event', 'calendar-event--'.$color],
            'editable' => $canManage,
            'extendedProps' => [
                'kind' => 'office',
                'type' => 'Office event',
                'category' => $this->category,
                'color' => $color,
                'when' => $this->whenLabel(),
                'location' => $this->location,
                'description' => $this->description,
                'visibility' => $this->visibilityLabel(),
            ],
        ];

        if ($canManage) {
            $event['extendedProps']['manage'] = [
                'update' => route('calendar-entries.update', $this),
                'reschedule' => route('calendar-entries.reschedule', $this),
                'destroy' => route('calendar-entries.destroy', $this),
                'record' => $this->formRecord(),
            ];
        }

        return $event;
    }

    /** Local date-time without an offset: FullCalendar reads it as local time. */
    private function localIso(CarbonInterface $value): string
    {
        return Carbon::instance($value)->format('Y-m-d\TH:i:s');
    }
}
