<?php

namespace App\Http\Controllers;

use App\Models\CalendarEvent;
use App\Models\Division;
use App\Models\Office;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

/**
 * Office calendar entries (plan Step 18): the list page (Settings > Setup >
 * Office calendar) and add / edit / move / delete. Every route is behind
 * can:calendar.manage (routes/web.php) and each action also checks
 * CalendarEventPolicy. The calendar feed itself is CalendarController.
 *
 * The Add and Edit dialogs live on both the Calendar page and the list
 * page (calendar-events/partials/dialogs); a hidden _from=calendar sends
 * the person back to the calendar month they were looking at.
 *
 * Entries (holidays, meetings, deadlines, trainings and other office
 * dates) are stored in calendar_events with a visibility of everyone, one
 * sector (office_id) or one division (division_id); deletes are soft.
 */
class CalendarEventController extends Controller
{
    /** Query keys the list keeps after a save or delete. */
    private const LIST_KEEP = ['search', 'category', 'from', 'to', 'per_page', 'page'];

    /**
     * Office calendar entries list. GET /calendar/entries
     * (calendar-entries.index), calendar.manage. Filters: ?search= (title),
     * ?category=, ?from= / ?to= (Y-m-d, entries overlapping the range).
     * Shows every entry regardless of visibility. Returns the
     * calendar-events.index view with the paginated entries and dialog options.
     */
    public function index(Request $request)
    {
        Gate::authorize('viewAny', CalendarEvent::class);

        $category = in_array($request->query('category'), CalendarEvent::CATEGORIES, true) ? $request->query('category') : null;
        $from = $this->dateQuery($request, 'from');
        $to = $this->dateQuery($request, 'to');

        $entries = CalendarEvent::query()
            // Title; "50%" or "a_b" match literally (Like).
            ->search($request->query('search'))
            ->when($category, fn ($q) => $q->where('category', $category))
            ->overlapping($from, $to)
            ->with(['office:id,name', 'division:id,name', 'creator:id,name'])
            ->orderByDesc('starts_at')
            ->orderByDesc('id')
            ->paginate($this->perPage($request))
            ->withQueryString();

        return view('calendar-events.index', [
            'entries' => $entries,
            'category' => $category,
            'from' => $from,
            'to' => $to,
            'filtered' => filled($request->query('search')) || $category || $from || $to,
            'total' => CalendarEvent::count(),
            ...self::formOptions(),
        ]);
    }

    /**
     * Add an entry from the Add dialog. POST /calendar/entries
     * (calendar-entries.store), calendar.manage + policy create. Inserts
     * into calendar_events and redirects back to the calendar or the list.
     */
    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('create', CalendarEvent::class);

        $data = $this->validated($request);
        $data['created_by'] = $request->user()->id;
        $data['updated_by'] = $request->user()->id;

        $event = CalendarEvent::create($data);

