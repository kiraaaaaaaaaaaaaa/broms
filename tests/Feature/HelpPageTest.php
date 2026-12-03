<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Services\Impersonation;
use App\Support\Navigation;
use Database\Seeders\CalendarPermissionSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * User's Guide (/help, HelpController@index, help/index.blade.php): open to
 * every signed-in user, sections gated like the sidebar, a table of
 * contents that matches the sections, the full Install the app section,
 * and the Wave C sections (dark mode, office calendar entries, the PAP /
 * activity / task pages, act as another user).
 *
 * Fixtures: ReportTestCase.
 */
class HelpPageTest extends ReportTestCase
{
    /**
     * The User's Guide HTML as seen by $user.
     */
    private function guide(User $user): string
    {
        return $this->actingAs($user)->get(route('help.index'))->assertOk()->getContent();
    }

    /**
     * The sidebar items $user gets, keyed by item (paps, tasks, ...), used
     * as the reference for which guide sections must appear.
     *
     * @return array<string, array<string, mixed>>
     */
    private function navItems(User $user): array
    {
        return (new Navigation($user, Request::create('/help')))->items();
    }

    public function test_guests_are_sent_to_sign_in(): void
    {
        $this->get(route('help.index'))->assertRedirect(route('login'));
    }

    public function test_every_role_can_open_the_guide(): void
    {
        foreach ([$this->staff, $this->supervisor, $this->divisionHead, $this->sectorHead, $this->admin] as $user) {
            $html = $this->guide($user);

            $this->assertStringContainsString("User's Guide", $html);
            $this->assertSame(1, substr_count($html, '<h1'), $user->name);
            $this->assertStringContainsString(asset('css/help.css').'?v=', $html);
        }

        $this->assertFileExists(public_path('css/help.css'));
    }

    public function test_table_of_contents_matches_the_sections(): void
    {
        $html = $this->guide($this->admin);

        preg_match('#<nav class="help-toc".*?</nav>#s', $html, $toc);
        $this->assertNotEmpty($toc);

        preg_match_all('/href="#([a-z-]+)"/', $toc[0], $links);
        $this->assertNotEmpty($links[1]);

        foreach ($links[1] as $id) {
            $this->assertMatchesRegularExpression('/<section class="help-section" id="'.$id.'"/', $html, $id);
        }

        preg_match_all('/<section class="help-section" id="([a-z-]+)"/', $html, $sections);
        $this->assertSame($sections[1], $links[1]);
    }

    // Desktop, Android and iOS instructions, the HTTPS requirement, and the live install-status hooks used by js/pwa.js.
    public function test_install_the_app_section_covers_every_device_and_https(): void
    {
        $html = $this->guide($this->staff);

        foreach (['install-the-app', 'install-desktop', 'install-android', 'install-ios', 'install-trouble'] as $id) {
            $this->assertStringContainsString('id="'.$id.'"', $html, $id);
        }

        $this->assertStringContainsString('https://', $html);
        $this->assertStringContainsString('Add to Home Screen', $html);
        $this->assertStringContainsString('data-pwa-status', $html);
        $this->assertMatchesRegularExpression('/<p data-pwa-install hidden>/', $html);
    }

    public function test_review_steps_name_the_real_buttons(): void
    {
        $html = $this->guide($this->admin);
        preg_match('/<section class="help-section" id="reviews".*?<\/section>/s', $html, $reviews);
        $this->assertNotEmpty($reviews);

        // The task page's Next step bar (Step 19): Approve / Return with
        // remarks / Mark as received, each confirmed in a window.
        foreach (['Next step', 'Approve', 'Return with remarks', 'Mark as received', 'Remarks', 'Return to assignee'] as $label) {
            $this->assertStringContainsString($label, $reviews[0], $label);
        }
        $this->assertStringNotContainsString('Submit review', $reviews[0]);
        $this->assertStringNotContainsString('Your action', $reviews[0]);

        // Static help text: not announced on every page load.
        $this->assertStringNotContainsString('<div class="help-callout" role="status">', $html);
    }

