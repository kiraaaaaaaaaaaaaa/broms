<?php

namespace Tests\Feature;

use App\Models\PapActivity;
use App\Models\PersonalTodo;
use App\Notifications\ActivityStartingReminder;
use App\Notifications\PersonalTodoReminder;
use App\Notifications\TaskAssigned;
use App\Notifications\TaskDueSoonReminder;
use App\Notifications\TaskOverdueReminder;
use App\Notifications\TestPushNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use NotificationChannels\WebPush\WebPushChannel;

/**
 * Web push: device subscribe/unsubscribe/resubscribe endpoints, removing a
 * device on sign-out, the test push, when notifications add the WebPush
 * channel, the push payload, and the bro360:send-upcoming-reminders command
 * (tasks due today/tomorrow, activities starting, personal to-dos, once a
 * day, on the Manila date).
 *
 * Fixtures: ReportTestCase. The clock is frozen at 2026-11-18 12:00 PHT and
 * test VAPID keys are configured.
 */
class PushNotificationTest extends ReportTestCase
{
    private const ENDPOINT = 'https://fcm.googleapis.com/fcm/send/test-endpoint-123';

    /**
     * Freezes the clock before the fixtures are built and sets VAPID keys so
     * the push channel is enabled.
     */
    protected function setUp(): void
    {
        // Midday in Manila, so UTC and PHT agree on the date.
        Carbon::setTestNow('2026-11-18 04:00:00 UTC');

        parent::setUp();

        config([
            'webpush.vapid.public_key' => 'test-public-key',
            'webpush.vapid.private_key' => 'test-private-key',
        ]);
    }

    /**
     * Releases the frozen clock.
     */
    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * A browser PushSubscription payload as public/js/push.js posts it.
     */
    private function subscription(string $endpoint = self::ENDPOINT): array
    {
        return [
            'endpoint' => $endpoint,
            'keys' => ['p256dh' => 'BPubKeyExample', 'auth' => 'AuthSecret'],
        ];
    }

    // ---- Subscriptions ----

    public function test_guests_cannot_subscribe(): void
    {
        $this->postJson('/push/subscribe', $this->subscription())->assertUnauthorized();
    }

    public function test_user_can_subscribe_and_unsubscribe_a_device(): void
    {
        $this->actingAs($this->staff)
            ->postJson('/push/subscribe', $this->subscription())
            ->assertOk()
            ->assertJson(['subscribed' => true]);

        $this->assertDatabaseHas('push_subscriptions', [
            'subscribable_id' => $this->staff->id,
            'endpoint' => self::ENDPOINT,
            'public_key' => 'BPubKeyExample',
        ]);

        $this->actingAs($this->staff)
            ->postJson('/push/unsubscribe', ['endpoint' => self::ENDPOINT])
            ->assertOk();

        $this->assertDatabaseCount('push_subscriptions', 0);
    }

    /**
     * Only the endpoint posted with the sign-out form is removed.
     */
    public function test_signing_out_turns_off_the_device_the_browser_reports(): void
    {
        $other = 'https://fcm.googleapis.com/fcm/send/another-device';

        $this->staff->updatePushSubscription(self::ENDPOINT, 'BPubKeyExample', 'AuthSecret', 'aes128gcm');
        $this->staff->updatePushSubscription($other, 'BPubKeyExample', 'AuthSecret', 'aes128gcm');
        $this->supervisor->updatePushSubscription('https://fcm.googleapis.com/fcm/send/supervisor-phone', 'BPubKeyExample', 'AuthSecret', 'aes128gcm');

        // public/js/push.js sends the endpoint with the sign-out form.
        $this->actingAs($this->staff)
            ->post(route('logout'), ['push_endpoint' => self::ENDPOINT])
            ->assertRedirect('/login');

        $this->assertGuest();
        $this->assertDatabaseMissing('push_subscriptions', ['endpoint' => self::ENDPOINT]);
        // The account's other devices, and other people, keep theirs.
        $this->assertDatabaseHas('push_subscriptions', ['endpoint' => $other, 'subscribable_id' => $this->staff->id]);
        $this->assertDatabaseHas('push_subscriptions', ['subscribable_id' => $this->supervisor->id]);
    }

    /**
     * With no push_endpoint posted, devices subscribed in this session are still removed.
     */
    public function test_signing_out_removes_devices_turned_on_in_this_session_even_without_the_script(): void
    {
        $this->actingAs($this->staff)
            ->postJson('/push/subscribe', $this->subscription())
            ->assertOk();

        $this->actingAs($this->staff)->post(route('logout'))->assertRedirect('/login');

        $this->assertDatabaseCount('push_subscriptions', 0);
    }

