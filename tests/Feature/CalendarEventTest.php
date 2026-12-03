<?php

namespace Tests\Feature;

use App\Models\CalendarEvent;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\CalendarPermissionSeeder;

/**
 * Office calendar entries (plan Step 18): only calendar.manage may add,
 * edit, move or delete them; plain-language validation; the calendar feed
 * shows entries per visibility (everyone / sector / division); delete is a
 * soft delete; the list page pages, filters and escapes its search.
 *
 * Fixtures: ReportTestCase (ROS sector with ROD division, ODG sector with
 * Legal Division).
 */
class CalendarEventTest extends ReportTestCase
{
    /**
     * Seeds the calendar.manage permission on top of the ReportTestCase
     * fixtures.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(CalendarPermissionSeeder::class);
    }

    /**
     * A valid add-dialog body for an all-day "Staff meeting" visible to
     * everyone, three days from now; $overrides replace individual fields.
     *
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'title' => 'Staff meeting',
            'category' => 'Meeting',
            'color' => '',
            'all_day' => '1',
            'start_date' => now()->addDays(3)->toDateString(),
            'end_date' => '',
            'location' => 'Conference Room A',
            'description' => 'Monthly updates.',
            'visibility' => 'everyone',
            '_dialog' => 'add-calendar-event',
            '_from' => 'list',
        ], $overrides);
    }

    /**
     * Creates an all-day office entry two days from now, visible to everyone
     * and created by the admin; $attributes override the defaults.
     */
    private function entry(array $attributes = []): CalendarEvent
    {
        $start = now()->addDays(2)->startOfDay();

        return CalendarEvent::create(array_merge([
            'title' => 'Office entry',
            'category' => 'Event',
            'color' => 'green',
            'all_day' => true,
            'starts_at' => $start,
            'ends_at' => $start,
            'visibility' => 'everyone',
            'created_by' => $this->admin->id,
        ], $attributes));
    }

    /**
     * Requests the calendar JSON feed as $user for a window of 30 days back
     * to 60 days ahead (extra $query params merged in) and keeps only the
     * office-entry ids.
     *
     * @return array<int, string> ids of office events in the feed
     */
    private function feedIds(User $user, array $query = []): array
    {
        return collect(
            $this->actingAs($user)
                ->getJson(route('calendar.events', array_merge([
                    'start' => now()->subDays(30)->toDateString(),
                    'end' => now()->addDays(60)->toDateString(),
                ], $query)))
                ->assertOk()
                ->json()
        )->pluck('id')->filter(fn ($id) => str_starts_with($id, 'office-'))->values()->all();
    }

    /**
     * A ROD user whose only role is a custom "Calendar Keeper" role holding
     * calendar.manage, to prove the permission works outside admin roles.
     */
    private function managerRoleUser(): User
    {
        $role = Role::create(['name' => 'Calendar Keeper', 'description' => 'Keeps the office calendar.']);
        $role->permissions()->attach(Permission::where('name', 'calendar.manage')->value('id'));

        $user = User::factory()->create(['name' => 'Cora Keeper', 'office_id' => $this->ids['ros'], 'division_id' => $this->ids['rod']]);
        $user->roles()->attach($role->id);

        return $user->fresh();
    }

    public function test_permission_is_seeded_and_granted_to_both_administrator_roles(): void
    {
        $permission = Permission::where('name', 'calendar.manage')->first();

        $this->assertNotNull($permission);
        $this->assertSame('Calendar', $permission->module);

        foreach (['Super Administrator', 'System Administrator'] as $roleName) {
            $this->assertTrue(
                Role::where('name', $roleName)->firstOrFail()->permissions()->where('name', 'calendar.manage')->exists(),
                "{$roleName} should hold calendar.manage."
            );
        }

        $this->assertFalse(Role::where('name', 'Division Head')->firstOrFail()->permissions()->where('name', 'calendar.manage')->exists());

        // Listed in Roles & permissions so it can be given to other roles.
        $this->actingAs($this->admin)->get(route('roles.index'))->assertOk()->assertSee('calendar.manage');
    }

