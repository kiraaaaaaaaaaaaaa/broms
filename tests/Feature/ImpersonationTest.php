<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\DocumentAccessLog;
use App\Models\DocumentRouting;
use App\Models\ImpersonationLog;
use App\Models\Role;
use App\Models\Task;
use App\Models\TaskActivityLog;
use App\Models\TaskComment;
use App\Models\TaskReview;
use App\Models\User;
use App\Notifications\NotificationPresenter;
use App\Services\Impersonation;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * "Act as" another user (plan Step 20, App\Services\Impersonation):
 * who may start, whom they may pick, the session switch, banner, blocked
 * routes, stopping (button, sign-out, deactivation, lost permission, idle),
 * logs with acting_by, the user picker lookup and the history page.
 *
 * Fixtures: ReportTestCase ($this->admin is a System Administrator; the
 * administrator roles hold every seeded permission, users.impersonate too).
 */
class ImpersonationTest extends ReportTestCase
{
    /** A Super Administrator (ODG, no division), "Sara Super". */
    private User $superAdmin;

    /**
     * Adds a Super Administrator to the ReportTestCase users.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->superAdmin = $this->makeUser('Super Administrator', $this->ids['odg'], null, null, 'Sara Super');
    }

    /**
     * Posts impersonate.start as $admin for $target ($extra adds fields such
     * as reason) and returns the response; the session then belongs to
     * $target when the start succeeds.
     */
    private function startActing(User $admin, User $target, array $extra = [])
    {
        return $this->actingAs($admin)->post(route('impersonate.start'), ['user_id' => $target->id] + $extra);
    }

    /**
     * The newest impersonation log row that has not ended yet, if any.
     */
    private function openLog(): ?ImpersonationLog
    {
        return ImpersonationLog::whereNull('ended_at')->latest('id')->first();
    }

    /** A document held by the ROD division (Jamal's), registered two days ago. */
    private function rodDocument(): Document
    {
        $id = DB::table('documents')->insertGetId([
            'document_code' => 'I-2026-11-0901',
            'title' => 'Request for tax clearance',
            'subject' => 'Request for tax clearance',
            'classification' => 'Incoming',
            'tracking_status' => 'Received',
            'status_changed_at' => now()->subDay(),
            'holder_type' => 'division',
            'holder_office_id' => $this->ids['ros'],
            'holder_division_id' => $this->ids['rod'],
            'owner_office_id' => $this->ids['ros'],
            'owner_division_id' => $this->ids['rod'],
            'uploaded_by' => $this->staff->id,
            'created_at' => now()->subDays(2),
            'updated_at' => now()->subDay(),
        ]);

        return Document::findOrFail($id);
    }

    /* ---------------- Who may start, whom ---------------- */

    public function test_administrators_with_the_permission_can_start(): void
    {
        $this->assertTrue(DB::table('permissions')->where('name', 'users.impersonate')->exists());

        $this->startActing($this->admin, $this->staff, ['reason' => 'Checking a missing task'])
            ->assertRedirect(route('my-work.index'));

        $this->assertAuthenticatedAs($this->staff);

        $log = $this->openLog();
        $this->assertNotNull($log);
        $this->assertSame($this->admin->id, (int) $log->impersonator_id);
        $this->assertSame($this->staff->id, (int) $log->target_id);
        $this->assertSame('Checking a missing task', $log->reason);
        $this->assertNotNull($log->ip);
    }

    public function test_only_permitted_administrators_can_start(): void
    {
        foreach ([$this->staff, $this->divisionHead, $this->sectorHead, $this->supervisor] as $user) {
            $this->actingAs($user)->post(route('impersonate.start'), ['user_id' => $this->legalStaff->id])->assertForbidden();
            $this->assertAuthenticatedAs($user);
        }

        // An administrator whose role lost users.impersonate.
        $permissionId = DB::table('permissions')->where('name', 'users.impersonate')->value('id');
        DB::table('permission_role')->where('permission_id', $permissionId)
            ->where('role_id', Role::where('name', 'System Administrator')->value('id'))->delete();

        $this->startActing($this->admin->fresh(), $this->staff)->assertForbidden();
        $this->assertSame(0, ImpersonationLog::count());
    }

