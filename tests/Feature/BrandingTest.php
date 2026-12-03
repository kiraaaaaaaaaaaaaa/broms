<?php

namespace Tests\Feature;

use App\Models\GoogleDriveSetting;
use App\Models\SystemSetting;
use App\Notifications\TaskAssigned;
use App\Services\GoogleDriveService;
use Database\Seeders\DemoUserSeeder;
use Google\Client;
use Google\Service\Drive;
use Google\Service\Drive\DriveFile;
use Google\Service\Drive\FileList;
use Google\Service\Drive\Resource\Files;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Mockery;

/**
 * The system's name: BROMS (short) / BRO Monitoring System (full), formerly
 * BRO360. Covers the brand settings (config bro360.brand), the browser tab
 * title, the sidebar, the sign-in page, the installed-app manifest, the
 * task e-mail, the demo-account email migration
 * (2026_11_24_000100_rename_demo_account_emails, also followed by "Load
 * demo data") and the Google Drive root folder lookup (new "BROMS", legacy
 * "BRO360", or the stored root_folder_id first).
 *
 * Fixtures: ReportTestCase. The migration tests insert their own users.
 */
class BrandingTest extends ReportTestCase
{
    private const MIGRATION = 'migrations/2026_11_24_000100_rename_demo_account_emails.php';

    public function test_brand_settings_hold_the_new_name(): void
    {
        $this->assertSame('BRO Monitoring System', config('bro360.brand.name'));
        $this->assertSame('BROMS', config('bro360.brand.short'));
        $this->assertSame('Bangsamoro Revenue Office', config('bro360.brand.office'));
    }