    public function test_admin_adds_an_all_day_entry_and_the_colour_follows_the_category(): void
    {
        $date = now()->addDays(3)->toDateString();

        // The payload leaves the colour empty, so the Meeting category's colour (blue) is used.
        $this->actingAs($this->admin)
            ->from(route('calendar-entries.index'))
            ->post(route('calendar-entries.store'), $this->payload())
            ->assertRedirect(route('calendar-entries.index'))
            ->assertSessionHas('success');

        $entry = CalendarEvent::firstOrFail();
        $this->assertSame('Staff meeting', $entry->title);
        $this->assertTrue($entry->all_day);
        $this->assertSame('blue', $entry->color);
        $this->assertSame($date, $entry->starts_at->toDateString());
        $this->assertSame($date, $entry->ends_at->toDateString());
        $this->assertSame($this->admin->id, $entry->created_by);
        $this->assertNull($entry->office_id);
    }

    public function test_timed_entry_from_the_calendar_returns_to_the_same_month(): void
    {
        $calendarUrl = route('calendar.index', ['view' => 'timeGridWeek', 'date' => '2026-03-09']);

        $this->actingAs($this->admin)
            ->from($calendarUrl)
            ->post(route('calendar-entries.store'), $this->payload([
                'all_day' => null,
                'start_date' => '2026-03-10',
                'start_time' => '09:00',
                'end_time' => '10:30',
                'color' => 'purple',
                '_from' => 'calendar',
            ]))
            ->assertRedirect($calendarUrl);

        $entry = CalendarEvent::firstOrFail();
        $this->assertFalse($entry->all_day);
        $this->assertSame('2026-03-10 09:00', $entry->starts_at->format('Y-m-d H:i'));
        $this->assertSame('2026-03-10 10:30', $entry->ends_at->format('Y-m-d H:i'));
        $this->assertSame('purple', $entry->color);
    }

    public function test_save_from_the_calendar_without_a_referer_never_returns_to_the_json_feed(): void
    {
        $this->actingAs($this->admin);

        // A plain (non-ajax) GET of the feed is remembered by the session as
        // the previous URL; with no Referer that is what url()->previous()
        // returns.
        $this->get(route('calendar.events', ['start' => '2026-03-01', 'end' => '2026-04-01']))->assertOk();

        $this->post(route('calendar-entries.store'), $this->payload([
            'start_date' => '2026-03-10',
            '_from' => 'calendar',
        ]))->assertRedirect(route('calendar.index'));

        $entry = CalendarEvent::firstOrFail();

        $this->get(route('calendar.events', ['start' => '2026-03-01', 'end' => '2026-04-01']))->assertOk();

        $this->delete(route('calendar-entries.destroy', $entry), ['_from' => 'calendar'])
            ->assertRedirect(route('calendar.index'));
    }

    public function test_validation_messages_are_in_plain_language(): void
    {
        $this->actingAs($this->admin)
            ->post(route('calendar-entries.store'), $this->payload([
                'title' => '',
                'start_date' => '2026-03-10',
                'end_date' => '2026-03-09',
            ]))
            ->assertSessionHasErrors([
                'title' => 'Give the entry a title.',
                'end_date' => 'The end date cannot be before the start date.',
            ]);

        $this->actingAs($this->admin)
            ->post(route('calendar-entries.store'), $this->payload([
                'all_day' => null,
                'start_date' => '2026-03-10',
                'start_time' => '14:00',
                'end_time' => '13:00',
            ]))
            ->assertSessionHasErrors(['end_time' => 'The end time must be after the start time.']);

        $this->actingAs($this->admin)
            ->post(route('calendar-entries.store'), $this->payload([
                'all_day' => null,
                'start_date' => '2026-03-10',
                'end_date' => '2026-03-12',
                'start_time' => '09:00',
                'end_time' => '',
            ]))
            ->assertSessionHasErrors(['end_time' => 'Choose an end time, or leave the end date empty.']);

        $this->actingAs($this->admin)
            ->post(route('calendar-entries.store'), $this->payload(['all_day' => null, 'start_time' => '']))
            ->assertSessionHasErrors(['start_time' => 'Choose a start time, or switch on "All day".']);

        $this->actingAs($this->admin)
            ->post(route('calendar-entries.store'), $this->payload(['visibility' => 'sector']))
            ->assertSessionHasErrors(['office_id' => 'Choose the sector that should see this entry.']);

        $this->actingAs($this->admin)
            ->post(route('calendar-entries.store'), $this->payload(['visibility' => 'division']))
            ->assertSessionHasErrors(['division_id' => 'Choose the division that should see this entry.']);

        $this->actingAs($this->admin)
            ->post(route('calendar-entries.store'), $this->payload(['category' => 'Party', 'color' => '#ff0000']))
            ->assertSessionHasErrors(['category', 'color']);

        $this->assertSame(0, CalendarEvent::count());
    }

