<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\LinkCrawler;
use Database\Seeders\DemoUserSeeder;
use Illuminate\Console\Command;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Throwable;

/**
 * Crawls BROMS as each demo user and fails on any broken or dead clickable.
 *
 * Everything runs inside one database transaction that is rolled back, so
 * pages that write on GET (access logs, notifications marked read) leave no
 * trace. Sessions use the array driver. See App\Support\LinkCrawler for the
 * checks and failure categories.
 *
 * Developer / QA tool only (not scheduled): run `php artisan bro360:check-links`
 * against a database that has the demo accounts seeded (by default it signs
 * in as each of DemoUserSeeder::emails()). Exit code is FAILURE when any
 * user has a failure or any script has a syntax error.
 */
class CheckLinks extends Command
{
    protected $signature = 'bro360:check-links
        {--user=* : Demo user emails to crawl as (default: all seven demo users)}
        {--js : Also run node --check on every inline script and public/js/*.js}
        {--json= : Write the full results to this JSON file}
        {--max-pages=400 : Page requests per user}';

    protected $description = 'Crawl every page as each demo user and check links, forms, anchors and clickables';

    /**
     * Crawl as each requested user, optionally syntax-check the collected
     * scripts, print the report and optionally write it as JSON.
     *
     * @return int SUCCESS when nothing failed, FAILURE otherwise
     */
    public function handle(): int
    {
        // Array sessions: the crawl's sign-ins live in memory only and leave
        // no session rows or files behind.
        config(['session.driver' => 'array']);

        $emails = $this->option('user') ?: DemoUserSeeder::emails();
        $crawler = new LinkCrawler(app(HttpKernel::class), max(1, (int) $this->option('max-pages')));
        $connection = config('database.default');
        $this->line('Database: '.$connection.'/'.config("database.connections.$connection.database"));

        $results = [];
        $scripts = [];

        DB::beginTransaction();
        try {
            foreach ($emails as $email) {
                $user = User::where('email', $email)->first();
                if (! $user) {
                    $results[$email] = ['user' => $email, 'missing' => true, 'pages' => 0, 'fetches' => 0, 'links' => 0, 'forms' => 0, 'unvisited' => 0,
                        'failures' => [['category' => 'user-missing', 'page' => '-', 'detail' => "No user $email", 'count' => 1]]];

                    continue;
                }
                $this->output->write("Crawling as $email … ");
                $started = microtime(true);
                $result = $crawler->crawl($user);
                $this->line(sprintf('%d pages in %.1fs', $result['pages'], microtime(true) - $started));
                $result['role'] = $user->roles()->pluck('name')->implode(', ');
                // Collect each distinct inline script once (keyed by its md5
                // content hash) across all pages and users, for the --js
                // syntax check.
                foreach ($result['scripts'] as $hash => $script) {
                    $scripts[$hash] ??= $script;
                }
                unset($result['scripts']);
                $results[$email] = $result;
            }
        } finally {
            // Always undo whatever the crawled GET pages wrote.
            DB::rollBack();
        }

        $jsErrors = $this->option('js') ? $this->checkScripts($scripts) : [];

        $this->report($results, $jsErrors);

        if ($path = $this->option('json')) {
            File::put($path, json_encode(['users' => $results, 'js' => $jsErrors], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            $this->line("Results written to $path");
        }

        $failed = $jsErrors !== [] || collect($results)->contains(fn ($r) => $r['failures'] !== []);

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Print the per-user summary table (one column per failure category),
     * then each distinct failure once, then the script syntax errors.
     *
     * @param  array<string, array<string, mixed>>  $results  LinkCrawler::crawl() results keyed by email, plus 'role'
     * @param  list<array{source: string, error: string}>  $jsErrors
     */
    private function report(array $results, array $jsErrors): void
    {
        $categories = collect($results)->flatMap(fn ($r) => array_column($r['failures'], 'category'))->unique()->sort()->values()->all();

        $this->newLine();
        $this->table(
            array_merge(['User', 'Role', 'Pages', 'Links', 'Forms', 'Unvisited'], $categories, ['Total']),
            collect($results)->map(function ($r) use ($categories) {
                $counts = array_count_values(array_column($r['failures'], 'category'));

                return array_merge(
                    [$r['user'], $r['role'] ?? '—', $r['pages'], $r['links'], $r['forms'], $r['unvisited']],
                    array_map(fn ($c) => $counts[$c] ?? 0, $categories),
                    [count($r['failures'])],
                );
            })->values()->all(),
        );

        // The same failure usually shows for several users: list it once.
        $grouped = [];
        foreach ($results as $email => $r) {
            foreach ($r['failures'] as $f) {
                $key = $f['category'].'|'.$f['detail'];
                $grouped[$key] ??= $f + ['users' => [], 'occurrences' => 0];
                $grouped[$key]['users'][] = strtok($email, '@');
                $grouped[$key]['occurrences'] += $f['count'];
            }
        }
        ksort($grouped);

        if ($grouped) {
            $this->newLine();
            $this->error(count($grouped).' distinct failure(s):');
            foreach ($grouped as $f) {
                $this->line(sprintf('  [%s] %s', $f['category'], $f['detail']));
                $this->line(sprintf('      on %s (%dx) as %s', $f['page'], $f['occurrences'], implode(', ', $f['users'])));
            }
        }

        if ($this->option('js')) {
            $this->newLine();
            if ($jsErrors) {
                $this->error(count($jsErrors).' script(s) with syntax errors:');
                foreach ($jsErrors as $e) {
                    $this->line("  {$e['source']}");
                    $this->line('      '.str_replace("\n", "\n      ", trim($e['error'])));
                }
            } else {
                $this->info('Scripts: no syntax errors.');
            }
        }

        if (! $grouped && ! $jsErrors) {
            $this->info('No failures.');
        }
    }

    /**
     * node --check every distinct inline script and public/js/*.js.
     * Inline scripts are written to a temporary folder under
     * storage/framework/testing (removed afterwards); module scripts get
     * .mjs so node parses them as ES modules. Needs `node` on PATH.
     *
     * @param  array<string, array{type: 'module'|'script', body: string, page: string}>  $inline  keyed by content hash
     * @return list<array{source: string, error: string}>
     */
    private function checkScripts(array $inline): array
    {
        $dir = storage_path('framework/testing/check-links-js');
        File::ensureDirectoryExists($dir);
        File::cleanDirectory($dir);

        $files = [];
        foreach ($inline as $hash => $script) {
            $file = $dir.DIRECTORY_SEPARATOR.$hash.($script['type'] === 'module' ? '.mjs' : '.js');
            File::put($file, $script['body']);
            $files[$file] = 'inline script on '.$script['page'];
        }
        foreach (glob(public_path('js/*.js')) ?: [] as $file) {
            $files[$file] = 'public/js/'.basename($file);
        }

        $errors = [];
        try {
            foreach ($files as $file => $source) {
                $result = Process::run(['node', '--check', $file]);
                if (! $result->successful()) {
                    $errors[] = ['source' => $source, 'error' => str_replace($file, basename($file), $result->errorOutput() ?: $result->output())];
                }
            }
        } catch (Throwable $e) {
            $errors[] = ['source' => 'node', 'error' => 'node --check could not run: '.$e->getMessage()];
        } finally {
            File::deleteDirectory($dir);
        }

        $this->line(sprintf('Checked %d inline script(s) and %d public/js file(s) with node --check.', count($inline), count($files) - count($inline)));

        return $errors;
    }
}