    public function test_page_title_ends_with_the_short_name(): void
    {
        $html = $this->actingAs($this->staff)->get(route('notifications.index'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<title>[^<]+ \| BROMS<\/title>/', $html);
        $this->assertStringNotContainsString('BRO360', $html);
    }

    public function test_sidebar_shows_the_short_and_the_full_name(): void
    {
        $html = $this->actingAs($this->staff)->get(route('notifications.index'))->assertOk()->getContent();

        $this->assertSame(1, preg_match('/<aside class="sidebar".*?<\/aside>/s', $html, $m));
        $sidebar = $m[0];

        // Plain text, not a squeezed SVG, so the full name stays readable.
        $this->assertStringContainsString('<span class="brand-wordmark__main">BROMS</span>', $sidebar);
        $this->assertStringContainsString('<span class="brand-wordmark__sub">BRO Monitoring System</span>', $sidebar);
        $this->assertStringNotContainsString('<svg', $sidebar);
        $this->assertStringContainsString('<strong>BROMS</strong> BRO Monitoring System', $sidebar);
    }

    public function test_sign_in_page_introduces_the_system_by_its_full_name(): void
    {
        $this->get(route('login'))
            ->assertOk()
            ->assertSee('<title>Sign in | BROMS</title>', false)
            ->assertSee('<span class="brand-lockup__name">BROMS</span>', false)
            ->assertSee('<span class="brand-lockup__org">BRO Monitoring System</span>', false)
            ->assertSee('<span class="brand-lockup__org">Bangsamoro Revenue Office</span>', false)
            ->assertSee('Use your BROMS account', false)
            ->assertDontSee('BRO360');
    }

    public function test_sign_in_page_lists_the_broms_demo_accounts_in_demo_mode(): void
    {
        SystemSetting::set(SystemSetting::MODE, SystemSetting::MODE_DEMO);
        $this->seed(DemoUserSeeder::class);

        $html = $this->get(route('login'))->assertOk()->getContent();

        foreach (DemoUserSeeder::emails() as $email) {
            $this->assertStringEndsWith('@broms.test', $email);
            $this->assertStringContainsString('data-demo-email="'.$email.'"', $html);
        }

        $this->assertStringContainsString('BROMS is in Demo mode', $html);
        $this->assertStringNotContainsString('bro360.test', $html);
    }

    public function test_installed_app_manifest_uses_the_new_name(): void
    {
        $manifest = json_decode(File::get(public_path('manifest.webmanifest')), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('BROMS – BRO Monitoring System', $manifest['name']);
        $this->assertSame('BROMS', $manifest['short_name']);
    }

    public function test_task_assigned_mail_uses_the_new_name(): void
    {
        $mail = (new TaskAssigned($this->overdueTask, 'Norhaya Ibrahim'))->toMail($this->staff);

        $this->assertSame('New Task Assigned - BROMS', $mail->subject);
        $this->assertContains('Please log in to BROMS to review your assigned task.', $mail->outroLines);
        $this->assertSame('Regards, BRO Monitoring System', $mail->salutation);
    }

    public function test_migration_moves_demo_accounts_to_the_new_domain_and_back(): void
    {
        $admin = $this->makeUser('System Administrator', $this->ids['odg'], $this->ids['ld'], null, 'BRO360 Administrator');
        $admin->forceFill(['email' => 'admin@bro360.test'])->save();
        $staff = $this->makeUser('Staff', $this->ids['ros'], $this->ids['rod'], null, 'Jamal Demo');
        $staff->forceFill(['email' => 'staff@bro360.test'])->save();
        $real = $this->makeUser('Staff', $this->ids['ros'], $this->ids['rod'], null, 'Real Person');
        $real->forceFill(['email' => 'real.person@bro360.test'])->save();

        $migration = require database_path(self::MIGRATION);
        $migration->up();

        $this->assertDatabaseHas('users', ['id' => $admin->id, 'email' => 'admin@broms.test', 'name' => 'BROMS Administrator']);
        $this->assertDatabaseHas('users', ['id' => $staff->id, 'email' => 'staff@broms.test', 'name' => 'Jamal Demo']);
        // Only the seven demo accounts are renamed.
        $this->assertDatabaseHas('users', ['id' => $real->id, 'email' => 'real.person@bro360.test']);

        // Running it again changes nothing.
        $migration->up();
        $this->assertSame(1, DB::table('users')->where('email', 'admin@broms.test')->count());

        $migration->down();

        $this->assertDatabaseHas('users', ['id' => $admin->id, 'email' => 'admin@bro360.test', 'name' => 'BRO360 Administrator']);
        $this->assertDatabaseHas('users', ['id' => $staff->id, 'email' => 'staff@bro360.test']);
    }

    public function test_migration_skips_an_account_whose_new_email_is_taken(): void
    {
        $old = $this->makeUser('Staff', $this->ids['ros'], $this->ids['rod'], null, 'Old Demo');
        $old->forceFill(['email' => 'staff@bro360.test'])->save();
        $new = $this->makeUser('Staff', $this->ids['ros'], $this->ids['rod'], null, 'New Demo');
        $new->forceFill(['email' => 'staff@broms.test'])->save();
        $renamedAdmin = $this->makeUser('System Administrator', $this->ids['odg'], $this->ids['ld'], null, 'Office IT');
        $renamedAdmin->forceFill(['email' => 'admin@bro360.test'])->save();

        (require database_path(self::MIGRATION))->up();

        $this->assertDatabaseHas('users', ['id' => $old->id, 'email' => 'staff@bro360.test']);
        $this->assertDatabaseHas('users', ['id' => $new->id, 'email' => 'staff@broms.test']);
        // A changed administrator name is kept.
        $this->assertDatabaseHas('users', ['id' => $renamedAdmin->id, 'email' => 'admin@broms.test', 'name' => 'Office IT']);
    }

    public function test_load_demo_data_after_the_migration_does_not_add_a_second_set_of_demo_users(): void
    {
        // An existing demo database from before the rename.
        $ids = [];
        foreach (DemoUserSeeder::USERS as $i => $demo) {
            $user = $this->makeUser('Staff', $this->ids['ros'], $this->ids['rod'], null, $demo['name']);
            $user->forceFill([
                'email' => str_replace('@broms.test', '@bro360.test', $demo['email']),
                'employee_no' => $demo['employee_no'],
            ])->save();
            $ids[$demo['email']] = $user->id;
        }

        (require database_path(self::MIGRATION))->up();
        $this->seed(DemoUserSeeder::class);

        $this->assertSame(7, DB::table('users')->where('email', 'like', '%@broms.test')->count());
        $this->assertSame(0, DB::table('users')->where('email', 'like', '%@bro360.test')->count());
        foreach ($ids as $email => $id) {
            $this->assertSame($id, DB::table('users')->where('email', $email)->value('id'), $email);
        }
    }

    public function test_migration_logs_a_notice_for_a_demo_account_kept_in_production(): void
    {
        SystemSetting::set(SystemSetting::MODE, SystemSetting::MODE_PRODUCTION);
        $admin = $this->makeUser('System Administrator', $this->ids['odg'], $this->ids['ld'], null, 'Office IT');
        $admin->forceFill(['email' => 'admin@bro360.test'])->save();
        Log::spy();

        (require database_path(self::MIGRATION))->up();

        $this->assertDatabaseHas('users', ['id' => $admin->id, 'email' => 'admin@broms.test']);
        Log::shouldHaveReceived('notice')->once()->with(Mockery::on(fn ($message) => str_contains($message, 'admin@broms.test')));
    }

    public function test_drive_uses_the_stored_root_folder_without_searching(): void
    {
        $setting = $this->driveSetting('stored-id');
        $requests = [];
        $service = $this->serviceWithHttp([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'id' => 'stored-id',
                'name' => 'BROMS',
                'mimeType' => 'application/vnd.google-apps.folder',
                'trashed' => false,
            ])),
        ], $requests);

        $this->assertSame('stored-id', $service->ensureRootFolder($setting));

        // One request only: the "get" of the stored folder (no search, no create).
        $this->assertCount(1, $requests);
        $this->assertSame('GET', $requests[0]['request']->getMethod());
        $this->assertStringEndsWith('/files/stored-id', $requests[0]['request']->getUri()->getPath());
        $this->assertSame('stored-id', $setting->fresh()->root_folder_id);
    }

