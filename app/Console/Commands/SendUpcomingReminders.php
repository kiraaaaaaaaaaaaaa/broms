<?php

namespace App\Console\Commands;

use App\Models\PapActivity;
use App\Models\PersonalTodo;
use App\Models\Task;
use App\Models\User;
use App\Notifications\ActivityStartingReminder;
use App\Notifications\PersonalTodoReminder;
use App\Notifications\TaskDueSoonReminder;
use App\Services\ReportService;
use App\Services\WorkflowProgressService;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Morning reminders for what is coming up, sent to the bell and to every
 * device the user turned notifications on for:
 *  - active tasks due today or tomorrow -> the assignee;
 *  - activities (Planned or Ongoing) starting today or tomorrow -> the focal person;
 *  - the user's own open to-dos due today -> that user.
 * Overdue tasks are handled by bro360:send-overdue-reminders.
 *
 * "Today" is the office day in Asia/Manila. Each reminder goes out at most
 * once per item, per user, per day: the scheduled_reminders row is claimed
 * (unique index) before notifying, so overlapping runs cannot both send.
 *
 * Scheduled daily at 07:00 Asia/Manila in routes/console.php. Only active
 * users are reminded.
 */
class SendUpcomingReminders extends Command
{
    protected $signature = 'bro360:send-upcoming-reminders {--dry-run : List what would be sent without sending}';

    protected $description = 'Remind users of tasks due soon, activities starting soon and to-dos due today, once a day';

    /** Activity statuses that still need a reminder. */
    public const ACTIVITY_STATUSES = ['Planned', 'Ongoing'];

    /** --dry-run: list recipients only; claim nothing, send nothing. */
    private bool $dryRun = false;

    /** Reminders sent this run (for the summary line). */
    private int $sent = 0;

    /** Reminders skipped because today's row was already claimed. */
    private int $skipped = 0;

    /** Run the three reminder kinds for the current office day and print a summary. */
    public function handle(): int
    {
        $todayPh = now(SendOverdueReminders::OFFICE_TIMEZONE)->startOfDay();
        $today = $todayPh->toDateString();
        $tomorrow = $todayPh->copy()->addDay()->toDateString();
        $this->dryRun = (bool) $this->option('dry-run');

        $this->tasksDueSoon($todayPh, $today, $tomorrow);
        $this->activitiesStartingSoon($todayPh, $today, $tomorrow);
        $this->todosDueToday($today);

        $this->info($this->dryRun
            ? 'Dry run: nothing was sent.'
            : "Upcoming reminders sent: {$this->sent}; {$this->skipped} skipped (already sent today).");

        return self::SUCCESS;
    }

    /**
     * Active tasks (WorkflowProgressService::ACTIVE_STATUSES) due today or
     * tomorrow: one TaskDueSoonReminder to the primary assignee.
     */
    private function tasksDueSoon(CarbonInterface $todayPh, string $today, string $tomorrow): void
    {
        $tasks = Task::query()
            ->whereNotNull('assigned_to')
            ->whereDate('tasks.due_date', '>=', $today)
            ->whereDate('tasks.due_date', '<=', $tomorrow)
            ->whereHas('status', fn ($q) => $q->whereIn('name', WorkflowProgressService::ACTIVE_STATUSES))
            ->whereHas('assignee', fn ($q) => $q->where('is_active', true))
            ->with(['assignee', 'pap'])
            ->orderBy('tasks.due_date')
            ->get();

        foreach ($tasks as $task) {
            $days = self::daysUntil($task->due_date, $todayPh);
            $controlNo = ReportService::controlNo($task);

            $this->send('task_due_soon', $task->id, $task->assignee, $today, $controlNo . ' due in ' . $days . 'd',
                fn () => new TaskDueSoonReminder($task, $days, $controlNo));
        }
    }

    /**
     * Planned or Ongoing PAP activities starting today or tomorrow: one
     * ActivityStartingReminder to the activity's focal person.
     */
    private function activitiesStartingSoon(CarbonInterface $todayPh, string $today, string $tomorrow): void
    {
        $activities = PapActivity::query()
            ->whereNotNull('focal_user_id')
            ->whereDate('start_date', '>=', $today)
            ->whereDate('start_date', '<=', $tomorrow)
            ->whereIn('status', self::ACTIVITY_STATUSES)
            ->whereHas('focalPerson', fn ($q) => $q->where('is_active', true))
            ->with('focalPerson')
            ->orderBy('start_date')
            ->get();

        foreach ($activities as $activity) {
            $days = self::daysUntil($activity->start_date, $todayPh);

            $this->send('activity_starting', $activity->id, $activity->focalPerson, $today, 'Activity "' . $activity->title . '" in ' . $days . 'd',
                fn () => new ActivityStartingReminder($activity, $days));
        }
    }

    /**
     * The user's own open personal to-dos (type "todo", not done) due
     * today: one PersonalTodoReminder to their owner.
     */
    private function todosDueToday(string $today): void
    {
        $todos = PersonalTodo::query()
            ->where('type', 'todo')
            ->where('status', '!=', 'done')
            ->whereNull('done_at')
            ->whereDate('due_date', $today)
            ->whereHas('user', fn ($q) => $q->where('is_active', true))
            ->with('user')
            ->get();

        foreach ($todos as $todo) {
            $this->send('todo_due', $todo->id, $todo->user, $today, 'To-do #' . $todo->id,
                fn () => new PersonalTodoReminder($todo));
        }
    }

    /**
     * Send one reminder unless it was already sent today. The notification
     * is built only after the claim succeeds.
     *
     * @param  string  $kind  scheduled_reminders.kind (task_due_soon, activity_starting or todo_due)
     * @param  int  $id  id of the task, activity or to-do
     * @param  string  $label  line printed in --dry-run
     * @param  callable(): \Illuminate\Notifications\Notification  $make
     */
    private function send(string $kind, int $id, ?User $user, string $today, string $label, callable $make): void
    {
        if (! $user) {
            return;
        }

        if ($this->dryRun) {
            $this->line($label . '  -> ' . $user->name);

            return;
        }

        if (! $this->claim($kind, $id, $user->id, $today)) {
            $this->skipped++;

            return;
        }

        $user->notify($make());
        $this->sent++;
    }

    /**
     * Insert today's scheduled_reminders row; false when it already exists.
     * The unique (kind, remindable_id, user_id, sent_on) index turns a
     * duplicate into a QueryException, so overlapping runs send only once.
     */
    private function claim(string $kind, int $id, int $userId, string $today): bool
    {
        try {
            DB::table('scheduled_reminders')->insert([
                'kind' => $kind,
                'remindable_id' => $id,
                'user_id' => $userId,
                'sent_on' => $today,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return true;
        } catch (QueryException) {
            return false;
        }
    }

    /** Whole days from the office day to a calendar date (0 = today). */
    public static function daysUntil(?CarbonInterface $date, CarbonInterface $todayPh): int
    {
        if (! $date) {
            return 0;
        }

        $day = Carbon::parse($date->toDateString(), $todayPh->getTimezone())->startOfDay();

        return max(0, (int) $todayPh->diffInDays($day));
    }
}
