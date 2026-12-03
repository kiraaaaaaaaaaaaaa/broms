<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\GoogleDriveSetting;
use App\Models\PersonalTodo;
use App\Services\ReportService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Step 5 module pass for documents, notifications, reports, calendar,
 * search, profile, My Work notes and Google Drive: shared pagination
 * (<x-pagination>, rows per page 5/10/50), column sets per logbook,
 * <x-filter-bar>, escaped document search, confirmation dialogs
 * (data-confirm), client paging on screen only, searchable dropdowns,
 * self-hosted FullCalendar and one <h1> per page. Fixtures: ReportTestCase.
 */
class ModuleListsRestTest extends ReportTestCase
{
    /** Document category id of "Letter", created in setUp. */
    private int $categoryId;

    /**
     * Adds a Letter document category on top of the ReportTestCase fixtures.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->categoryId = DB::table('document_categories')->insertGetId(['name' => 'Letter', 'is_active' => true]);
    }

    /**
     * Registers an incoming letter as the admin through documents.store and
     * returns the newest document; $overrides replace form fields (for
     * example the classification or a scanned_copy upload).
     */
    private function register(array $overrides = []): Document
    {
        $this->actingAs($this->admin)
            ->post(route('documents.store'), array_merge([
                'form' => 'register',
                'classification' => 'Incoming',
                'category_id' => $this->categoryId,
                'subject' => 'Request for certified list of delinquent RPT accounts',
                'sender' => 'City Treasurer, Cotabato City',
                'recipient' => 'Municipal Assessors, Lanao del Sur',
            ], $overrides))
            ->assertRedirect();

        return Document::latest('id')->firstOrFail();
    }

    /**
     * Inserts $count unread task_assigned notifications for the staff user,
     * one minute apart (newest first).
     */
    private function notify(int $count): void
    {
        foreach (range(1, $count) as $i) {
            DB::table('notifications')->insert([
                'id' => (string) Str::uuid(),
                'type' => 'App\\Notifications\\TaskAssignedNotification',
                'notifiable_type' => $this->staff->getMorphClass(),
                'notifiable_id' => $this->staff->id,
                'data' => json_encode(['type' => 'task_assigned', 'task_id' => $i, 'task_title' => 'Task '.$i, 'message' => 'Assigned.']),
                'read_at' => null,
                'created_at' => now()->subMinutes($i),
                'updated_at' => now()->subMinutes($i),
            ]);
        }
    }

    /* ---------------- Documents ---------------- */

    public function test_document_logbook_uses_rows_per_page_and_keeps_the_logbook(): void
    {
        foreach (range(1, 12) as $i) {
            $this->register(['subject' => 'Paged letter '.$i]);
        }

        $html = $this->actingAs($this->admin)
            ->get(route('documents.index', ['classification' => 'Incoming', 'per_page' => 5]))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Showing 1–5 of 12 entries', $html);
        $this->assertStringContainsString('<option value="5" selected>5</option>', $html);
        $this->assertStringContainsString('<nav class="pager" aria-label="Pagination">', $html);
        $this->assertStringNotContainsString('doc-pagination', $html);

        preg_match('/<form method="GET" action="[^"]*" class="table-pagination__size" data-per-page-form>(.*?)<\/form>/s', $html, $m);
        $this->assertNotEmpty($m, 'rows-per-page form');
        $this->assertStringContainsString('<input type="hidden" name="classification" value="Incoming">', $m[1]);

        // Anything not offered falls back to 10.
        $this->actingAs($this->admin)
            ->get(route('documents.index', ['classification' => 'Incoming', 'per_page' => 1000]))
            ->assertOk()
            ->assertSee('Showing 1–10 of 12 entries');

        // The filter bar keeps the logbook and the page size; Reset keeps them too.
        $filtered = $this->actingAs($this->admin)
            ->get(route('documents.index', ['classification' => 'Incoming', 'per_page' => 5, 'search' => 'Paged']))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('class="filter-bar x-filter-bar" role="search" aria-label="Filter the logbook"', $filtered);
        $this->assertStringContainsString('<input type="hidden" name="classification" value="Incoming">', $filtered);
        $this->assertStringContainsString('<input type="hidden" name="per_page" value="5">', $filtered);
        $this->assertStringContainsString('href="'.e(route('documents.index').'?classification=Incoming&per_page=5').'" class="btn btn--ghost"', $filtered);
    }