    public function test_nobody_can_act_as_an_administrator_an_inactive_account_or_themselves(): void
    {
        $otherSystemAdmin = $this->makeUser('System Administrator', $this->ids['odg'], null, null, 'Sami System');
        $otherSuperAdmin = $this->makeUser('Super Administrator', $this->ids['odg'], null, null, 'Sofia Super');
        $inactive = $this->makeUser('Staff', $this->ids['ros'], $this->ids['rod'], null, 'Ina Inactive');
        $inactive->update(['is_active' => false]);

        // System Administrator: not a Super or System Administrator.
        $this->startActing($this->admin, $this->superAdmin)->assertForbidden();
        $this->startActing($this->admin, $otherSystemAdmin)->assertForbidden();

        // Super Administrator: not another Super Administrator, not a System Administrator.
        $this->startActing($this->superAdmin, $otherSuperAdmin)->assertForbidden();
        $this->startActing($this->superAdmin, $this->admin)->assertForbidden();

        // Inactive accounts and yourself.
        $this->startActing($this->admin, $inactive)->assertForbidden();
        $this->startActing($this->admin, $this->admin)->assertForbidden();

        $this->assertSame(0, ImpersonationLog::count());

        // A Super Administrator may act as staff.
        $this->startActing($this->superAdmin, $this->staff)->assertRedirect();
        $this->assertAuthenticatedAs($this->staff);
    }

    public function test_start_needs_a_person(): void
    {
        $this->actingAs($this->admin)->post(route('impersonate.start'), [])
            ->assertSessionHasErrors('user_id');

        $this->actingAs($this->admin)->post(route('impersonate.start'), ['user_id' => 999999])
            ->assertSessionHasErrors('user_id');

        $this->assertAuthenticatedAs($this->admin);
    }

    /* ---------------- The switch ---------------- */

    public function test_session_switch_shows_the_persons_sidebar_dashboard_and_banner(): void
    {
        $this->startActing($this->admin, $this->divisionHead)->assertRedirect(route('dashboard'));

        $html = $this->get(route('dashboard'))->assertOk()->getContent();

        // Banner and title.
        $this->assertStringContainsString('class="acting-banner"', $html);
        $this->assertStringContainsString('role="status"', $html);
        $this->assertStringContainsString('You are acting as <b>Faisal Abas</b>', $html);
        $this->assertStringContainsString('Division Head', $html);
        $this->assertStringContainsString('Revenue Operations Division', $html);
        $this->assertStringContainsString(route('impersonate.stop'), $html);
        $this->assertMatchesRegularExpression('/<title>\[Acting as\] [^@<]+ \| BROMS<\/title>/', $html);

        // The Division Head's sidebar: no Settings.
        $sidebar = substr($html, strpos($html, '<aside class="sidebar"'));
        $sidebar = substr($sidebar, 0, strpos($sidebar, '</aside>'));
        $this->assertStringContainsString('Programs &amp; projects (PAPs)', $sidebar);
        $this->assertStringNotContainsString('>Users<', $sidebar);
        $this->assertStringNotContainsString('Act-as history', $sidebar);
        $this->assertStringNotContainsString('System mode', $sidebar);

        // No "Act as…", profile, tour or install in the user menu; sign out returns instead.
        $this->assertStringNotContainsString('data-act-as-open', $html);
        $this->assertStringNotContainsString('id="act-as-dialog"', $html);
        $this->assertStringNotContainsString('data-logout-form', $html);
        $this->assertStringContainsString('Return to my account', $html);
        $this->assertStringNotContainsString('data-pwa-install', $html);
        $this->assertStringContainsString('<meta name="bro360-acting" content="1">', $html);
    }

    public function test_staff_target_lands_on_my_work(): void
    {
        $this->startActing($this->admin, $this->staff)->assertRedirect(route('my-work.index'));

        $this->get(route('my-work.index'))->assertOk()->assertSee('You are acting as', false);
    }