    public function test_people_without_calendar_manage_cannot_add_edit_move_delete_or_list(): void
    {
        $entry = $this->entry();

        foreach ([$this->divisionHead, $this->sectorHead, $this->staff] as $user) {
            $this->actingAs($user)->post(route('calendar-entries.store'), $this->payload())->assertForbidden();
            $this->actingAs($user)->put(route('calendar-entries.update', $entry), $this->payload(['title' => 'Changed']))->assertForbidden();
            $this->actingAs($user)
                ->patchJson(route('calendar-entries.reschedule', $entry), ['start' => now()->addDays(9)->toDateString(), 'end' => null, 'all_day' => true])
                ->assertForbidden();
            $this->actingAs($user)->delete(route('calendar-entries.destroy', $entry))->assertForbidden();
            $this->actingAs($user)->get(route('calendar-entries.index'))->assertForbidden();
        }

        $this->assertSame(1, CalendarEvent::count());
        $this->assertSame('Office entry', $entry->fresh()->title);
        $this->assertSame(now()->addDays(2)->toDateString(), $entry->fresh()->starts_at->toDateString());
    }

    public function test_feed_shows_entries_by_visibility(): void
    {
        $everyone = $this->entry(['title' => 'Holiday', 'category' => 'Holiday', 'color' => 'red']);
        $rosSector = $this->entry(['title' => 'ROS assembly', 'visibility' => 'sector', 'office_id' => $this->ids['ros']]);
        $odgSector = $this->entry(['title' => 'ODG assembly', 'visibility' => 'sector', 'office_id' => $this->ids['odg']]);
        $rodDivision = $this->entry(['title' => 'ROD huddle', 'visibility' => 'division', 'division_id' => $this->ids['rod'], 'office_id' => $this->ids['ros']]);
        $ldDivision = $this->entry(['title' => 'LD huddle', 'visibility' => 'division', 'division_id' => $this->ids['ld'], 'office_id' => $this->ids['odg']]);
        $past = $this->entry(['title' => 'Long ago', 'starts_at' => now()->subYear(), 'ends_at' => now()->subYear()]);

        // ROD staff see the everyone entry plus the ROS sector and ROD division ones.
        $staffIds = $this->feedIds($this->staff);
        $this->assertEqualsCanonicalizing(
            ['office-'.$everyone->id, 'office-'.$rosSector->id, 'office-'.$rodDivision->id],
            $staffIds
        );

        // LD staff see the everyone entry plus the ODG sector and LD division ones.
        $legalIds = $this->feedIds($this->legalStaff);
        $this->assertEqualsCanonicalizing(
            ['office-'.$everyone->id, 'office-'.$odgSector->id, 'office-'.$ldDivision->id],
            $legalIds
        );

        // Administrators see every entry in the range (not the one outside it).
        $adminIds = $this->feedIds($this->admin);
        $this->assertCount(5, $adminIds);
        $this->assertNotContains('office-'.$past->id, $adminIds);

        // "Show office events" off leaves them out.
        $this->assertSame([], $this->feedIds($this->admin, ['office' => 0]));
    }