    public function test_signing_out_cannot_remove_another_accounts_device(): void
    {
        $this->supervisor->updatePushSubscription(self::ENDPOINT, 'BPubKeyExample', 'AuthSecret', 'aes128gcm');

        $this->actingAs($this->staff)
            ->post(route('logout'), ['push_endpoint' => self::ENDPOINT])
            ->assertRedirect('/login');

        $this->assertDatabaseHas('push_subscriptions', ['endpoint' => self::ENDPOINT, 'subscribable_id' => $this->supervisor->id]);
    }

    /**
     * Sign-out forms carry data-logout-form, and push.js reads it to send the endpoint.
     */
    public function test_sign_out_forms_are_marked_for_the_push_script(): void
    {
        $html = $this->actingAs($this->staff)->get(route('dashboard'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<form method="POST" data-logout-form action="'.preg_quote(route('logout'), '/').'"/', $html);

        $js = file_get_contents(public_path('js/push.js'));
        $this->assertStringContainsString('data-logout-form', $js);
        $this->assertStringContainsString('push_endpoint', $js);
        $this->assertStringContainsString('subscription.unsubscribe()', $js);
    }

    public function test_subscribe_rejects_non_https_endpoints(): void
    {
        $this->actingAs($this->staff)
            ->postJson('/push/subscribe', $this->subscription('http://evil.test/push'))
            ->assertUnprocessable();
    }

    /**
     * The same endpoint subscribed by a second user is reassigned, not duplicated.
     */
    public function test_shared_device_moves_to_the_user_who_signed_in_last(): void
    {
        $this->actingAs($this->staff)->postJson('/push/subscribe', $this->subscription())->assertOk();
        $this->actingAs($this->supervisor)->postJson('/push/subscribe', $this->subscription())->assertOk();

        $this->assertDatabaseCount('push_subscriptions', 1);
        $this->assertSame(0, $this->staff->pushSubscriptions()->count());
        $this->assertSame(1, $this->supervisor->pushSubscriptions()->count());
    }

    /**
     * A browser-rotated endpoint replaces the old one only for its owner.
     */
    public function test_resubscribe_only_replaces_the_users_own_subscription(): void
    {
        $this->staff->updatePushSubscription(self::ENDPOINT, 'k', 't', 'aes128gcm');
        $new = $this->subscription('https://fcm.googleapis.com/fcm/send/new-endpoint');

        // Someone else's endpoint: refused.
        $this->actingAs($this->supervisor)
            ->postJson('/push/resubscribe', ['old_endpoint' => self::ENDPOINT, 'subscription' => $new])
            ->assertNotFound();

        $this->actingAs($this->staff)
            ->postJson('/push/resubscribe', ['old_endpoint' => self::ENDPOINT, 'subscription' => $new])
            ->assertOk();

        $this->assertSame(
            ['https://fcm.googleapis.com/fcm/send/new-endpoint'],
            $this->staff->pushSubscriptions()->pluck('endpoint')->all()
        );
    }

    /**
     * POST /push/test fails with 422 until the user has a device.
     */
    public function test_test_push_needs_a_subscribed_device(): void
    {
        Notification::fake();

        $this->actingAs($this->staff)->postJson('/push/test')->assertUnprocessable();

        $this->staff->updatePushSubscription(self::ENDPOINT, 'k', 't', 'aes128gcm');

        $this->actingAs($this->staff)->postJson('/push/test')->assertOk();
        Notification::assertSentTo($this->staff, TestPushNotification::class);
    }

    // ---- Channels ----

    public function test_push_channel_is_added_only_for_users_with_a_device(): void
    {
        $notification = new TaskAssigned($this->overdueTask, 'Supervisor');

        $this->assertSame(['database'], $notification->via($this->staff));

        $this->staff->updatePushSubscription(self::ENDPOINT, 'k', 't', 'aes128gcm');

        $this->assertSame(['database', WebPushChannel::class], $notification->via($this->staff));
    }

    /**
     * Without a VAPID private key, notifications fall back to the database channel only.
     */
    public function test_push_is_skipped_when_vapid_keys_are_missing(): void
    {
        config(['webpush.vapid.private_key' => null]);
        $this->staff->updatePushSubscription(self::ENDPOINT, 'k', 't', 'aes128gcm');

        $this->assertSame(['database'], (new TaskAssigned($this->overdueTask, 'Supervisor'))->via($this->staff));
    }

    /**
     * The push title matches the bell entry and the click opens notifications.open for it.
     */
    public function test_push_message_reuses_the_bell_title_and_opens_the_bell_entry(): void
    {
        $this->staff->updatePushSubscription(self::ENDPOINT, 'k', 't', 'aes128gcm');

        $notification = new TaskOverdueReminder($this->overdueTask, 5);
        $notification->id = 'b0e1c7a2-0000-4000-8000-000000000001';

        $payload = $notification->toWebPush($this->staff)->toArray();

        $this->assertSame('Your task is overdue', $payload['title']);
        $this->assertStringContainsString('is 5 days overdue', $payload['body']);
        $this->assertSame('/notifications/'.$notification->id.'/open', $payload['data']['url']);
    }

    public function test_bell_entry_is_still_written_immediately_for_previously_sync_notifications(): void
    {
        // TaskAssigned is now queued for the push, but the bell row stays sync.
        $this->assertSame(['database' => 'sync'], (new TaskAssigned($this->overdueTask, 'X'))->viaConnections());
    }

    // ---- Upcoming reminders ----

    /**
     * Only active tasks due today or tomorrow, non-cancelled activities starting
     * soon and open to-dos (not notes) get a reminder, and a second run the
     * same day sends nothing new.
     */
    public function test_upcoming_reminders_cover_tasks_activities_and_todos_once_a_day(): void
    {
        Notification::fake();

        $dueToday = $this->makeTask($this->papRod, $this->staff, 'Pending', now());
        $dueTomorrow = $this->makeTask($this->papRod, $this->staff, 'In Progress', now()->addDay());
        $this->makeTask($this->papRod, $this->staff, 'In Progress', now()->addDays(3)); // too far
        $this->makeTask($this->papRod, $this->staff, 'Completed', now());              // not active

        $activity = PapActivity::create([
            'pap_id' => $this->papRod->id,
            'title' => 'Stakeholder Forum',
            'location' => 'Cotabato City',
            'start_date' => now()->addDay()->toDateString(),
            'status' => 'Planned',
            'focal_user_id' => $this->supervisor->id,
        ]);
        PapActivity::create([
            'pap_id' => $this->papRod->id,
            'title' => 'Cancelled Forum',
            'start_date' => now()->toDateString(),
            'status' => 'Cancelled',
            'focal_user_id' => $this->supervisor->id,
        ]);

        $todo = PersonalTodo::create(['user_id' => $this->legalStaff->id, 'type' => 'todo', 'body' => 'Call the treasurer', 'due_date' => now()->toDateString()]);
        PersonalTodo::create(['user_id' => $this->legalStaff->id, 'type' => 'note', 'body' => 'A note', 'due_date' => now()->toDateString()]);
        PersonalTodo::create(['user_id' => $this->legalStaff->id, 'type' => 'todo', 'body' => 'Done', 'status' => 'done', 'due_date' => now()->toDateString()]);

        // Run twice: sent reminders are recorded in scheduled_reminders and not repeated.
        $this->artisan('bro360:send-upcoming-reminders')->assertSuccessful();
        $this->artisan('bro360:send-upcoming-reminders')->assertSuccessful();

        Notification::assertSentToTimes($this->staff, TaskDueSoonReminder::class, 2);
        Notification::assertSentTo($this->staff, TaskDueSoonReminder::class,
            fn (TaskDueSoonReminder $n) => $n->task->is($dueToday) && $n->toDatabase($this->staff)['type'] === 'task_due_today');
        Notification::assertSentTo($this->staff, TaskDueSoonReminder::class,
            fn (TaskDueSoonReminder $n) => $n->task->is($dueTomorrow) && $n->daysUntilDue === 1);

        Notification::assertSentToTimes($this->supervisor, ActivityStartingReminder::class, 1);
        Notification::assertSentTo($this->supervisor, ActivityStartingReminder::class,
            fn (ActivityStartingReminder $n) => $n->activity->is($activity)
                && $n->toDatabase($this->supervisor)['url'] === '/activities/'.$activity->id);

        Notification::assertSentToTimes($this->legalStaff, PersonalTodoReminder::class, 1);
        Notification::assertSentTo($this->legalStaff, PersonalTodoReminder::class, fn ($n) => $n->todo->is($todo));

        $this->assertDatabaseCount('scheduled_reminders', 4);
    }

    /**
     * "Today" is the Asia/Manila date, which can be a day ahead of UTC.
     */
    public function test_upcoming_reminders_use_the_manila_date(): void
    {
        Notification::fake();

        // 07:00 PHT Nov 19 = 23:00 UTC Nov 18: a task due Nov 19 is due "today".
        $task = $this->makeTask($this->papRod, $this->staff, 'Pending', Carbon::parse('2026-11-19'));
        Carbon::setTestNow('2026-11-18 23:00:00 UTC');

        $this->artisan('bro360:send-upcoming-reminders')->assertSuccessful();

        Notification::assertSentTo($this->staff, TaskDueSoonReminder::class,
            fn (TaskDueSoonReminder $n) => $n->task->is($task) && $n->daysUntilDue === 0);
        $this->assertSame('2026-11-19', substr((string) DB::table('scheduled_reminders')->value('sent_on'), 0, 10));
    }

    public function test_layout_links_the_manifest_and_push_script(): void
    {
        $this->actingAs($this->staff)
            ->get(route('notifications.index'))
            ->assertOk()
            ->assertSee('manifest.webmanifest', false)
            ->assertSee('js/push.js', false)
            ->assertSee('data-push-control', false)
            ->assertSee('name="vapid-public-key" content="test-public-key"', false);
    }
}