    public function test_session_id_and_csrf_token_are_regenerated_on_start_and_stop(): void
    {
        $this->actingAs($this->admin)->get(route('users.index'))->assertOk();
        $idBefore = session()->getId();
        $tokenBefore = session()->token();

        // Send the current session cookie, so only a regeneration changes the id.
        $this->withCookie(session()->getName(), $idBefore)
            ->post(route('impersonate.start'), ['user_id' => $this->staff->id]);

        $this->assertNotSame($idBefore, session()->getId());
        $this->assertNotSame($tokenBefore, session()->token());

        $idActing = session()->getId();
        $tokenActing = session()->token();

        $this->withCookie(session()->getName(), $idActing)->post(route('impersonate.stop'));

        $this->assertNotSame($idActing, session()->getId());
        $this->assertNotSame($tokenActing, session()->token());
    }

    public function test_remember_token_is_never_touched(): void
    {
        // Start, end by signing out, start again, end with Return: neither "remember me" token changes.
        $this->staff->forceFill(['remember_token' => 'staff-token'])->save();
        $this->admin->forceFill(['remember_token' => 'admin-token'])->save();

        $this->startActing($this->admin, $this->staff);
        $this->post(route('logout'));
        $this->startActing($this->admin->fresh(), $this->staff);
        $this->post(route('impersonate.stop'));

        $this->assertSame('staff-token', $this->staff->fresh()->remember_token);
        $this->assertSame('admin-token', $this->admin->fresh()->remember_token);
    }

    /* ---------------- Blocked while acting ---------------- */

    public function test_blocked_routes_return_403_while_acting(): void
    {
        $this->startActing($this->admin, $this->staff);

        $blocked = [
            ['get', route('profile.show')],
            ['patch', route('profile.update')],
            ['put', route('profile.password')],
            ['post', route('help.tour.reset')],
            ['post', route('help.tour.complete')],
            ['patch', route('notifications.markAllAsRead')],
            ['post', route('push.subscribe')],
            ['post', route('push.unsubscribe')],
            ['post', route('push.test')],
            ['post', route('impersonate.start')],
            ['get', route('auth.google')],
        ];

        foreach ($blocked as [$method, $url]) {
            $response = $this->{$method}($url);
            $this->assertSame(403, $response->getStatusCode(), strtoupper($method).' '.$url);
        }

        $this->get(route('profile.show'))->assertSee('Turned off while acting as another user')
            ->assertSee(route('impersonate.stop'), false);

        // Still acting as the person after all that.
        $this->assertAuthenticatedAs($this->staff);
        $this->assertTrue(Impersonation::isActive());
    }

    public function test_admin_only_screens_are_blocked_even_for_a_person_who_could_open_them(): void
    {
        // A custom role that manages users and the system, given to the person.
        $role = Role::create(['name' => 'Office Manager']);
        $role->permissions()->sync(DB::table('permissions')->whereIn('name', [
            'user-management.view', 'role-management.view', 'system.manage',
        ])->pluck('id'));
        $this->staff->roles()->attach($role->id);

        $this->startActing($this->admin, $this->staff->fresh());

        $this->get(route('users.index'))->assertForbidden();
        $this->get(route('roles.index'))->assertForbidden();
        $this->get(route('system.index'))->assertForbidden();
        $this->post(route('system.demo'))->assertForbidden();

        // And the sidebar does not link to them.
        $html = $this->get(route('my-work.index'))->assertOk()->getContent();
        $this->assertStringNotContainsString(route('users.index').'"', $html);
        $this->assertStringNotContainsString(route('system.index').'"', $html);
    }

    public function test_tour_push_and_mark_read_are_suppressed_while_acting(): void
    {
        $this->staff->forceFill(['tour_completed_at' => null])->save();
        $notification = $this->staff->notifications()->create([
            'id' => (string) Str::uuid(),
            'type' => 'App\\Notifications\\TaskAssigned',
            'data' => ['title' => 'New task', 'message' => 'You have a task.', 'task_id' => $this->overdueTask->id],
        ]);

        $this->startActing($this->admin, $this->staff);

        $html = $this->get(route('my-work.index'))->assertOk()->getContent();

        preg_match('/<script type="application\/json" id="tourConfig">(.*?)<\/script>/s', $html, $m);
        $config = json_decode($m[1] ?? '{}', true);
        $this->assertArrayHasKey('autoStart', $config);
        $this->assertFalse($config['autoStart'], 'The tour must not start by itself while acting.');
        $this->assertArrayHasKey('completeUrl', $config);
        $this->assertNull($config['completeUrl'], 'The tour must not be marked as seen for the person.');

        $this->assertStringNotContainsString('data-push-control', $html);
        $this->assertStringNotContainsString(route('notifications.markAllAsRead'), $html);

        // Opening a notification leaves it unread for the person.
        $this->get(route('notifications.open', $notification->id))->assertRedirect();
        $this->assertNull($notification->fresh()->read_at);
    }