    public function test_feed_event_carries_kind_category_colour_and_manage_links_only_for_managers(): void
    {
        $entry = $this->entry(['title' => 'Budget deadline', 'category' => 'Deadline', 'color' => 'orange', 'location' => 'Room <b>2</b>']);

        // Returns the feed item for $entry as seen by $user.
        $find = fn (User $user) => collect(
            $this->actingAs($user)->getJson(route('calendar.events', [
                'start' => now()->toDateString(),
                'end' => now()->addDays(10)->toDateString(),
            ]))->assertOk()->json()
        )->firstWhere('id', 'office-'.$entry->id);

        $forStaff = $find($this->staff);
        $this->assertSame('office', $forStaff['extendedProps']['kind']);
        $this->assertSame('Deadline', $forStaff['extendedProps']['category']);
        $this->assertSame('orange', $forStaff['extendedProps']['color']);
        $this->assertContains('calendar-event--orange', $forStaff['classNames']);
        $this->assertFalse($forStaff['editable']);
        $this->assertArrayNotHasKey('manage', $forStaff['extendedProps']);
        $this->assertArrayNotHasKey('backgroundColor', $forStaff);
        // All-day end is exclusive for FullCalendar.
        $this->assertSame($entry->starts_at->copy()->addDay()->toDateString(), $forStaff['end']);

        $forAdmin = $find($this->admin);
        $this->assertTrue($forAdmin['editable']);
        $this->assertSame(route('calendar-entries.reschedule', $entry), $forAdmin['extendedProps']['manage']['reschedule']);

        // Activities and tasks say what they are too.
        $kinds = collect($this->actingAs($this->admin)->getJson(route('calendar.events', [
            'start' => now()->subDays(60)->toDateString(),
            'end' => now()->addDays(60)->toDateString(),
        ]))->json())->pluck('extendedProps.kind')->unique()->sort()->values()->all();
        $this->assertSame(['activity', 'office', 'task'], $kinds);
    }

    public function test_activities_filter_leaves_activities_out(): void
    {
        $ids = collect($this->actingAs($this->admin)->getJson(route('calendar.events', [
            'start' => now()->subDays(60)->toDateString(),
            'end' => now()->addDays(60)->toDateString(),
            'activities' => 0,
        ]))->assertOk()->json())->pluck('id');

        $this->assertNotEmpty($ids);
        $this->assertFalse($ids->contains(fn ($id) => str_starts_with($id, 'activity-')));
    }

    public function test_admin_edits_an_entry_and_visibility_pickers_are_kept_consistent(): void
    {
        $entry = $this->entry();

        $this->actingAs($this->admin)
            ->put(route('calendar-entries.update', $entry), $this->payload([
                'title' => 'ROD planning day',
                'category' => 'Training',
                'visibility' => 'division',
                'division_id' => $this->ids['rod'],
                // A sector left over in the form is ignored for a division entry.
                'office_id' => $this->ids['odg'],
                '_dialog' => 'edit-calendar-event',
                'calendar_event_id' => $entry->id,
            ]))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $entry->refresh();
        $this->assertSame('ROD planning day', $entry->title);
        $this->assertSame('division', $entry->visibility);
        $this->assertSame($this->ids['rod'], $entry->division_id);
        $this->assertSame($this->ids['ros'], $entry->office_id);
        $this->assertSame('purple', $entry->color);
        $this->assertSame($this->admin->id, $entry->updated_by);
    }