        return $this->back($request)->with('success', "{$event->title} added to the calendar.");
    }

    /**
     * Save the Edit dialog. PUT /calendar/entries/{calendarEvent}
     * (calendar-entries.update), calendar.manage + policy update. Redirects
     * back to the calendar or the list.
     */
    public function update(Request $request, CalendarEvent $calendarEvent): RedirectResponse
    {
        Gate::authorize('update', $calendarEvent);

        $data = $this->validated($request);
        $data['updated_by'] = $request->user()->id;

        $calendarEvent->update($data);

        return $this->back($request)->with('success', "{$calendarEvent->title} saved.");
    }

    /**
     * Drag or resize on the calendar (JSON). start / end are what
     * FullCalendar sends: dates for all-day entries (end exclusive), local
     * date-times otherwise.
     *
     * PATCH /calendar/entries/{calendarEvent}/reschedule
     * (calendar-entries.reschedule), calendar.manage + policy update,
     * throttled to 60 per minute. Returns JSON with a message and the
     * updated FullCalendar event; 422 when the dates are invalid.
     *
     * @throws ValidationException when start/end/all_day are missing or unreadable, or a timed entry would end at or before its start
     */
    public function reschedule(Request $request, CalendarEvent $calendarEvent): JsonResponse
    {
        Gate::authorize('update', $calendarEvent);

        $validated = $request->validate([
            'start' => ['required', 'date'],
            'end' => ['nullable', 'date'],
            'all_day' => ['required', 'boolean'],
        ], [
            'start.required' => 'The new date is missing. Reload the page and try again.',
            'start.date' => 'The new date could not be read. Reload the page and try again.',
            'end.date' => 'The new end date could not be read. Reload the page and try again.',
        ]);

        $allDay = filter_var($validated['all_day'], FILTER_VALIDATE_BOOLEAN);
        $start = $this->localTime($validated['start']);
        $end = filled($validated['end'] ?? null) ? $this->localTime($validated['end']) : null;

        if ($allDay) {
            $start = $start->startOfDay();
            // FullCalendar's all-day end is the day after the last day.
            $end = $end ? $end->startOfDay()->subDay() : $start;
            $end = $end->lessThan($start) ? $start : $end;
        } else {
            // No end sent: one hour, the same default as the Add / Edit form.
            $end ??= $start->addHour();

            if ($end->lessThanOrEqualTo($start)) {
                throw ValidationException::withMessages(['end' => 'The end time must be after the start time.']);
            }
        }

        $calendarEvent->update([
            'starts_at' => $start,
            'ends_at' => $end,
            'all_day' => $allDay,
            'updated_by' => $request->user()->id,
        ]);

        $calendarEvent->load(['office:id,name', 'division:id,name']);

        return response()->json([
            'message' => "{$calendarEvent->title} moved to {$calendarEvent->whenLabel()}.",
            'event' => $calendarEvent->toCalendarEvent(true),
        ]);
    }

    /**
     * Soft delete: the entry leaves the calendar and the list.
     * DELETE /calendar/entries/{calendarEvent} (calendar-entries.destroy),
     * calendar.manage + policy delete. updated_by records who deleted it.
     * Redirects to the calendar (from the dialog there) or the list.
     */
    public function destroy(Request $request, CalendarEvent $calendarEvent): RedirectResponse
    {
        Gate::authorize('delete', $calendarEvent);

        $calendarEvent->update(['updated_by' => $request->user()->id]);
        $calendarEvent->delete();

        if ($request->input('_from') === 'calendar') {
            return $this->back($request)->with('success', "{$calendarEvent->title} removed from the calendar.");
        }

        return $this->backToList('calendar-entries.index', keep: self::LIST_KEEP, rowRemoved: true)
            ->with('success', "{$calendarEvent->title} removed from the calendar.");
    }

    /**
     * Sectors and divisions for the "Who sees it" pickers, and the fixed
     * category / colour lists. Shared with the Calendar page.
     *
     * @return array{offices: array<int, string>, divisions: array<int, string>, categories: array<string, string>, colors: array<string, string>, visibilities: array<string, string>}
     */
    public static function formOptions(): array
    {
        return [
            'offices' => Office::query()->orderBy('name')->pluck('name', 'id')->all(),
            'divisions' => Division::query()
                ->with('office:id,name')
                ->orderBy('name')
                ->get(['id', 'name', 'office_id'])
                ->mapWithKeys(fn (Division $division) => [
                    $division->id => $division->name.($division->office ? ' ('.$division->office->name.')' : ''),
                ])
                ->all(),
            'categories' => array_combine(CalendarEvent::CATEGORIES, CalendarEvent::CATEGORIES),
            'colors' => CalendarEvent::COLORS,
            'visibilities' => CalendarEvent::VISIBILITIES,
        ];
    }

    /**
     * Validated, normalised attributes from the Add / Edit form.
     * Builds starts_at / ends_at from the separate date and time fields
     * (all-day entries store midnight of the first and last day), defaults
     * the colour to the category's colour, and keeps only the scope id the
     * visibility needs (a division entry also stores its sector).
     *
     * @return array<string, mixed>
     */
    private function validated(Request $request): array
    {
        $allDay = $request->boolean('all_day');

        $validator = validator($request->all(), [
            'title' => ['required', 'string', 'max:150'],
            'category' => ['required', Rule::in(CalendarEvent::CATEGORIES)],
            'color' => ['nullable', Rule::in(array_keys(CalendarEvent::COLORS))],
            'all_day' => ['nullable', 'boolean'],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'start_time' => $allDay ? ['nullable'] : ['required', 'date_format:H:i'],
            'end_time' => $allDay ? ['nullable'] : ['nullable', 'date_format:H:i'],
            'location' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'visibility' => ['required', Rule::in(array_keys(CalendarEvent::VISIBILITIES))],
            'office_id' => ['nullable', 'required_if:visibility,'.CalendarEvent::VISIBILITY_SECTOR, 'integer', 'exists:offices,id'],
            'division_id' => ['nullable', 'required_if:visibility,'.CalendarEvent::VISIBILITY_DIVISION, 'integer', 'exists:divisions,id'],
        ], [
            'title.required' => 'Give the entry a title.',
            'title.max' => 'Keep the title under 150 characters.',
            'category.required' => 'Choose what kind of entry this is.',
            'category.in' => 'Choose one of the listed kinds.',
            'color.in' => 'Choose one of the listed colours.',
            'start_date.required' => 'Choose the start date.',
            'start_date.date_format' => 'Enter the start date as a date, for example 20/11/2026.',
            'end_date.date_format' => 'Enter the end date as a date, for example 21/11/2026.',
            'end_date.after_or_equal' => 'The end date cannot be before the start date.',
            'start_time.required' => 'Choose a start time, or switch on "All day".',
            'start_time.date_format' => 'Enter the start time as a time, for example 9:00 AM.',
            'end_time.date_format' => 'Enter the end time as a time, for example 11:00 AM.',
            'location.max' => 'Keep the place under 255 characters.',
            'description.max' => 'Keep the notes under 2,000 characters.',
            'visibility.required' => 'Choose who should see this entry.',
            'visibility.in' => 'Choose who should see this entry.',
            'office_id.required_if' => 'Choose the sector that should see this entry.',
            'office_id.exists' => 'That sector no longer exists. Choose another.',
            'division_id.required_if' => 'Choose the division that should see this entry.',
            'division_id.exists' => 'That division no longer exists. Choose another.',
        ]);

        // Cross-field check for timed entries: the end must be after the
        // start. Skipped when the date/time fields already failed.
        $validator->after(function (Validator $v) use ($request, $allDay) {
            if ($allDay || $v->errors()->hasAny(['start_date', 'end_date', 'start_time', 'end_time'])) {
                return;
            }

            $endTime = $request->input('end_time');

            if (! filled($endTime)) {
                // "No end time" means one hour long, which only makes sense
                // for an entry that ends on the day it starts.
                if (filled($request->input('end_date')) && $request->input('end_date') !== $request->input('start_date')) {
                    $v->errors()->add('end_time', 'Choose an end time, or leave the end date empty.');
                }

                return;
            }

            $start = $request->input('start_date').' '.$request->input('start_time');
            $end = ($request->input('end_date') ?: $request->input('start_date')).' '.$endTime;

            // "Y-m-d H:i" strings sort chronologically, so a string compare suffices.
            if (strcmp($end, $start) <= 0) {
                $v->errors()->add('end_time', 'The end time must be after the start time.');
            }
        });

        $data = $validator->validate();

        $startDate = $data['start_date'];
        $endDate = ($data['end_date'] ?? null) ?: $startDate;

        if ($allDay) {
            $startsAt = Carbon::createFromFormat('!Y-m-d', $startDate);
            $endsAt = Carbon::createFromFormat('!Y-m-d', $endDate);
        } else {
            $startsAt = Carbon::createFromFormat('!Y-m-d H:i', $startDate.' '.$data['start_time']);
            // No end time: one hour, the calendar's default length.
            $endsAt = filled($data['end_time'] ?? null)
                ? Carbon::createFromFormat('!Y-m-d H:i', $endDate.' '.$data['end_time'])
                : $startsAt->copy()->addHour();
        }

        $visibility = $data['visibility'];
        $officeId = null;
        $divisionId = null;

        if ($visibility === CalendarEvent::VISIBILITY_SECTOR) {
            $officeId = (int) $data['office_id'];
        } elseif ($visibility === CalendarEvent::VISIBILITY_DIVISION) {
            $divisionId = (int) $data['division_id'];
            // Taken from the division, not the form, so it always matches.
            $officeId = Division::whereKey($divisionId)->value('office_id');
        }

        return [
            'title' => trim($data['title']),
            'category' => $data['category'],
            'color' => ($data['color'] ?? null) ?: CalendarEvent::CATEGORY_COLORS[$data['category']],
            'all_day' => $allDay,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'location' => filled($data['location'] ?? null) ? trim($data['location']) : null,
            'description' => filled($data['description'] ?? null) ? trim($data['description']) : null,
            'visibility' => $visibility,
            'office_id' => $officeId,
            'division_id' => $divisionId,
        ];
    }

    /** After a save: the calendar (same month) or the list (same filters). */
    private function back(Request $request): RedirectResponse
    {
        if ($request->input('_from') === 'calendar') {
            $calendar = route('calendar.index');
            $previous = url()->previous();

            // Only the calendar page itself (keeping its ?view=&date=), never
            // another /calendar/... URL such as the JSON feed, which is what
            // the session remembers when the browser sends no Referer.
            $samePage = parse_url($previous, PHP_URL_HOST) === parse_url($calendar, PHP_URL_HOST)
                && rtrim((string) parse_url($previous, PHP_URL_PATH), '/') === rtrim((string) parse_url($calendar, PHP_URL_PATH), '/');

            return redirect()->to($samePage ? $previous : $calendar);
        }

        return $this->backToList('calendar-entries.index', keep: self::LIST_KEEP);
    }

    /**
     * A ?from= / ?to= query value when it is a real Y-m-d date, else null.
     * The round-trip check rejects dates PHP would roll over (2026-02-30).
     */
    private function dateQuery(Request $request, string $key): ?string
    {
        $value = $request->query($key);

        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        try {
            $date = Carbon::createFromFormat('!Y-m-d', $value);
        } catch (\Throwable) {
            return null;
        }

        return $date && $date->format('Y-m-d') === $value ? $value : null;
    }

    /**
     * A FullCalendar date or date-time as wall-clock time. The feed sends
     * local times without an offset and the browser sends them back with
     * its own offset; the offset is dropped so "9:00 AM" stays 9:00 AM,
     * exactly as typed in the Add / Edit form.
     */
    private function localTime(string $value): CarbonImmutable
    {
        $wallClock = preg_replace('/(Z|[+-]\d{2}:?\d{2})$/i', '', trim($value));

        return CarbonImmutable::parse($wallClock, config('app.timezone'));
    }
}
