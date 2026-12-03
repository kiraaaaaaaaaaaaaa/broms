<?php

namespace App\Services;

use App\Models\SystemSetting;
use App\Models\User;
use Database\Seeders\DemoBudgetSeeder;
use Database\Seeders\DemoDocumentSeeder;
use Database\Seeders\DemoOrgSeeder;
use Database\Seeders\DemoUserSeeder;
use Database\Seeders\DemoWorkSeeder;
use Database\Seeders\DocumentCategorySeeder;
use Database\Seeders\PapStatusSeeder;
use Database\Seeders\TaskStatusSeeder;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Demo / Production mode (Settings > System mode, `php artisan bro360:mode`).
 *
 * Demo: the demo organization, one account per role and sample work, for
 * training. It is only loaded into a system that is not in Production and
 * holds no real work or set-up records, so practice records never mix with
 * real ones.
 *
 * Production: every table is emptied except KEEP_TABLES (access control,
 * status lists, Google Drive connection, settings, framework tables), all
 * user accounts except the person switching are removed, uploaded files are
 * deleted and the setup wizard runs on the next page. Because only the
 * allowlist survives, tables added later (numbering counters such as
 * id_sequences / document_sequences included) are emptied by default.
 * Google Drive folders and files are not touched.
 *
 * Callers: SystemSettingsController (/system, permission system.manage),
 * SystemModeCommand and DatabaseSeeder. The current mode lives in
 * SystemSetting (system_settings table). Refusals and failures are thrown
 * as SystemModeException with a message meant for the screen.
 */
class SystemModeService
{
    /** Seeders run by "Load demo data" (and DatabaseSeeder in Demo mode). */
    public const DEMO_SEEDERS = [
        DemoOrgSeeder::class,
        DemoUserSeeder::class,
        DemoWorkSeeder::class,
        DemoDocumentSeeder::class,
        DemoBudgetSeeder::class,
    ];

    /** Status lists the demo seeders need (idempotent, normally present). */
    public const REFERENCE_SEEDERS = [
        TaskStatusSeeder::class,
        PapStatusSeeder::class,
        DocumentCategorySeeder::class,
    ];

    /**
     * Tables kept as they are when switching to Production. "users" and
     * "role_user" are handled separately (only the acting account stays).
     */
    public const KEEP_TABLES = [
        'migrations',
        'roles',
        'permissions',
        'permission_role',
        'task_statuses',
        'pap_statuses',
        'document_categories',
        'google_drive_settings',
        'google_drive_connections',
        'system_settings',
        'cache',
        'cache_locks',
        'jobs',
        'sessions',
        'password_reset_tokens',
    ];

    /**
     * Work records => the column naming who created them. realWorkCount()
     * uses the creator to tell demo records from real ones.
     */
    public const WORK_TABLES = [
        'paps' => 'created_by',
        'pap_activities' => 'created_by',
        'tasks' => 'created_by',
        'documents' => 'uploaded_by',
    ];

    /** Folders with uploaded files, per storage disk (deleted by deleteUploads()). */
    public const UPLOAD_DIRECTORIES = [
        'local' => ['documents', 'task-attachments', 'attachments'],
        'public' => ['documents', 'task-attachments', 'attachments'],
    ];

    /** Columns on the kept account that point at emptied tables. */
    private const KEPT_USER_LINKS = ['office_id', 'division_id', 'organizational_unit_id', 'position_id'];

    /** Record counts for the System mode screen, in display order. */
    private const COUNTED = [
        'users' => 'User accounts',
        'offices' => 'Sectors',
        'divisions' => 'Divisions',
        'organizational_units' => 'Sections',
        'fiscal_years' => 'Fiscal years',
        'paps' => 'PAPs',
        'pap_activities' => 'Activities',
        'tasks' => 'Tasks',
        'documents' => 'Documents',
    ];

    /**
     * Row counts of the main tables (COUNTED), shown on the System mode
     * screen and by `php artisan bro360:mode` (no argument) so the person sees what a switch
     * would affect. Tables that do not exist yet are skipped.
     *
     * @return array<string, array{label: string, count: int}>
     */
    public function counts(): array
    {
        $counts = [];

        foreach (self::COUNTED as $table => $label) {
            if (Schema::hasTable($table)) {
                $counts[$table] = ['label' => $label, 'count' => DB::table($table)->count()];
            }
        }

        return $counts;
    }

    /* ------------------------------------------------------------------
     | Demo
     * ------------------------------------------------------------------ */