    public function test_sections_follow_the_sidebar_rules(): void
    {
        foreach ([$this->staff, $this->supervisor, $this->admin] as $user) {
            $html = $this->guide($user);
            $items = $this->navItems($user);

            foreach (['paps', 'activities', 'tasks', 'calendar', 'documents', 'reports'] as $key) {
                $this->assertSame(
                    isset($items[$key]),
                    str_contains($html, '<section class="help-section" id="'.$key.'"'),
                    "{$user->name}: section {$key}",
                );
            }
        }
    }

    public function test_admin_section_only_for_administrators(): void
    {
        $staffHtml = $this->guide($this->staff);

        $this->assertStringNotContainsString('id="admin"', $staffHtml);
        $this->assertStringNotContainsString(route('users.index'), $staffHtml);

        $adminHtml = $this->guide($this->admin);

        $this->assertStringContainsString('id="admin"', $adminHtml);
        $this->assertStringContainsString('href="'.route('users.index').'"', $adminHtml);
        $this->assertStringContainsString('href="'.route('fiscal-years.index').'"', $adminHtml);
    }

    public function test_guide_offers_the_tour(): void
    {
        $html = $this->guide($this->staff);

        $this->assertMatchesRegularExpression('/<a href="[^"]*" class="btn btn--secondary" data-tour-start>/', $html);
    }

    public function test_guide_explains_task_creation_pap_codes_and_the_general_filter(): void
    {
        $html = $this->guide($this->staff);

        $this->assertStringContainsString('id="tasks-create"', $html);
        foreach (['What kind of task?', 'General task', 'PAP-based task', 'review workflow', 'Create a custom workflow', 'Refresh the list', 'Use this workflow for all future', 'primary assignee', 'General tasks (no PAP)'] as $phrase) {
            $this->assertStringContainsString($phrase, $html, $phrase);
        }

        $this->assertStringContainsString('PAP codes are given automatically', $html);
        $this->assertStringContainsString('Override automatic code', $html);
    }

    public function test_guide_explains_system_mode_setup_and_numbering_to_system_managers_only(): void
    {
        $admin = $this->guide($this->admin);

        foreach (['admin-system-mode', 'admin-setup', 'admin-numbering'] as $id) {
            $this->assertStringContainsString('id="'.$id.'"', $admin, $id);
        }
        foreach (['Demo mode', 'Switch to Production', 'RESET', 'Sectors', 'Divisions', 'Fiscal year', 'new records only'] as $phrase) {
            $this->assertStringContainsString($phrase, $admin, $phrase);
        }

        $this->assertStringNotContainsString('id="admin-system-mode"', $this->guide($this->staff));
    }

    // js/pwa.js swaps the button label on insecure (non-HTTPS) pages and on iOS, where the browser cannot prompt.
    public function test_install_button_label_is_honest_where_installing_is_impossible(): void
    {
        $html = $this->guide($this->staff);

        $this->assertMatchesRegularExpression('/<span data-pwa-install-label\s+data-pwa-label-insecure="Why can&#039;t I install\?"\s+data-pwa-label-ios="[^"]+">Install BROMS now<\/span>/', $html);

        $js = file_get_contents(public_path('js/pwa.js'));
        $this->assertStringContainsString('data-pwa-label-insecure', $js);
        $this->assertStringContainsString('data-pwa-label-ios', $js);
    }

    /** The HTML of one top-level guide section, or '' when it is not there. */
    private function section(string $html, string $id): string
    {
        preg_match('/<section class="help-section" id="'.$id.'".*?<\/section>/s', $html, $match);

        return $match[0] ?? '';
    }

    public function test_dark_mode_section_is_for_everyone(): void
    {
        foreach ([$this->staff, $this->admin] as $user) {
            $html = $this->guide($user);
            $darkMode = $this->section($html, 'dark-mode');

            $this->assertNotSame('', $darkMode, $user->name);
            $this->assertStringContainsString('<li><a href="#dark-mode">Dark mode</a></li>', $html, $user->name);

            foreach (['Dark mode', 'Appearance', 'Light', 'Dark', 'Save theme', 'your account', 'light look'] as $phrase) {
                $this->assertStringContainsString($phrase, $darkMode, $phrase);
            }
        }
    }

