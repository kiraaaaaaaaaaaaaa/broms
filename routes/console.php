<?php

/*
 * Console routes: closure Artisan commands and the task schedule (loaded by
 * bootstrap/app.php). The bro360:send-* commands are classes in
 * app/Console/Commands. Every scheduled job uses withoutOverlapping() and
 * onOneServer(), so a slow run is never started twice.
 */

use App\Services\Impersonation;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;




// Laravel's default sample command.
Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');



//update the status based on fiscal year
Schedule::command('paps:update-statuses')
    ->daily()
    ->timezone('Asia/Manila')
    ->withoutOverlapping()
    ->onOneServer();


// Track D: overdue task reminders, every morning before office hours.
// Needs the scheduler running (`php artisan schedule:work`, or a cron entry
// for `php artisan schedule:run` every minute) and a queue worker, because
// TaskOverdueReminder is queued.
Schedule::command('bro360:send-overdue-reminders')
    ->dailyAt('07:30')
    ->timezone('Asia/Manila')
    ->withoutOverlapping()
    ->onOneServer();

// Upcoming reminders (tasks due today/tomorrow, activities starting
// today/tomorrow, personal to-dos due today), to the bell and to phones
// that turned on push notifications. Queued, like the overdue reminders.
Schedule::command('bro360:send-upcoming-reminders')
    ->dailyAt('07:00')
    ->timezone('Asia/Manila')
    ->withoutOverlapping()
    ->onOneServer();

// "Act as" visits nobody stopped (browser closed, session expired) are ended
// as "Stopped after no activity" instead of staying "Still acting".
Artisan::command('bro360:close-stale-impersonations', function () {
    $closed = Impersonation::closeStale();
    $this->info($closed === 1 ? '1 act-as visit ended.' : "{$closed} act-as visits ended.");
})->purpose('End "Act as" visits that had no activity for an hour');

// Checked every 15 minutes.
Schedule::command('bro360:close-stale-impersonations')
    ->everyFifteenMinutes()
    ->withoutOverlapping()
    ->onOneServer();