    public function test_drag_and_resize_reschedule_through_the_patch_endpoint(): void
    {
        $entry = $this->entry();

        // All-day move to a 3-day span: FullCalendar's end is exclusive.
        $this->actingAs($this->admin)
            ->patchJson(route('calendar-entries.reschedule', $entry), ['start' => '2026-12-01', 'end' => '2026-12-04', 'all_day' => true])
            ->assertOk()
            ->assertJsonPath('event.id', 'office-'.$entry->id)
            ->assertJsonPath('event.end', '2026-12-04');

        $entry->refresh();
        $this->assertSame('2026-12-01', $entry->starts_at->toDateString());
        $this->assertSame('2026-12-03', $entry->ends_at->toDateString());
        $this->assertTrue($entry->all_day);

        // Dropped on a time slot in the week view (browser offset dropped).
        $this->actingAs($this->admin)
            ->patchJson(route('calendar-entries.reschedule', $entry), ['start' => '2026-12-02T09:30:00+08:00', 'end' => '2026-12-02T11:00:00+08:00', 'all_day' => false])
            ->assertOk();

        $entry->refresh();
        $this->assertFalse($entry->all_day);
        $this->assertSame('2026-12-02 09:30', $entry->starts_at->format('Y-m-d H:i'));
        $this->assertSame('2026-12-02 11:00', $entry->ends_at->format('Y-m-d H:i'));

        // An end before the start is refused.
        $this->actingAs($this->admin)
            ->patchJson(route('calendar-entries.reschedule', $entry), ['start' => '2026-12-02T09:30:00', 'end' => '2026-12-02T08:00:00', 'all_day' => false])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['end']);

