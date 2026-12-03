<?php

namespace App\Console\Commands;

use App\Models\SystemSetting;
use App\Models\User;
use App\Services\SystemModeException;
use App\Services\SystemModeService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Gate;

/**
 * php artisan bro360:mode                       show the current mode
 * php artisan bro360:mode demo [--force]        load demo data
 * php artisan bro360:mode production --keep=admin@example.org [--force]
 *
 * The same rules as Settings > System mode (SystemModeService). For IT
 * and Docker; --force skips the questions (and, for production, counts as
 * "I have a backup of the database").
 *
 * Demo loads the sample organization, accounts and work. Production empties
 * every table except SystemModeService::KEEP_TABLES (all organization, work,
 * document and budget data), deletes uploaded files, removes every account
 * except one active administrator (one that passes the system.manage gate),
 * and leaves the setup wizard for that administrator. The actual work is done by
 * SystemModeService; this command only gathers options and confirmations.
 */
class SystemModeCommand extends Command
{
    protected $signature = 'bro360:mode
        {mode? : demo or production (leave out to show the current mode)}
        {--keep= : Production: email of the administrator account to keep}
        {--force : Do not ask for confirmation}';

    protected $description = 'Show or change the BROMS System mode (Demo / Production)';

    /** Show the current mode, or dispatch to the demo / production switch. */
    public function handle(SystemModeService $service): int
    {
        $mode = $this->argument('mode');

        if ($mode === null) {
            return $this->status($service);
        }

        return match ($mode) {
            SystemSetting::MODE_DEMO => $this->demo($service),
            SystemSetting::MODE_PRODUCTION => $this->production($service),
            default => $this->invalid($mode),
        };
    }

    /** Print the mode, whether Production setup is finished, and record counts. */
    private function status(SystemModeService $service): int
    {
        $this->line('System mode: <info>'.SystemSetting::modeLabel().'</info>');

        if (SystemSetting::isProduction()) {
            $this->line('Setup: '.(SystemSetting::needsSetup() ? '<comment>not finished</comment>' : 'finished'));
        }

        $this->table(['Records', 'Count'], array_map(
            fn (array $row) => [$row['label'], $row['count']],
            array_values($service->counts()),
        ));

        return self::SUCCESS;
    }

    /**
     * Switch to Demo mode and load the demo data, unless already in Demo or
     * SystemModeService::demoBlockedReason() refuses. Warns when
     * DEMO_USER_PASSWORD is unset, since new demo accounts then get a random
     * password nobody knows.
     */
    private function demo(SystemModeService $service): int
    {
        if (SystemSetting::isDemo()) {
            $this->info('BROMS is already in Demo mode.');

            return self::SUCCESS;
        }

        if (($reason = $service->demoBlockedReason()) !== null) {
            $this->error($reason);

            return self::FAILURE;
        }

        if (! $this->option('force') && ! $this->confirm('Load the demo organization, demo accounts and sample work?', true)) {
            $this->line('Nothing changed.');

            return self::FAILURE;
        }

        try {
            $service->enableDemo();
        } catch (SystemModeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info('Demo data loaded. BROMS is now in Demo mode.');

        if (! filled(config('bro360.demo_password'))) {
            $this->warn('DEMO_USER_PASSWORD is not set, so new demo accounts have a random password nobody knows. Set it in .env and run this again.');
        }

        return self::SUCCESS;
    }

    /**
     * Switch to Production: empty every table except
     * SystemModeService::KEEP_TABLES, delete uploaded files and remove every
     * account except --keep. Allowed again while already in Production
     * (empties it again).
     * Asks for confirmation and, on a non-SQLite database (SQLite is copied
     * to storage/backups automatically), for confirmation that a backup
     * exists; --force answers both.
     */
    private function production(SystemModeService $service): int
    {
        $email = trim((string) $this->option('keep'));

        if ($email === '') {
            $this->error('Name the administrator account to keep: --keep=email@example.org');

            return self::FAILURE;
        }

        $keep = User::where('email', $email)->first();

        // The kept account must be able to sign in and finish setup,
        // otherwise nobody could administer the emptied system.
        if (! $keep || ! $keep->is_active || ! Gate::forUser($keep)->allows('system.manage')) {
            $this->error("{$email} must be an active account that can manage the system (an administrator).");

            return self::FAILURE;
        }

        if (SystemSetting::isProduction()) {
            $this->warn('BROMS is already in Production mode. Continuing empties it again.');
        }

        $force = (bool) $this->option('force');

        if (! $force) {
            $this->warn('This deletes every PAP, activity, task, document, sector, division, fiscal year and all accounts except '.$email.'.');

            if (! $this->confirm('Switch to Production?')) {
                $this->line('Nothing changed.');

                return self::FAILURE;
            }
        }

        $backupConfirmed = $force;

        if ($service->needsManualBackup() && ! $force) {
            $backupConfirmed = $this->confirm('Do you have a backup of the database?');

            if (! $backupConfirmed) {
                $this->error('Make a backup first. Nothing changed.');

                return self::FAILURE;
            }
        }

        try {
            $report = $service->switchToProduction($keep, $backupConfirmed);
        } catch (SystemModeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("BROMS is now in Production mode. {$report['tables']} tables emptied, {$report['users_removed']} accounts removed.");

        if ($report['backup']) {
            $this->line('Backup: '.$report['backup']);
        }

        $this->line("Sign in as {$email} to run the setup wizard.");

        if ($service->usesSharedDemoPassword($keep)) {
            $this->warn("{$email} still has the shared demo password. Sign in and change it under My profile before anything else.");
        }

        return self::SUCCESS;
    }

    /** Reject a mode argument other than demo or production. */
    private function invalid(string $mode): int
    {
        $this->error("Unknown mode \"{$mode}\". Use demo or production.");

        return self::FAILURE;
    }
}