    /* ---------------- Stopping ---------------- */

    public function test_return_to_my_account_restores_the_administrator(): void
    {
        $this->startActing($this->admin, $this->staff);

        $this->post(route('impersonate.stop'))
            ->assertRedirect(route('users.index'))
            ->assertSessionHas('success');

        $this->assertAuthenticatedAs($this->admin);
        $this->assertFalse(Impersonation::isActive());

        $log = ImpersonationLog::first();
        $this->assertNotNull($log->ended_at);
        $this->assertSame(ImpersonationLog::END_MANUAL, $log->end_reason);

        $this->get(route('users.index'))->assertOk()
            ->assertDontSee('class="acting-banner"', false)
            ->assertDontSee('[Acting as]', false)
            ->assertDontSee('@yield', false);
    }

    public function test_signing_out_while_acting_returns_to_the_administrator(): void
    {
        $this->startActing($this->admin, $this->staff);

        $this->post(route('logout'))->assertRedirect(route('users.index'));

        $this->assertAuthenticatedAs($this->admin);
        $this->assertSame(ImpersonationLog::END_LOGOUT, ImpersonationLog::first()->end_reason);

        // A second sign-out really signs out.
        $this->post(route('logout'))->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_stop_without_acting_changes_nothing(): void
    {
        $this->actingAs($this->staff)->post(route('impersonate.stop'))->assertRedirect();

        $this->assertAuthenticatedAs($this->staff);
    }

    public function test_acting_stops_when_the_administrator_is_deactivated(): void
    {
        $this->startActing($this->admin, $this->staff);

        User::whereKey($this->admin->id)->update(['is_active' => false]);

        $this->get(route('my-work.index'))->assertRedirect(route('login'));

        $this->assertGuest();
        $this->assertSame(ImpersonationLog::END_REVOKED, ImpersonationLog::first()->end_reason);
    }

    public function test_acting_stops_when_the_permission_is_removed(): void
    {
        $this->startActing($this->admin, $this->staff);

        $permissionId = DB::table('permissions')->where('name', 'users.impersonate')->value('id');
        DB::table('permission_role')->where('permission_id', $permissionId)->delete();

        $this->get(route('my-work.index'))
            ->assertRedirect(route('users.index'))
            ->assertSessionHas('warning');

        $this->assertAuthenticatedAs($this->admin);
        $this->assertSame(ImpersonationLog::END_REVOKED, ImpersonationLog::first()->end_reason);
    }

    public function test_acting_stops_when_the_person_is_deactivated(): void
    {
        $this->startActing($this->admin, $this->staff);

        User::whereKey($this->staff->id)->update(['is_active' => false]);

        $this->get(route('my-work.index'))->assertRedirect(route('users.index'));
        $this->assertAuthenticatedAs($this->admin);
    }

    public function test_acting_stops_after_an_hour_without_activity(): void
    {
        $this->startActing($this->admin, $this->staff);

        $this->travel(30)->minutes();
        $this->get(route('my-work.index'))->assertOk();
        $this->assertAuthenticatedAs($this->staff);

        $this->travel(Impersonation::IDLE_MINUTES + 1)->minutes();
        $this->get(route('my-work.index'))
            ->assertRedirect(route('users.index'))
            ->assertSessionHas('warning');

        $this->assertAuthenticatedAs($this->admin);
        $this->assertSame(ImpersonationLog::END_IDLE, ImpersonationLog::first()->end_reason);
    }

    public function test_idle_acting_stops_on_a_route_that_is_blocked_while_acting(): void
    {
        $this->startActing($this->admin, $this->staff);

        $this->travel(Impersonation::IDLE_MINUTES + 1)->minutes();
        $this->get(route('profile.show'))
            ->assertRedirect(route('users.index'))
            ->assertSessionHas('warning');

        $this->assertAuthenticatedAs($this->admin);
        $this->assertSame(ImpersonationLog::END_IDLE, ImpersonationLog::first()->end_reason);
    }

    public function test_lost_permission_stops_acting_on_a_route_that_is_blocked_while_acting(): void
    {
        $this->startActing($this->admin, $this->staff);

        $permissionId = DB::table('permissions')->where('name', 'users.impersonate')->value('id');
        DB::table('permission_role')->where('permission_id', $permissionId)->delete();

        // users.index is blocked while acting, but the lost permission ends the visit first and the admin lands there.
        $this->get(route('users.index'))->assertRedirect(route('users.index'));

        $this->assertAuthenticatedAs($this->admin);
        $this->assertSame(ImpersonationLog::END_REVOKED, ImpersonationLog::first()->end_reason);
    }

    // A visit left open (browser closed) is closed as idle when the next visit starts, or by the scheduled command.
    public function test_visits_nobody_stopped_are_ended_as_idle_instead_of_still_acting(): void
    {
        $this->startActing($this->admin, $this->staff);
        $this->travel(20)->minutes();
        $this->get(route('my-work.index'))->assertOk(); // last activity, copied to the log

        $abandoned = ImpersonationLog::firstOrFail();
        $lastSeen = $abandoned->fresh()->last_seen_at;
        $this->assertNotNull($lastSeen);

        // The browser is closed: a new session, no request on the old one.
        $this->flushSession();
        $this->travel(Impersonation::IDLE_MINUTES + 5)->minutes();

        // A visit that is still going is left open.
        $this->startActing($this->superAdmin, $this->divisionHead);
        $current = $this->openLog();
        $this->assertSame($this->divisionHead->id, (int) $current->target_id);

        $abandoned->refresh();
        $this->assertSame(ImpersonationLog::END_IDLE, $abandoned->end_reason);
        $this->assertSame(
            $lastSeen->copy()->addMinutes(Impersonation::IDLE_MINUTES)->toDateTimeString(),
            $abandoned->ended_at->toDateTimeString()
        );
        $this->assertNotNull($abandoned->durationLabel());

        // The scheduled command closes what is left once it goes stale too.
        $this->travel(Impersonation::IDLE_MINUTES + 5)->minutes();
        Artisan::call('bro360:close-stale-impersonations');
        $this->assertSame(ImpersonationLog::END_IDLE, $current->fresh()->end_reason);

        $this->flushSession();
        $html = $this->actingAs($this->admin)->get(route('impersonate.index'))->assertOk()->getContent();
        $this->assertStringNotContainsString('Still acting', $html);
        $this->assertStringContainsString('Stopped after no activity', $html);
    }

    /* ---------------- Audit ---------------- */

    public function test_actions_while_acting_record_acting_by_and_history_shows_the_real_person(): void
    {
        $task = $this->makeTask($this->papRod, $this->staff, 'Pending', now()->addDays(5));

        $this->startActing($this->admin, $this->staff);
        $this->delete(route('tasks.destroy', $task))->assertRedirect(route('tasks.index'));

        $log = TaskActivityLog::where('task_id', $task->id)->where('action', 'Task Deleted')->firstOrFail();
        $this->assertSame($this->staff->id, (int) $log->user_id);
        $this->assertSame($this->admin->id, (int) $log->acting_by);
        $this->assertSame('Aida Admin (acting as Jamal Usman)', $log->actorName());

        $this->post(route('impersonate.stop'));

        // Back in their own account: nothing more is marked.
        $own = TaskActivityLog::create(['task_id' => $this->overdueTask->id, 'user_id' => $this->admin->id, 'action' => 'Checked']);
        $this->assertNull($own->fresh()->acting_by);

        // Task history shows the administrator on behalf of the person.
        TaskActivityLog::create([
            'task_id' => $this->overdueTask->id,
            'user_id' => $this->staff->id,
            'action' => 'Status Updated',
        ])->forceFill(['acting_by' => $this->admin->id])->save();

        $this->get(route('tasks.show', $this->overdueTask))
            ->assertOk()
            ->assertSee('Aida Admin (acting as Jamal Usman)');
    }

    public function test_document_routing_while_acting_records_the_administrator_on_each_stamp(): void
    {
        $document = $this->rodDocument();

        $this->startActing($this->admin, $this->staff);
        $this->post(route('documents.routing.act', $document), ['action_taken' => 'Clearance prepared.'])
            ->assertRedirect(route('documents.show', $document).'#routing');

        $hop = DocumentRouting::where('document_id', $document->id)->firstOrFail();
        $this->assertSame($this->staff->id, (int) $hop->acted_by);
        $this->assertSame($this->admin->id, (int) $hop->acted_acting_by);
        // The log-in hop's own stamps were the uploader's, not this visit's.
        $this->assertNull($hop->received_acting_by);
        $this->assertNull($hop->routed_acting_by);

        $this->get(route('documents.show', $document))
            ->assertOk()
            ->assertSee('Aida Admin (acting as Jamal Usman)', false);

        // Back in their own account: nothing more is marked.
        $this->post(route('impersonate.stop'));
        $this->actingAs($this->staff)
            ->post(route('documents.routing.release', $document), ['remarks' => 'Done'])
            ->assertRedirect();
        $this->assertNull($hop->fresh()->released_acting_by);
        $this->assertSame($this->staff->id, (int) $hop->fresh()->released_by);
    }

    public function test_document_views_by_the_person_and_by_the_administrator_acting_are_both_logged(): void
    {
        $document = $this->rodDocument();

        // The person first, then the administrator acting as them.
        $this->actingAs($this->staff)->get(route('documents.show', $document))->assertOk();
        $this->startActing($this->admin, $this->staff);
        $this->get(route('documents.show', $document))->assertOk();
        $this->get(route('documents.show', $document))->assertOk(); // still one acting view in the window

        $views = DocumentAccessLog::where('document_id', $document->id)->where('action', 'view')->get();
        $this->assertCount(2, $views);
        $this->assertSame([null, $this->admin->id], $views->sortBy('id')->pluck('acting_by')->map(fn ($id) => $id === null ? null : (int) $id)->values()->all());

        // Reverse order: the acting view does not hide the person's own.
        DocumentAccessLog::query()->delete();
        $this->get(route('documents.show', $document))->assertOk();
        $this->post(route('impersonate.stop'));
        $this->actingAs($this->staff)->get(route('documents.show', $document))->assertOk();

        $views = DocumentAccessLog::where('document_id', $document->id)->where('action', 'view')->orderBy('id')->get();
        $this->assertCount(2, $views);
        $this->assertSame($this->admin->id, (int) $views[0]->acting_by);
        $this->assertNull($views[1]->acting_by);
    }

    public function test_notifications_sent_while_acting_name_the_administrator(): void
    {
        // A task with one pending Supervisor review, so forwarding it notifies the Supervisor.
        $task = $this->makeTask($this->papRod, $this->staff, 'In Progress', now()->addDays(5));
        TaskReview::create(['task_id' => $task->id, 'reviewer_id' => $this->supervisor->id, 'review_order' => 1, 'status' => 'Pending']);

        $this->startActing($this->admin, $this->staff);
        $this->post(route('tasks.submit-for-review', $task->id), ['remarks' => 'Ready for checking'])
            ->assertRedirect();

        $notification = $this->supervisor->fresh()->notifications()->where('data->type', 'task_submitted_for_review')->firstOrFail();
        $this->assertSame($this->admin->id, (int) $notification->data['acting_by']);
        $this->assertSame('Aida Admin', $notification->data['acting_by_name']);
        $this->assertStringContainsString(
            'Done by Aida Admin while acting as this person.',
            NotificationPresenter::message($notification)
        );

        // Sent by the person themself: no acting fields.
        $this->post(route('impersonate.stop'));
        $other = $this->makeTask($this->papRod, $this->staff, 'In Progress', now()->addDays(6));
        TaskReview::create(['task_id' => $other->id, 'reviewer_id' => $this->supervisor->id, 'review_order' => 1, 'status' => 'Pending']);
        $this->actingAs($this->staff)->post(route('tasks.submit-for-review', $other->id), ['remarks' => 'Ready'])->assertRedirect();

        $own = $this->supervisor->fresh()->notifications()->where('data->task_id', $other->id)->firstOrFail();
        $this->assertArrayNotHasKey('acting_by', $own->data);
    }

    public function test_comments_written_while_acting_show_the_real_person(): void
    {
        $task = $this->makeTask($this->papRod, $this->staff, 'Pending', now()->addDays(5));

        $this->startActing($this->admin, $this->staff);
        $this->post(route('tasks.comments.store', $task), ['comment' => 'Checked the attachment.'])
            ->assertRedirect();

        $comment = TaskComment::where('task_id', $task->id)->firstOrFail();
        $this->assertSame($this->staff->id, (int) $comment->user_id);
        $this->assertSame($this->admin->id, (int) $comment->acting_by);

        $this->get(route('tasks.show', ['task' => $task, 'tab' => 'comments']))
            ->assertOk()
            ->assertSee('Aida Admin', false)
            ->assertSee('(acting as Jamal Usman)', false);
    }

    public function test_dark_mode_switch_while_acting_changes_only_this_browser(): void
    {
        $this->staff->forceFill(['theme' => 'dark'])->save();

        $this->startActing($this->admin, $this->staff);

        // The person's saved theme is not applied, and the switch saves nothing.
        $page = $this->get(route('my-work.index'))->assertOk();
        $page->assertSee('data-theme="light"', false)
            ->assertSee('data-theme-toggle', false)
            ->assertDontSee('data-theme-url', false);

        $this->patchJson(route('profile.theme'), ['theme' => 'light'])->assertForbidden();
        $this->assertSame('dark', $this->staff->fresh()->theme);
    }

    /* ---------------- Lookup ---------------- */

    public function test_lookup_lists_only_people_the_administrator_may_act_as(): void
    {
        $inactive = $this->makeUser('Staff', $this->ids['ros'], $this->ids['rod'], null, 'Ina Inactive');
        $inactive->update(['is_active' => false]);

        $names = collect($this->actingAs($this->admin)
            ->getJson(route('lookup.users', ['impersonatable' => 1]))
            ->assertOk()
            ->json('results'))->pluck('text')->all();

        $this->assertContains('Jamal Usman', $names);
        $this->assertContains('Faisal Abas', $names);
        $this->assertNotContains('Aida Admin', $names);   // self
        $this->assertNotContains('Sara Super', $names);   // administrator
        $this->assertNotContains('Ina Inactive', $names); // inactive

        // Role filter.
        $staffRole = Role::where('name', 'Staff')->value('id');
        $rows = $this->getJson(route('lookup.users', ['impersonatable' => 1, 'role' => $staffRole, 'q' => '']))
            ->assertOk()->json('results');

        $this->assertEqualsCanonicalizing(['Jamal Usman', 'Omar Legal'], collect($rows)->pluck('text')->all());
        $this->assertStringStartsWith('Staff · ', $rows[0]['sub']);

        // Search is escaped and narrows.
        $this->getJson(route('lookup.users', ['impersonatable' => 1, 'q' => 'Jam']))
            ->assertOk()->assertJsonCount(1, 'results');
        $this->getJson(route('lookup.users', ['impersonatable' => 1, 'q' => '%']))
            ->assertOk()->assertJsonCount(0, 'results');
    }

    public function test_lookup_for_act_as_is_for_permitted_administrators_only(): void
    {
        // Division Heads may search users for other pickers, but not this one.
        $this->actingAs($this->divisionHead)
            ->getJson(route('lookup.users', ['impersonatable' => 1, 'q' => 'Jamal']))
            ->assertForbidden();

        $this->actingAs($this->staff)
            ->getJson(route('lookup.users', ['impersonatable' => 1]))
            ->assertForbidden();
    }

    /* ---------------- Routes, CSRF, methods ---------------- */

    public function test_start_and_stop_are_post_only_web_routes(): void
    {
        $this->actingAs($this->admin)->get('/impersonate')->assertStatus(405);
        $this->actingAs($this->admin)->get('/impersonate/stop')->assertStatus(405);

        foreach (['impersonate.start', 'impersonate.stop'] as $name) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertSame(['POST'], $route->methods(), $name);
            // The web group carries the session and CSRF check.
            $this->assertContains('web', $route->gatherMiddleware(), $name);
            $this->assertContains('auth', $route->gatherMiddleware(), $name);
        }

        $start = Route::getRoutes()->getByName('impersonate.start')->gatherMiddleware();
        $this->assertContains('can:users.impersonate', $start);
        $this->assertContains('not-impersonating', $start);

        // Stop stays open to the borrowed account (no admin permission on it).
        $stop = Route::getRoutes()->getByName('impersonate.stop')->gatherMiddleware();
        $this->assertEmpty(array_filter($stop, fn ($m) => is_string($m) && str_starts_with($m, 'can:')));
    }