    public function test_each_logbook_has_its_own_column_set(): void
    {
        $this->register(['classification' => 'Incoming', 'subject' => 'Incoming letter']);
        $this->register(['classification' => 'Outgoing', 'subject' => 'Outgoing letter']);
        $this->register(['classification' => 'Digital', 'subject' => 'Digital file']);

        $expect = [
            'Incoming' => ['documents-incoming', 'From'],
            'Outgoing' => ['documents-outgoing', 'To'],
            'Digital' => ['documents-digital', null],
        ];

        foreach ($expect as $classification => [$tableId, $party]) {
            $html = $this->actingAs($this->admin)
                ->get(route('documents.index', ['classification' => $classification]))
                ->assertOk()
                ->getContent();

            $this->assertStringContainsString('<table class="table doc-logbook" data-table-id="'.$tableId.'" data-col-toggle>', $html, $classification);
            $this->assertStringContainsString('data-col-toggle-for="'.$tableId.'"', $html, $classification);
            $this->assertStringContainsString('<th scope="col" data-col="control_no" data-col-required>Control no.</th>', $html);
            $this->assertStringContainsString('<th scope="col" data-col="subject" data-col-required>Subject</th>', $html);
            $this->assertStringContainsString('data-col="category" data-col-priority="low"', $html);

            if ($party) {
                $this->assertStringContainsString('<th scope="col" data-col="party">'.$party.'</th>', $html, $classification);
            } else {
                $this->assertStringNotContainsString('data-col="party"', $html, $classification);
            }
        }
    }

    public function test_document_search_matches_wildcards_literally(): void
    {
        $this->register(['subject' => 'Rate 50% notice']);
        $this->register(['subject' => 'Rate 500 notice']);
        $this->register(['subject' => 'Code a_b memo']);
        $this->register(['subject' => 'Code axb memo']);

        $this->actingAs($this->admin)->get(route('documents.index', ['search' => '50%']))
            ->assertOk()->assertSee('Rate 50% notice')->assertDontSee('Rate 500 notice');

        $this->actingAs($this->admin)->get(route('documents.index', ['search' => 'a_b']))
            ->assertOk()->assertSee('Code a_b memo')->assertDontSee('Code axb memo');

        $this->actingAs($this->admin)->get(route('documents.index', ['search' => 'zzz-nothing']))
            ->assertOk()->assertSee('No incoming entries match these filters');
    }