        $this->actingAs($this->admin)
            ->patchJson(route('calendar-entries.reschedule', $entry), ['start' => 'not a date', 'all_day' => true])
            ->assertStatus(422);
    }

    public function test_delete_is_a_soft_delete_and_the_entry_leaves_the_feed(): void
    {
        $entry = $this->entry();

        $this->actingAs($this->admin)
            ->from(route('calendar.index'))
            ->delete(route('calendar-entries.destroy', $entry), ['_from' => 'calendar'])
            ->assertRedirect(route('calendar.index'))
            ->assertSessionHas('success');

        $this->assertSoftDeleted('calendar_events', ['id' => $entry->id]);
        $this->assertNotNull(CalendarEvent::withTrashed()->find($entry->id));
        $this->assertNotContains('office-'.$entry->id, $this->feedIds($this->admin));
    }

    public function test_non_admin_given_calendar_manage_through_a_role_can_manage(): void
    {
        $keeper = $this->managerRoleUser();
        $hidden = $this->entry(['title' => 'Legal only', 'visibility' => 'division', 'division_id' => $this->ids['ld']]);

        $this->actingAs($keeper)
            ->post(route('calendar-entries.store'), $this->payload(['title' => 'Keeper entry']))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $created = CalendarEvent::where('title', 'Keeper entry')->firstOrFail();

        $this->actingAs($keeper)
            ->patchJson(route('calendar-entries.reschedule', $created), ['start' => '2026-12-10', 'end' => '2026-12-11', 'all_day' => true])
            ->assertOk();

        $this->actingAs($keeper)->delete(route('calendar-entries.destroy', $created))->assertRedirect();
        $this->assertSoftDeleted('calendar_events', ['id' => $created->id]);

        // Managers see every entry so they can keep the calendar tidy.
        $this->assertContains('office-'.$hidden->id, $this->feedIds($keeper->fresh()));

        // Sidebar: Settings > Setup > Office calendar, and the list page opens.
        $this->actingAs($keeper)->get(route('calendar-entries.index'))->assertOk()->assertSee('Legal only');
        $this->actingAs($keeper)->get(route('calendar.index'))
            ->assertOk()
            ->assertSee('data-tour="nav-calendar-entries"', false)
            ->assertSee('Add calendar entry');
    }

    public function test_calendar_page_shows_filters_and_manager_controls_only_to_managers(): void
    {
        $this->actingAs($this->staff)
            ->get(route('calendar.index'))
            ->assertOk()
            ->assertSee('Show tasks')
            ->assertSee('Show office events')
            ->assertSee('bro360.calendar.showOffice')
            ->assertSee('id="calendar-event-details"', false)
            ->assertDontSee('Add calendar entry')
            ->assertDontSee('id="add-calendar-event"', false)
            ->assertDontSee('data-tour="nav-calendar-entries"', false);

        $this->actingAs($this->admin)
            ->get(route('calendar.index'))
            ->assertOk()
            ->assertSee('Add calendar entry')
            ->assertSee('id="add-calendar-event"', false)
            ->assertSee('id="edit-calendar-event"', false)
            ->assertSee(route('calendar-entries.index'), false)
            ->assertSee('data-tour="nav-calendar-entries"', false);
    }

    public function test_list_page_pages_filters_and_escapes_the_search(): void
    {
        // 11 entries: 7 on consecutive days, plus two pairs that differ only where a LIKE wildcard (% or _) would match.
        foreach (range(1, 7) as $i) {
            $this->entry(['title' => "Entry {$i}", 'starts_at' => now()->addDays($i), 'ends_at' => now()->addDays($i)]);
        }
        $this->entry(['title' => 'Save 50% day', 'category' => 'Holiday']);
        $this->entry(['title' => 'Save 50 percent day', 'category' => 'Holiday']);
        $this->entry(['title' => 'a_b review', 'category' => 'Meeting']);
        $this->entry(['title' => 'axb review', 'category' => 'Meeting']);

        $this->actingAs($this->admin)
            ->get(route('calendar-entries.index', ['per_page' => 5]))
            ->assertOk()
            ->assertSee('data-table-id="calendar-entries"', false)
            ->assertSee('data-col-toggle', false)
            ->assertViewHas('entries', fn ($entries) => $entries->count() === 5 && $entries->total() === 11 && $entries->perPage() === 5);

        // A per_page value outside the allowed options falls back to the default of 10.
        $this->actingAs($this->admin)
            ->get(route('calendar-entries.index', ['per_page' => 1000]))
            ->assertViewHas('entries', fn ($entries) => $entries->perPage() === 10);

        $this->actingAs($this->admin)
            ->get(route('calendar-entries.index', ['search' => '50%']))
            ->assertOk()
            ->assertSee('Save 50% day')
            ->assertDontSee('Save 50 percent day');

        $this->actingAs($this->admin)
            ->get(route('calendar-entries.index', ['search' => 'a_b']))
            ->assertSee('a_b review')
            ->assertDontSee('axb review');

        $this->actingAs($this->admin)
            ->get(route('calendar-entries.index', ['category' => 'Holiday']))
            ->assertViewHas('entries', fn ($entries) => $entries->total() === 2);

        $this->actingAs($this->admin)
            ->get(route('calendar-entries.index', [
                'from' => now()->addDays(6)->toDateString(),
                'to' => now()->addDays(7)->toDateString(),
            ]))
            ->assertViewHas('entries', fn ($entries) => $entries->pluck('title')->sort()->values()->all() === ['Entry 6', 'Entry 7']);

        // Bad dates are ignored rather than failing.
        $this->actingAs($this->admin)
            ->get(route('calendar-entries.index', ['from' => '2026-02-30', 'to' => 'soon']))
            ->assertOk()
            ->assertViewHas('entries', fn ($entries) => $entries->total() === 11);
    }

    public function test_list_page_escapes_titles_and_keeps_filters_after_a_save(): void
    {
        $entry = $this->entry(['title' => '<script>alert(1)</script>']);

        $this->actingAs($this->admin)
            ->get(route('calendar-entries.index'))
            ->assertOk()
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false);

        // Saving from a filtered list returns to that same filtered URL.
        $listUrl = route('calendar-entries.index', ['category' => 'Event', 'per_page' => 5]);

        $this->actingAs($this->admin)
            ->from($listUrl)
            ->put(route('calendar-entries.update', $entry), $this->payload(['title' => 'Safe title', '_dialog' => 'edit-calendar-event']))
            ->assertRedirect($listUrl);
    }

    public function test_dashboard_lists_upcoming_office_events_the_viewer_may_see(): void
    {
        $this->entry(['title' => 'Bangsamoro Day', 'category' => 'Holiday', 'color' => 'red']);
        $this->entry(['title' => 'Legal retreat', 'visibility' => 'division', 'division_id' => $this->ids['ld']]);

        $this->actingAs($this->divisionHead)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Office calendar')
            ->assertSee('Bangsamoro Day')
            ->assertDontSee('Legal retreat');
    }
}