    public function test_stop_route_is_reachable_by_the_borrowed_account(): void
    {
        // The person has no administrator rights, yet "Return" works.
        $this->startActing($this->admin, $this->legalStaff);
        $this->assertAuthenticatedAs($this->legalStaff);

        $this->post(route('impersonate.stop'))->assertRedirect(route('users.index'));
        $this->assertAuthenticatedAs($this->admin);
    }

    /* ---------------- Entry points and history page ---------------- */

    public function test_user_menu_and_users_rows_offer_act_as_to_permitted_administrators(): void
    {
        $html = $this->actingAs($this->admin)->get(route('users.index', ['per_page' => 50]))->assertOk()->getContent();

        $this->assertStringContainsString('data-act-as-open', $html);
        $this->assertStringContainsString('id="act-as-dialog"', $html);
        $this->assertStringContainsString('data-act-as-user="'.$this->staff->id.'"', $html);
        $this->assertStringNotContainsString('data-act-as-user="'.$this->superAdmin->id.'"', $html);
        $this->assertStringNotContainsString('data-act-as-user="'.$this->admin->id.'"', $html);
        $this->assertStringContainsString('data-remote="'.e(route('lookup.users', ['impersonatable' => 1])).'"', $html);

        // Role filter lists roles held by people they may act as, no administrator roles.
        preg_match('/<select id="act-as-role".*?<\/select>/s', $html, $m);
        $this->assertStringContainsString('>Staff<', $m[0]);
        $this->assertStringNotContainsString('Administrator', $m[0]);

        // Others never get it.
        $this->actingAs($this->divisionHead)->get(route('dashboard'))->assertOk()
            ->assertDontSee('data-act-as-open', false)
            ->assertDontSee('id="act-as-dialog"', false);
    }