    public function test_document_page_confirms_routing_actions_and_pages_versions(): void
    {
        Storage::fake('local');

        $document = $this->register([
            'scanned_copy' => UploadedFile::fake()->create('letter.pdf', 120, 'application/pdf'),
        ]);

        $html = $this->actingAs($this->admin)->get(route('documents.show', $document))->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, '<h1'));
        $this->assertStringContainsString('<table class="table" data-client-page="10" data-client-page-label="versions">', $html);

        // Every routing form except "Mark acted" (filled in first) asks
        // first, and so do Delete and Unlink.
        preg_match_all('/<form method="POST" action="([^"]+)"([^>]*)>/', $html, $forms, PREG_SET_ORDER);
        $checked = 0;
        foreach ($forms as [, $action, $attrs]) {
            $isDelete = $action === route('documents.destroy', $document) && str_contains($attrs, 'x-confirm');
            if (preg_match('#/routing/(receive|route|release|file|return)$#', $action) || preg_match('#/links/\d+$#', $action) || $isDelete) {
                $this->assertStringContainsString('data-confirm', $attrs, $action);
                $checked++;
            }
        }
        // At least Route and Delete are on the page for the registering administrator.
        $this->assertStringContainsString('action="'.route('documents.routing.route', $document).'"', $html);
        $this->assertGreaterThanOrEqual(2, $checked);

        // The route-to list is searchable.
        $this->assertMatchesRegularExpression('/<select id="rt-target" name="target" required data-searchable/', $html);
    }

    /* ---------------- Notifications ---------------- */

    public function test_notifications_use_the_shared_pager(): void
    {
        $this->notify(12);

        $html = $this->actingAs($this->staff)
            ->get(route('notifications.index', ['per_page' => 5]))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Showing 1–5 of 12 notifications', $html);
        $this->assertStringContainsString('<nav class="pager" aria-label="Pagination">', $html);
        $this->assertStringNotContainsString('ntf-pagination', $html);
        // All / Unread keep the page size.
        $this->assertStringContainsString('href="'.e(route('notifications.index', ['filter' => 'unread', 'per_page' => 5])).'"', $html);

        // Without per_page the default of 10 applies.
        $this->actingAs($this->staff)
            ->get(route('notifications.index', ['filter' => 'unread']))
            ->assertOk()
            ->assertSee('Showing 1–10 of 12 notifications');
    }

    /* ---------------- Reports ---------------- */

    public function test_report_tables_have_column_toggle_and_client_paging_on_screen_only(): void
    {
        $tables = [
            'pap-accomplishment' => ['report-pap-accomplishment'],
            'task-completion' => ['report-task-completion'],
            'overdue-tasks' => ['report-overdue-tasks'],
            'activity-monitoring' => ['report-activity-monitoring'],
            'budget-utilization' => ['report-budget-utilization', 'report-budget-by-fund'],
        ];
        // Every report type is covered by the list above.
        $this->assertSame(array_keys(ReportService::TYPES), array_keys(array_intersect_key(ReportService::TYPES, $tables)));

        foreach ($tables as $type => $ids) {
            $screen = $this->actingAs($this->admin)->get(route('reports.generate', $type))->assertOk()->getContent();
            $this->assertSame(1, substr_count($screen, '<h1'), $type);

            foreach ($ids as $id) {
                $this->assertMatchesRegularExpression('/data-table-id="'.$id.'" data-col-toggle data-client-page="10"/', $screen, $type);
                $this->assertStringContainsString('data-col-toggle-for="'.$id.'"', $screen, $type);
            }

            // Totals rows have one cell per column, so hidden columns line up.
            if (preg_match('/<tfoot>(.*?)<\/tfoot>/s', $screen, $foot)) {
                $this->assertStringNotContainsString('colspan', $foot[1], $type);
            }

            // The print view shows every row and column.
            $print = $this->actingAs($this->admin)->get(route('reports.generate', ['type' => $type, 'print' => 1]))->assertOk()->getContent();
            $this->assertStringNotContainsString('data-col-toggle', $print, $type);
            $this->assertStringNotContainsString('data-client-page', $print, $type);
        }

        // Organisation filters are searchable dropdowns.
        $hub = $this->actingAs($this->admin)->get(route('reports.index'))->assertOk()->getContent();
        $this->assertStringContainsString('<select name="division_id" id="rpt-division" data-searchable>', $hub);
        $this->assertStringContainsString('<select name="office_id" id="rpt-office" data-searchable>', $hub);
    }

    public function test_report_without_rows_has_no_column_toggle(): void
    {
        // Remove every task so the overdue report is empty.
        DB::table('task_assignments')->delete();
        DB::table('tasks')->delete();

        $screen = $this->actingAs($this->admin)->get(route('reports.generate', 'overdue-tasks'))->assertOk()->getContent();

        $this->assertStringNotContainsString('data-col-toggle-for="report-overdue-tasks"', $screen);
    }

    public function test_logbook_tabs_and_summary_links_keep_the_rows_per_page(): void
    {
        $html = $this->actingAs($this->admin)
            ->get(route('documents.index', ['classification' => 'Incoming', 'per_page' => 50]))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('href="'.e(route('documents.index', ['classification' => 'Outgoing', 'per_page' => 50])).'"', $html);
        $this->assertStringContainsString('href="'.e(route('documents.index', ['classification' => 'Incoming', 'status' => 'open', 'per_page' => 50])).'"', $html);
        $this->assertStringContainsString('href="'.e(route('documents.index', ['classification' => 'Incoming', 'status' => 'overdue', 'per_page' => 50])).'"', $html);

        // Without a choice the links stay short.
        $plain = $this->actingAs($this->admin)->get(route('documents.index', ['classification' => 'Incoming']))->assertOk()->getContent();
        $this->assertStringContainsString('href="'.e(route('documents.index', ['classification' => 'Outgoing'])).'"', $plain);
    }

    /* ---------------- Calendar, Google Drive, My Work ---------------- */

    public function test_calendar_loads_the_self_hosted_fullcalendar(): void
    {
        $html = $this->actingAs($this->admin)->get(route('calendar.index'))->assertOk()->getContent();

        $this->assertStringContainsString(asset('vendor/fullcalendar/index.global.min.js'), $html);
        $this->assertStringNotContainsString('cdn.jsdelivr.net', $html);
        $this->assertFileExists(public_path('vendor/fullcalendar/index.global.min.js'));
        $this->assertFileExists(public_path('vendor/fullcalendar/LICENSE.md'));
    }

    public function test_google_drive_reconnect_and_folder_creation_ask_first(): void
    {
        $this->actingAs($this->admin)->get(route('google.drive.folders.index'))
            ->assertOk()
            ->assertDontSee('data-confirm-title="Reconnect Google Drive?"', false);

        // Once a Drive account is connected, Reconnect and root-folder creation both ask first.
        GoogleDriveSetting::create([
            'connected_by' => $this->admin->id,
            'google_email' => 'records@example.test',
            'connected_at' => now(),
        ]);

        $html = $this->actingAs($this->admin)->get(route('google.drive.folders.index'))->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, '<h1'));
        $this->assertStringContainsString('data-confirm-title="Reconnect Google Drive?"', $html);
        $this->assertMatchesRegularExpression('/action="'.preg_quote(route('google.drive.folders.root.create'), '/').'" class="inline-form"\s+data-confirm/', $html);
    }

    public function test_my_work_note_links_are_searchable_dropdowns(): void
    {
        // A note on My Work, whose "link to a task / document" fields are being checked.
        PersonalTodo::create(['user_id' => $this->staff->id, 'type' => 'note', 'body' => 'Check figures']);

        $html = $this->actingAs($this->staff)->get(route('my-work.index'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/name="task_id" data-mw-link-field data-searchable>/', $html);
        $this->assertMatchesRegularExpression('/name="document_id" data-mw-link-field data-searchable>/', $html);
    }

    /* ---------------- One heading per page ---------------- */

    public function test_key_pages_have_exactly_one_h1(): void
    {
        $document = $this->register();
        $this->notify(2);

        $adminPages = [
            route('documents.index'),
            route('documents.index', ['classification' => 'Outgoing']),
            route('documents.index', ['classification' => 'Digital']),
            route('documents.show', $document),
            route('reports.index'),
            route('reports.generate', 'pap-accomplishment'),
            route('calendar.index'),
            route('search.index'),
            route('search.index', ['q' => 'Request']),
            route('profile.show'),
            route('my-work.index'),
            route('google.drive.folders.index'),
        ];

        foreach ($adminPages as $url) {
            $html = $this->actingAs($this->admin)->get($url)->assertOk()->getContent();
            $this->assertSame(1, substr_count($html, '<h1'), $url);
        }

        foreach ([route('notifications.index'), route('notifications.index', ['filter' => 'unread']), route('profile.show'), route('calendar.index')] as $url) {
            $html = $this->actingAs($this->staff)->get($url)->assertOk()->getContent();
            $this->assertSame(1, substr_count($html, '<h1'), $url);
        }
    }
}