    public function test_drive_saves_the_root_folder_it_finds(): void
    {
        $setting = $this->driveSetting(null);
        $requests = [];
        $service = $this->serviceWithHttp([
            new Response(200, ['Content-Type' => 'application/json'], json_encode(['files' => [['id' => 'found-id']]])),
        ], $requests);

        $this->assertSame('found-id', $service->ensureRootFolder($setting));

        $this->assertCount(1, $requests);
        $this->assertStringContainsString("name = 'BROMS'", urldecode($requests[0]['request']->getUri()->getQuery()));
        $this->assertSame('found-id', $setting->fresh()->root_folder_id);
    }

    public function test_drive_root_folder_is_looked_up_as_broms_first(): void
    {
        $files = $this->driveFiles();
        $files->shouldReceive('listFiles')->once()->with($this->folderQuery('BROMS'))->andReturn($this->folderList('broms-id'));
        $files->shouldNotReceive('create');

        $this->assertSame('broms-id', app(GoogleDriveService::class)->findOrCreateRootFolder($this->drive($files)));
    }

    public function test_drive_root_folder_falls_back_to_the_legacy_bro360_folder(): void
    {
        $files = $this->driveFiles();
        $files->shouldReceive('listFiles')->once()->with($this->folderQuery('BROMS'))->andReturn($this->folderList());
        $files->shouldReceive('listFiles')->once()->with($this->folderQuery('BRO360'))->andReturn($this->folderList('legacy-id'));
        $files->shouldNotReceive('create');

        $this->assertSame('legacy-id', app(GoogleDriveService::class)->findOrCreateRootFolder($this->drive($files)));
    }

    public function test_drive_root_folder_is_created_as_broms_when_none_exists(): void
    {
        $files = $this->driveFiles();
        $files->shouldReceive('listFiles')->twice()->andReturn($this->folderList());
        $files->shouldReceive('create')
            ->once()
            ->with(Mockery::on(fn (DriveFile $file) => $file->getName() === 'BROMS'), Mockery::any())
            ->andReturn(new DriveFile(['id' => 'new-id']));

        $this->assertSame('new-id', app(GoogleDriveService::class)->findOrCreateRootFolder($this->drive($files)));
    }

    /** The central Drive settings row with this stored root folder id. */
    private function driveSetting(?string $rootFolderId): GoogleDriveSetting
    {
        return GoogleDriveSetting::create([
            'google_email' => 'drive@example.test',
            'access_token' => json_encode(['access_token' => 'test-token', 'expires_in' => 3600, 'created' => time()]),
            'root_folder_id' => $rootFolderId,
            'connected_at' => now(),
        ]);
    }

    /**
     * GoogleDriveService whose Google client answers from these canned HTTP
     * responses (no network); every request sent is recorded in $requests.
     *
     * @param  list<Response>  $responses
     */
    private function serviceWithHttp(array $responses, array &$requests): GoogleDriveService
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($requests));

        $client = new Client;
        $client->setAccessToken(['access_token' => 'test-token', 'expires_in' => 3600, 'created' => time()]);
        $client->setHttpClient(new GuzzleClient(['handler' => $stack]));

        $service = Mockery::mock(GoogleDriveService::class)->makePartial();
        $service->shouldReceive('getClient')->andReturn($client);

        return $service;
    }

    /** A mocked Drive "files" resource. */
    private function driveFiles(): Files&Mockery\MockInterface
    {
        return Mockery::mock(Files::class);
    }

    /** A Drive service (no network) whose files resource is the mock. */
    private function drive(Files $files): Drive
    {
        $drive = new Drive(new Client);
        $drive->files = $files;

        return $drive;
    }

    /** Matches the listFiles() options that search for a folder by name. */
    private function folderQuery(string $name): Mockery\Matcher\Closure
    {
        return Mockery::on(fn (array $options) => str_starts_with($options['q'] ?? '', "name = '{$name}' and"));
    }

    /** A Drive search result with one folder of this id, or none. */
    private function folderList(?string $id = null): FileList
    {
        $list = new FileList;
        $list->setFiles($id === null ? [] : [new DriveFile(['id' => $id])]);

        return $list;
    }
}