    public function test_detail_pages_section_explains_tabs_next_step_and_review_progress(): void
    {
        $detail = $this->section($this->guide($this->staff), 'detail-pages');
        $this->assertNotSame('', $detail);

        foreach (['detail-pages-tabs', 'detail-pages-next-step', 'detail-pages-review'] as $id) {
            $this->assertStringContainsString('id="'.$id.'"', $detail, $id);
        }

        // Tab names, Next step buttons and the stepper states as the pages
        // show them (paps/show, activities/show, tasks/show, TaskReviewSteps).
        foreach ([
            'PAP information', 'Linked documents', 'Timeline', 'Concept Note',
            'Overview', 'Files &amp; documents', 'Comments', 'History',
            'Next step', 'Start task', 'Forward for review', 'Approve', 'Return with remarks', 'Mark as received', 'Reassign', 'More actions',
            'Print summary', 'Done', 'Current step', 'Returned for revision', 'Not reached yet',
        ] as $phrase) {
            $this->assertStringContainsString($phrase, $detail, $phrase);
        }
    }

    public function test_calendar_section_shows_office_entries_to_everyone_and_management_to_managers(): void
    {
        $staffCalendar = $this->section($this->guide($this->staff), 'calendar');
        $this->assertStringContainsString('id="calendar-office"', $staffCalendar);
        $this->assertStringContainsString('Office events', $staffCalendar);
        $this->assertStringNotContainsString('id="calendar-manage"', $staffCalendar);
        $this->assertStringNotContainsString('Add calendar entry', $staffCalendar);

        $adminCalendar = $this->section($this->guide($this->admin), 'calendar');
        $this->assertStringContainsString('id="calendar-manage"', $adminCalendar);
        foreach (['Add calendar entry', 'Kind of entry', 'All day', 'Everyone', 'One sector', 'One division', 'drag', 'Edit', 'Delete', 'Office calendar'] as $phrase) {
            $this->assertStringContainsString($phrase, $adminCalendar, $phrase);
        }

        // Any role given calendar.manage gets the how-to, not only admins.
        $this->seed(CalendarPermissionSeeder::class);
        DB::table('permission_role')->insertOrIgnore([
            'role_id' => Role::where('name', 'Staff')->value('id'),
            'permission_id' => DB::table('permissions')->where('name', 'calendar.manage')->value('id'),
        ]);

        $this->assertStringContainsString('id="calendar-manage"', $this->section($this->guide($this->staff->fresh()), 'calendar'));
    }

    public function test_act_as_section_only_for_people_who_may_act_as_others(): void
    {
        $adminHtml = $this->guide($this->admin);
        $actAs = $this->section($adminHtml, 'act-as');

        $this->assertNotSame('', $actAs);
        $this->assertStringContainsString('<li><a href="#act-as">Act as another user</a></li>', $adminHtml);
        foreach (['act-as-start', 'act-as-rules', 'act-as-banner', 'act-as-log'] as $id) {
            $this->assertStringContainsString('id="'.$id.'"', $actAs, $id);
        }
        foreach (['Act as…', 'Role', 'Person', 'Reason', 'cannot act as an administrator', 'You are acting as', 'Return to my account', 'Sign out', 'Act-as history', 'acting as'] as $phrase) {
            $this->assertStringContainsString($phrase, $actAs, $phrase);
        }
        $this->assertStringContainsString(Impersonation::IDLE_MINUTES.' minutes', $actAs);

        foreach ([$this->staff, $this->supervisor, $this->divisionHead, $this->sectorHead] as $user) {
            $html = $this->guide($user);

            $this->assertStringNotContainsString('id="act-as"', $html, $user->name);
            $this->assertStringNotContainsString('href="#act-as"', $html, $user->name);
        }
    }

    // The FAQ entry on "acting as" in histories is shown to every user, not only to those who can act as others.
    public function test_everyone_can_read_what_acting_as_means_in_a_history(): void
    {
        $html = $this->guide($this->staff);

        $this->assertStringContainsString('id="faq-acting-as"', $html);
        $this->assertStringContainsString('acting as', $this->section($html, 'faq'));
    }
}
