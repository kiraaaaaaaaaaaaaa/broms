<?php

namespace Tests\Feature;

use App\Notifications\TaskOverdueReminder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * The bro360:send-overdue-reminders command and TaskOverdueReminder: one
 * reminder per task per Manila day, days overdue counted in office time,
 * the supervisor copied after three days late, completed tasks skipped,
 * and the notification's queue/channel setup.
 *
 * Fixtures: ReportTestCase (staff's overdueTask is 5 days late, legalStaff's
 * task 2 days late). The clock is frozen at 2026-11-18 12:00 PHT.
 */
class ReportOverdueReminderTest extends ReportTestCase
{
    /**
     * Freezes the clock before the fixtures are built, so their relative due
     * dates line up with the Manila date.
     */
    protected function setUp(): void
    {
        // Midday in Manila (04:00 UTC): UTC and PHT agree on the date, so the
        // fixture's "5 days late" is 5 days in office time too.
        Carbon::setTestNow('2026-11-18 04:00:00 UTC');

        parent::setUp();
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
     * The run at 23:30 UTC is already the next day in Manila, so the task is 1 day overdue.
     */
    public function test_scheduled_run_uses_the_manila_date_not_utc(): void
    {
        Notification::fake();

        // Due 2026-11-18; the scheduled run is 07:30 PHT on Nov 19.
        $task = $this->makeTask($this->papRod, $this->staff, 'In Progress', Carbon::parse('2026-11-18'));

        // 07:30 PHT on Nov 19 = 23:30 UTC on Nov 18, when the schedule fires.
        Carbon::setTestNow('2026-11-18 23:30:00 UTC');

        $this->artisan('bro360:send-overdue-reminders')->assertSuccessful();

        Notification::assertSentTo(
            $this->staff,
            TaskOverdueReminder::class,
            fn (TaskOverdueReminder $n) => $n->task->is($task) && $n->toDatabase($this->staff)['days_overdue'] === 1
        );

        $row = DB::table('task_overdue_reminders')->where('task_id', $task->id)->first();
        $this->assertNotNull($row);
        $this->assertSame('2026-11-19', substr((string) $row->sent_on, 0, 10));
        $this->assertSame(1, (int) $row->days_overdue);
    }

    /**
     * A manual run on one Manila day does not block the scheduled run on the next.
     */
    public function test_manual_morning_run_does_not_swallow_next_mornings_reminders(): void
    {
        Notification::fake();

        // 09:00 PHT Nov 18 (01:00 UTC Nov 18): a manual run.
        Carbon::setTestNow('2026-11-18 01:00:00 UTC');
        $this->artisan('bro360:send-overdue-reminders')->assertSuccessful();
        Notification::assertSentToTimes($this->staff, TaskOverdueReminder::class, 1);

        // 07:30 PHT Nov 19 (23:30 UTC Nov 18): the scheduled run must still send.
        Carbon::setTestNow('2026-11-18 23:30:00 UTC');
        $this->artisan('bro360:send-overdue-reminders')->assertSuccessful();
        Notification::assertSentToTimes($this->staff, TaskOverdueReminder::class, 2);

        $this->assertSame(
            ['2026-11-18', '2026-11-19'],
            DB::table('task_overdue_reminders')->where('task_id', $this->overdueTask->id)->orderBy('sent_on')->pluck('sent_on')
                ->map(fn ($d) => substr((string) $d, 0, 10))->all()
        );
    }

    public function test_sends_one_reminder_per_task_per_day(): void
    {
        Notification::fake();

        $this->artisan('bro360:send-overdue-reminders')->assertSuccessful();
        $this->artisan('bro360:send-overdue-reminders')->assertSuccessful();

        // Staff has one overdue task (5 days late): one reminder only.
        Notification::assertSentToTimes($this->staff, TaskOverdueReminder::class, 1);
        // Legal staff's task is 2 days late.
        Notification::assertSentToTimes($this->legalStaff, TaskOverdueReminder::class, 1);

        $this->assertDatabaseCount('task_overdue_reminders', 2);

        // Next day: reminded again.
        $this->travel(1)->days();
        $this->artisan('bro360:send-overdue-reminders')->assertSuccessful();

        Notification::assertSentToTimes($this->staff, TaskOverdueReminder::class, 2);
    }

    public function test_supervisor_is_copied_only_after_three_days(): void
    {
        Notification::fake();

        $this->artisan('bro360:send-overdue-reminders')->assertSuccessful();

        // 5 days late: the section supervisor is told.
        Notification::assertSentTo(
            $this->supervisor,
            TaskOverdueReminder::class,
            fn (TaskOverdueReminder $n) => $n->forSupervisor && $n->task->is($this->overdueTask)
        );

        // 2 days late (Legal Division, no section): the Division Head is not told yet.
        Notification::assertNotSentTo($this->otherDivisionHead, TaskOverdueReminder::class);
    }

    /**
     * The payload states the days overdue and stores the task id, not a URL.
     */
    public function test_completed_tasks_are_not_reminded_and_payload_is_specific(): void
    {
        Notification::fake();

        $this->artisan('bro360:send-overdue-reminders')->assertSuccessful();

        Notification::assertSentTo($this->staff, TaskOverdueReminder::class, function (TaskOverdueReminder $n) {
            $data = $n->toDatabase($this->staff);

            return $n->task->is($this->overdueTask)
                && $data['days_overdue'] === 5
                && str_contains($data['message'], '5 days overdue')
                // The link is built when the notification is shown (it
                // carries the task id, not an absolute URL).
                && $data['task_id'] === $this->overdueTask->id
                && ! array_key_exists('url', $data);
        });

        Notification::assertNotSentTo($this->staff, TaskOverdueReminder::class, fn ($n) => $n->task->is($this->completedTask));
    }

    /**
     * With no push device the reminder uses the database channel only, and it is queued.
     */
    public function test_notification_is_queued_and_stored_in_database_channel(): void
    {
        $notification = new TaskOverdueReminder($this->overdueTask, 5);

        $this->assertInstanceOf(\Illuminate\Contracts\Queue\ShouldQueue::class, $notification);
        $this->assertSame(['database'], $notification->via($this->staff));
    }
}