    public function test_act_as_history_lists_visits_with_filters(): void
    {
        // Two finished visits: the admin as Jamal (with a reason), the Super Administrator as Faisal.
        $this->startActing($this->admin, $this->staff, ['reason' => 'Training check']);
        $this->post(route('impersonate.stop'));
        $this->startActing($this->superAdmin, $this->divisionHead);
        $this->post(route('impersonate.stop'));

        $html = $this->actingAs($this->admin)->get(route('impersonate.index'))->assertOk()->getContent();
        $this->assertStringContainsString('Training check', $html);
        $this->assertStringContainsString('Jamal Usman', $html);
        $this->assertStringContainsString('Faisal Abas', $html);
        $this->assertStringContainsString('Returned to own account', $html);
        $this->assertStringContainsString('data-col-toggle', $html);

        $this->get(route('impersonate.index', ['who' => $this->superAdmin->id]))
            ->assertOk()->assertSee('Faisal Abas')->assertDontSee('Training check');

        $this->get(route('impersonate.index', ['target' => $this->staff->id]))
            ->assertOk()->assertSee('Training check');

        $this->get(route('impersonate.index', ['from' => now()->addDay()->toDateString()]))
            ->assertOk()->assertSee('No visits match these filters');

        // Settings > Access lists it for them.
        $sidebar = $this->get(route('dashboard'))->getContent();
        $this->assertStringContainsString('Act-as history', $sidebar);

        // Not for others.
        $this->actingAs($this->divisionHead)->get(route('impersonate.index'))->assertForbidden();
        $this->actingAs($this->staff)->get(route('impersonate.index'))->assertForbidden();
    }
}
