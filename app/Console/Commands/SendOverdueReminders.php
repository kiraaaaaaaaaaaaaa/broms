<?php

namespace App\Console\Commands;

use App\Models\Task;
use App\Models\User;
use App\Notifications\TaskOverdueReminder;
use App\Services\ReportService;
use App\Services\WorkflowProgressService;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Reminds assignees of overdue tasks, at most once per task per day.
 *
 * Overdue = an active task (WorkflowProgressService::ACTIVE_STATUSES:
 * Pending, In Progress, For Review or For Revision) with a due date before
 * today in Asia/Manila. "Today" is always taken in the office timezone,
 * explicitly, so the result is right even if APP_TIMEZONE is set to UTC
 * (the 07:30 PHT run would then be 23:30 UTC on the previous date).
 * More than 3 days late: the assignee's Supervisor (same section) is also
 * notified; with no Supervisor in the section, the Division Head.
 *
 * The once-a-day guarantee is the unique (task_id, sent_on) index on
 * task_overdue_reminders: the row is claimed before notifying, so two
 * overlapping runs cannot both send.
 *
 * Scheduled daily at 07:30 Asia/Manila in routes/console.php.
 * TaskOverdueReminder is queued, so a queue worker must be running.
 */
class SendOverdueReminders extends Command
{
    protected $signature = 'bro360:send-overdue-reminders {--dry-run : List what would be sent without sending}';

    protected $description = 'Notify assignees (and supervisors after 3 days) about overdue tasks, once per task per day';

    /** Days overdue after which the supervisor (or Division Head) is copied. */
    public const SUPERVISOR_AFTER_DAYS = 3;

    /** Office timezone that defines "today" (also used by SendUpcomingReminders). */
    public const OFFICE_TIMEZONE = 'Asia/Manila';

    /**
     * Find every overdue active task with an assignee, skip those already
     * reminded today, claim a reminder row and notify the assignee (plus
     * supervisors past SUPERVISOR_AFTER_DAYS). With --dry-run nothing is
     * written or sent; the would-be recipients are listed instead.
     */
    public function handle(): int
    {
        $todayPh = now(self::OFFICE_TIMEZONE)->startOfDay();
        $today = $todayPh->toDateString();
        $dryRun = (bool) $this->option('dry-run');

        $tasks = Task::query()
            ->whereNotNull('tasks.due_date')
            ->whereDate('tasks.due_date', '<', $today)
            ->whereHas('status', fn ($q) => $q->whereIn('name', WorkflowProgressService::ACTIVE_STATUSES))
            ->whereNotNull('assigned_to')
            ->orderBy('tasks.due_date')
            ->with(['status', 'assignee', 'pap'])
            ->get();

        // Pre-filter of today's claims; claim() below is what actually
        // guarantees once-per-day when two runs overlap.
        $alreadySent = DB::table('task_overdue_reminders')
            ->where('sent_on', $today)
            ->pluck('task_id')
            ->map(fn ($id) => (int) $id)
            ->flip();

        $sent = 0;
        $skipped = 0;

        foreach ($tasks as $task) {
            if ($alreadySent->has((int) $task->id) || !$task->assignee) {
                $skipped++;
                continue;
            }

            $days = self::daysOverdueOn($task, $todayPh);
            $supervisors = $days > self::SUPERVISOR_AFTER_DAYS ? $this->supervisorsFor($task) : collect();
            $recipients = collect([$task->assignee])->merge($supervisors)->unique('id');

            if ($dryRun) {
                $this->line(sprintf('%s  %d days  -> %s', ReportService::controlNo($task), $days, $recipients->pluck('name')->implode(', ')));
                continue;
            }

            if (!$this->claim($task, $today, $days, $recipients)) {
                $skipped++;
                continue;
            }

            $controlNo = ReportService::controlNo($task);

            $task->assignee->notify(new TaskOverdueReminder($task, $days, false, $task->assignee->name, $controlNo));

            foreach ($supervisors as $supervisor) {
                // The assignee already got the personal reminder above.
                if ((int) $supervisor->id === (int) $task->assigned_to) {
                    continue;
                }

                $supervisor->notify(new TaskOverdueReminder($task, $days, true, $task->assignee->name, $controlNo));
            }

            $sent++;
        }

        $this->info($dryRun
            ? "Dry run: {$tasks->count()} overdue tasks checked."
            : "Overdue reminders sent for {$sent} " . str('task')->plural($sent) . "; {$skipped} skipped (already reminded today or no assignee).");

        return self::SUCCESS;
    }

    /**
     * Whole days between the due date and the given office day. The due date
     * is a calendar date, so it is read in the office timezone too.
     */
    public static function daysOverdueOn(Task $task, \Carbon\CarbonInterface $todayPh): int
    {
        $due = \Illuminate\Support\Carbon::parse($task->due_date->toDateString(), $todayPh->getTimezone())->startOfDay();

        return max(0, (int) $due->diffInDays($todayPh));
    }

    /**
     * Insert today's row; false when another run already claimed it.
     * The unique (task_id, sent_on) index turns a duplicate insert into a
     * QueryException, which is the "already claimed" signal. days_overdue
     * is capped to fit its unsigned smallint column.
     */
    private function claim(Task $task, string $today, int $days, Collection $recipients): bool
    {
        try {
            DB::table('task_overdue_reminders')->insert([
                'task_id' => $task->id,
                'sent_on' => $today,
                'days_overdue' => min($days, 65535),
                'notified_user_ids' => $recipients->pluck('id')->implode(','),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return true;
        } catch (QueryException) {
            return false;
        }
    }

    /**
     * Who is copied on a task more than SUPERVISOR_AFTER_DAYS late: the
     * Supervisors of the assignee's section (organizational unit); when the
     * assignee has no section or it has no Supervisor, the Division Heads of
     * the assignee's division (or,
     * for an assignee without a division, the task's PAP division). The
     * assignee is never included.
     *
     * @return Collection<int, User>
     */
    private function supervisorsFor(Task $task): Collection
    {
        $assignee = $task->assignee;

        if ($assignee->organizational_unit_id) {
            $supervisors = User::query()
                ->where('organizational_unit_id', $assignee->organizational_unit_id)
                ->whereKeyNot($assignee->id)
                ->whereHas('roles', fn ($q) => $q->where('name', 'Supervisor'))
                ->get();

            if ($supervisors->isNotEmpty()) {
                return $supervisors;
            }
        }

        $divisionId = $assignee->division_id ?: $task->pap?->division_id;

        if (!$divisionId) {
            return collect();
        }

        return User::query()
            ->where('division_id', $divisionId)
            ->whereKeyNot($assignee->id)
            ->whereHas('roles', fn ($q) => $q->where('name', 'Division Head'))
            ->get();
    }
}