    /**
     * Work records that are not demo data: created by someone other than a
     * demo account (or by nobody). In Production mode every work record is
     * real.
     */
    public function realWorkCount(): int
    {
        $everything = SystemSetting::isProduction();
        $demoIds = $everything
            ? []
            : DB::table('users')->whereIn('email', DemoUserSeeder::emails())->pluck('id')->all();

        $count = 0;

        foreach (self::WORK_TABLES as $table => $creator) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            $query = DB::table($table);

            if (! $everything) {
                // A record with no creator cannot be proven to be demo data,
                // so it counts as real.
                $query->where(function ($where) use ($creator, $demoIds) {
                    $where->whereNull($creator);

                    // With no demo accounts present, every created record is real.
                    if ($demoIds !== []) {
                        $where->orWhereNotIn($creator, $demoIds);
                    } else {
                        $where->orWhereNotNull($creator);
                    }
                });
            }

            $count += $query->count();
        }

        return $count;
    }

    /**
     * Sectors, divisions and fiscal years that the demo seeders did not
     * write (DemoOrgSeeder::SETUP_KEYS). Loading the demo over them would
     * rename real sectors and divisions or leave two active fiscal years.
     */
    public function realSetupCount(): int
    {
        $count = 0;

        foreach (DemoOrgSeeder::SETUP_KEYS as $table => [$column, $demoKeys]) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            $count += DB::table($table)
                ->where(fn ($where) => $where->whereNull($column)->orWhereNotIn($column, $demoKeys))
                ->count();
        }

        return $count;
    }

    /**
     * Why demo data cannot be loaded now, or null when it can. The message
     * is shown on the System mode screen and checked by enableDemo() and
     * DatabaseSeeder.
     */
    public function demoBlockedReason(): ?string
    {
        // Already in Demo: re-running the idempotent demo seeders is allowed.
        if (SystemSetting::isDemo()) {
            return null;
        }

        // Never in Production, not even right after the switch: the kept
        // account, its password and the new set-up are real.
        if (SystemSetting::isProduction()) {
            return 'BROMS is in Production mode. Demo data is never loaded into a production system, so practice data cannot mix with real work.';
        }

        $real = $this->realWorkCount();

        if ($real > 0) {
            return 'BROMS already has '.number_format($real).' real '.Str::plural('record', $real)
                .' (PAPs, activities, tasks or documents). Demo data can only be loaded into an empty system, so practice data never mixes with real work.';
        }

        $setup = $this->realSetupCount();

        if ($setup > 0) {
            return 'BROMS already has '.number_format($setup).' '
                .($setup === 1 ? 'sector, division or fiscal year that is' : 'sectors, divisions or fiscal years that are')
                .' not part of the demo. Demo data can only be loaded into an empty system, so it never changes real set-up records.';
        }

        return null;
    }

    /**
     * Load the demo organization, accounts and sample work, then switch to
     * Demo mode (no setup wizard needed).
     *
     * Seeders run in one transaction so a failure leaves no half-loaded
     * demo; the mode settings are written only after it commits. $by is
     * recorded in the log (null from the console command). Refused whenever
     * demoBlockedReason() gives a reason: Production mode, or real work or
     * set-up records.
     *
     * @throws SystemModeException when real work data exists
     */
    public function enableDemo(?User $by = null): void
    {
        if (($reason = $this->demoBlockedReason()) !== null) {
            throw new SystemModeException($reason);
        }

        DB::transaction(function () {
            foreach ([...self::REFERENCE_SEEDERS, ...self::DEMO_SEEDERS] as $class) {
                $this->runSeeder($class);
            }
        });

        SystemSetting::set(SystemSetting::MODE, SystemSetting::MODE_DEMO);
        SystemSetting::set(SystemSetting::SETUP_COMPLETED_AT, now()->toIso8601String());
        SystemSetting::set(SystemSetting::MODE_CHANGED_AT, now()->toIso8601String());

        Log::notice('BROMS switched to Demo mode.', ['by' => $by?->id]);
    }

    /* ------------------------------------------------------------------
     | Production
     * ------------------------------------------------------------------ */

    /**
     * SQLite databases are copied to storage/backups automatically; any
     * other database (MySQL) must be backed up by IT first, and the person
     * switching has to confirm that they have a backup.
     */
    public function needsManualBackup(): bool
    {
        return DB::connection()->getDriverName() !== 'sqlite';
    }

    /**
     * Copy the SQLite database file to storage/backups. Null when there is
     * no file to copy (another driver, or an in-memory database). Returns
     * the backup file's full path.
     *
     * @throws SystemModeException when the file cannot be found or copied
     */
    public function backupDatabase(): ?string
    {
        $connection = DB::connection();

        if ($connection->getDriverName() !== 'sqlite') {
            return null;
        }

        $configured = (string) config('database.connections.'.$connection->getName().'.database');

        if ($configured === '' || $configured === ':memory:' || str_contains($configured, 'mode=memory')) {
            return null;
        }

        // Resolve a relative path the way Laravel's SQLiteConnector does
        // (as given, then from the project folder): under the web server
        // the working directory is public/.
        $path = realpath($configured) ?: realpath(base_path($configured));

        if ($path === false || ! is_file($path)) {
            throw new SystemModeException('The database file could not be found to back it up, so nothing was deleted. Ask IT to check DB_DATABASE in the server settings.');
        }

        $directory = storage_path('backups');
        File::ensureDirectoryExists($directory);

        $target = $directory.DIRECTORY_SEPARATOR.'bro360-before-production-'.now()->format('Ymd-His').'.sqlite';

        if (! @copy($path, $target)) {
            throw new SystemModeException('The database could not be backed up, so nothing was deleted. Check that the storage/backups folder can be written to.');
        }

        // Changes not yet written into the main file (write-ahead log).
        if (is_file($path.'-wal')) {
            @copy($path.'-wal', $target.'-wal');
        }

        return $target;
    }

    /**
     * Every table that "Switch to Production" empties: all tables except
     * KEEP_TABLES, users and role_user.
     *
     * @return list<string>
     */
    public function tablesToWipe(): array
    {
        // Read from the live schema (not a fixed list) so tables added by
        // later migrations are emptied too; sqlite_* are SQLite's own tables.
        $schema = Schema::getCurrentSchemaName();
        $tables = array_unique(Schema::getTableListing($schema, false));

        return array_values(array_filter(
            $tables,
            fn (string $table): bool => ! in_array($table, [...self::KEEP_TABLES, 'users', 'role_user'], true)
                && ! str_starts_with($table, 'sqlite_'),
        ));
    }

    /**
     * Empty the system for real use, keeping only $keep's account.
     *
     * Order: require/make a backup; null the kept account's org links;
     * empty every table from tablesToWipe(); trim role_user and the kept
     * tables that reference users (Drive connection/settings, reset tokens,
     * sessions) to $keep; delete the other users; then delete uploaded
     * files and set Production mode with setup not completed so the setup
     * wizard runs next. Uploads are deleted only after the database work
     * succeeds.
     *
     * @return array{backup: string|null, tables: int, users_removed: int, files_failed: int}
     *
     * @throws SystemModeException when no backup is confirmed or made, or the wipe fails
     */
    public function switchToProduction(User $keep, bool $backupConfirmed = false): array
    {
        if ($this->needsManualBackup() && ! $backupConfirmed) {
            throw new SystemModeException('Make a backup of the database first, then confirm that you have one. Nothing was deleted.');
        }

        $backup = $this->backupDatabase();
        $tables = $this->tablesToWipe();
        $driver = DB::connection()->getDriverName();
        $usersRemoved = 0;

        // The database work, wrapped below in the driver-appropriate
        // transaction / foreign-key handling.
        $wipe = function () use ($tables, $keep, $driver, &$usersRemoved): void {
            // Clear the kept user's links first so emptying offices,
            // divisions, sections and positions leaves no dangling keys.
            $this->detachKeptUser($keep);

            foreach ($tables as $table) {
                // TRUNCATE also resets the id counters (on SQLite the query
                // builder deletes the rows and the sqlite_sequence entry).
                if (in_array($driver, ['mysql', 'mariadb', 'sqlite'], true)) {
                    DB::table($table)->truncate();
                } else {
                    DB::table($table)->delete();
                }
            }

            // role_user and the kept tables that point at users: keep only
            // $keep's rows (or unlink them) so nothing references a deleted
            // account.
            if (Schema::hasTable('role_user')) {
                DB::table('role_user')->where('user_id', '!=', $keep->id)->delete();
            }

            if (Schema::hasTable('google_drive_connections')) {
                DB::table('google_drive_connections')->where('user_id', '!=', $keep->id)->delete();
            }

            if (Schema::hasTable('google_drive_settings')) {
                DB::table('google_drive_settings')
                    ->whereNotNull('connected_by')
                    ->where('connected_by', '!=', $keep->id)
                    ->update(['connected_by' => null]);
            }

            if (Schema::hasTable('password_reset_tokens')) {
                DB::table('password_reset_tokens')->where('email', '!=', $keep->email)->delete();
            }

            if (Schema::hasTable('sessions')) {
                DB::table('sessions')
                    ->whereNotNull('user_id')
                    ->where('user_id', '!=', $keep->id)
                    ->delete();
            }

            $usersRemoved = DB::table('users')->where('id', '!=', $keep->id)->delete();
        };

        try {
            if ($driver === 'sqlite') {
                // PRAGMA foreign_keys cannot change inside a transaction;
                // deferring the checks to the commit can, and the explicit
                // check below proves nothing points at a removed row.
                DB::transaction(function () use ($wipe) {
                    DB::statement('PRAGMA defer_foreign_keys = ON');
                    $wipe();

                    $broken = collect(DB::select('PRAGMA foreign_key_check'))->pluck('table')->unique()->implode(', ');

                    if ($broken !== '') {
                        throw new SystemModeException('Some records still point at removed data ('.$broken.'). Nothing was deleted.');
                    }
                });
            } elseif (in_array($driver, ['mysql', 'mariadb'], true)) {
                // TRUNCATE commits on its own in MySQL, so this cannot be one
                // transaction: that is why a backup is required first.
                Schema::withoutForeignKeyConstraints($wipe);
            } else {
                DB::transaction(fn () => Schema::withoutForeignKeyConstraints($wipe));
            }
        } catch (SystemModeException $e) {
            // Already worded for the screen; pass it through unchanged.
            throw $e;
        } catch (Throwable $e) {
            Log::error('Switch to Production failed.', ['error' => $e->getMessage()]);

            throw new SystemModeException('The switch to Production did not finish: '.Str::limit($e->getMessage(), 200).($backup ? ' A backup was saved in storage/backups.' : ''), previous: $e);
        }

        $filesFailed = $this->deleteUploads();

        SystemSetting::set(SystemSetting::MODE, SystemSetting::MODE_PRODUCTION);
        SystemSetting::set(SystemSetting::SETUP_COMPLETED_AT, null);
        SystemSetting::set(SystemSetting::MODE_CHANGED_AT, now()->toIso8601String());

        // The kept account's cached role and permission names predate the wipe.
        $keep->flushAccessCache();

        Log::notice('BROMS switched to Production mode.', [
            'kept_user' => $keep->id,
            'backup' => $backup,
            'tables_emptied' => count($tables),
            'users_removed' => $usersRemoved,
        ]);

        return [
            'backup' => $backup,
            'tables' => count($tables),
            'users_removed' => $usersRemoved,
            'files_failed' => $filesFailed,
        ];
    }

    /**
     * The account is a demo account that still has the shared demo
     * password (everyone who trained with BROMS knows it). Used to warn the
     * person who kept a demo account through the switch to Production to
     * change its password.
     */
    public function usesSharedDemoPassword(User $user): bool
    {
        $demoPassword = config('bro360.demo_password');

        return is_string($demoPassword) && $demoPassword !== ''
            && in_array($user->email, DemoUserSeeder::emails(), true)
            && Hash::check($demoPassword, (string) $user->getAuthPassword());
    }

    /* ------------------------------------------------------------------
     | Internals
     * ------------------------------------------------------------------ */

    /**
     * Run one seeder from the web request or console, outside `db:seed`.
     *
     * @param  class-string<Seeder>  $class
     */
    private function runSeeder(string $class): void
    {
        /** @var Seeder $seeder */
        $seeder = app()->make($class);
        $seeder->setContainer(app());
        $seeder->__invoke();
    }

    /**
     * Null the kept account's sector, division, section and position, since
     * those tables are emptied too. Only columns that exist are touched.
     */
    private function detachKeptUser(User $keep): void
    {
        $columns = array_values(array_intersect(self::KEPT_USER_LINKS, Schema::getColumnListing('users')));

        if ($columns !== []) {
            DB::table('users')->where('id', $keep->id)->update(array_fill_keys($columns, null));
        }
    }

    /**
     * Delete the upload folders and return how many threw an error. A folder
     * that throws is logged and skipped rather than undoing the switch,
     * because the database has already been emptied. With 'throw' => false
     * on these disks (config/filesystems.php), a deletion that fails without
     * an exception (deleteDirectory() returns false) is not counted.
     */
    private function deleteUploads(): int
    {
        $failed = 0;

        foreach (self::UPLOAD_DIRECTORIES as $disk => $directories) {
            foreach ($directories as $directory) {
                try {
                    $storage = Storage::disk($disk);

                    if ($storage->directoryExists($directory)) {
                        $storage->deleteDirectory($directory);
                    }
                } catch (Throwable $e) {
                    $failed++;
                    Log::warning('Could not delete an upload folder while switching to Production.', [
                        'disk' => $disk,
                        'directory' => $directory,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        return $failed;
    }
}
