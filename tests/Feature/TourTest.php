<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * Quick tour: tour_completed_at per account, the tourConfig JSON printed by
 * layouts/app (App\Support\TourSteps via ShellComposer), the complete and
 * reset endpoints, and the entry points (account menu, profile).
 *
 * Fixtures: ReportTestCase.
 */
class TourTest extends ReportTestCase
{
    /**
     * Decodes the tourConfig JSON printed in the page, or null when absent.
     *
     * @return array<string, mixed>|null
     */
    private function tourConfig(string $html): ?array
    {
        if (! preg_match('#<script type="application/json" id="tourConfig">(.*?)</script>#s', $html, $match)) {
            return null;
        }

        return json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * Requests $url as $user, asserts 200 and returns the HTML.
     */
    private function html(User $user, string $url): string
    {
        return $this->actingAs($user)->get($url)->assertOk()->getContent();
    }

    /**
     * Step ids of a tour config, in order.
     *
     * @return array<int, string>
     */
    private function stepIds(array $config): array
    {
        return array_column($config['steps'], 'id');
    }

    public function test_users_table_has_tour_completed_at_cast_to_a_date(): void
    {
        $this->assertTrue(Schema::hasColumn('users', 'tour_completed_at'));

        $this->staff->forceFill(['tour_completed_at' => '2026-11-01 08:00:00'])->save();

        $this->assertInstanceOf(Carbon::class, $this->staff->fresh()->tour_completed_at);
    }

    /**
     * autoStart is true on the home page (dashboard or My Work) until tour_completed_at is set, and with ?tour=1.
     */
    public function test_tour_starts_by_itself_once_on_the_home_page_for_a_new_account(): void
    {
        $config = $this->tourConfig($this->html($this->divisionHead, route('dashboard')));

        $this->assertNotNull($config);
        $this->assertTrue($config['autoStart']);
        $this->assertSame(route('help.tour.complete'), $config['completeUrl']);
        $this->assertSame(route('help.index'), $config['guideUrl']);

        // My Work is a home page too.
        $this->assertTrue($this->tourConfig($this->html($this->staff, route('my-work.index')))['autoStart']);

        // Other pages never start it by themselves.
        $this->assertFalse($this->tourConfig($this->html($this->staff, route('notifications.index')))['autoStart']);

        // Done: no more automatic start, but ?tour=1 still starts it.
        $this->divisionHead->forceFill(['tour_completed_at' => now()])->save();

        $this->assertFalse($this->tourConfig($this->html($this->divisionHead->fresh(), route('dashboard')))['autoStart']);
        $this->assertTrue($this->tourConfig($this->html($this->divisionHead->fresh(), route('dashboard', ['tour' => 1])))['autoStart']);
    }

    /**
     * tour.js and tour.css load with cache busters, and tour.js never uses innerHTML.
     */
    public function test_layout_loads_the_tour_assets_for_signed_in_users(): void
    {
        $html = $this->html($this->staff, route('notifications.index'));

        $this->assertStringContainsString(asset('js/tour.js').'?v=', $html);
        $this->assertStringContainsString(asset('css/tour.css').'?v=', $html);
        $this->assertFileExists(public_path('js/tour.js'));
        $this->assertFileExists(public_path('css/tour.css'));

        // Step text comes from the server and pages: text only, never HTML.
        $this->assertStringNotContainsString('innerHTML', file_get_contents(public_path('js/tour.js')));
    }

    public function test_guests_never_get_a_tour(): void
    {
        $html = $this->get(route('login'))->assertOk()->getContent();

        $this->assertStringNotContainsString('tourConfig', $html);
        $this->assertStringNotContainsString('js/tour.js', $html);
    }

    /**
     * Steps for sidebar entries appear only when the user has that entry.
     */
    public function test_steps_follow_what_the_user_can_see(): void
    {
        $staffHtml = $this->html($this->staff, route('notifications.index'));
        $staffSteps = $this->stepIds($this->tourConfig($staffHtml));

        $this->assertSame('welcome', $staffSteps[0]);
        $this->assertSame('done', end($staffSteps));

        foreach (['nav-my-work', 'search', 'notifications-bell', 'page-header', 'account', 'menu'] as $id) {
            $this->assertContains($id, $staffSteps, $id);
        }

        // Staff: no Overview entry and no Settings.
        $this->assertNotContains('nav-dashboard', $staffSteps);
        $this->assertNotContains('nav-settings', $staffSteps);

        $adminSteps = $this->stepIds($this->tourConfig($this->html($this->admin, route('notifications.index'))));

        $this->assertContains('nav-dashboard', $adminSteps);
        $this->assertContains('nav-settings', $adminSteps);
    }

    /**
     * Each step's data-tour or #id target is on the page for staff, admin and supervisor.
     */
    public function test_every_step_target_exists_on_the_page(): void
    {
        foreach ([$this->staff, $this->admin, $this->supervisor] as $user) {
            $html = $this->html($user, route('notifications.index'));
            $config = $this->tourConfig($html);

            foreach ($config['steps'] as $step) {
                $this->assertContains($step['media'], ['all', 'desktop', 'mobile']);
                $this->assertNotSame('', $step['title']);
                $this->assertNotSame('', $step['text']);

                foreach ($step['targets'] as $selector) {
                    if (preg_match('/data-tour="([^"]+)"/', $selector, $m)) {
                        $this->assertStringContainsString('data-tour="'.$m[1].'"', $html, $selector);
                    } elseif (preg_match('/#([A-Za-z]+)/', $selector, $m)) {
                        $this->assertStringContainsString('id="'.$m[1].'"', $html, $selector);
                    }
                }
            }

            // Phones: one Menu step on the menu button, the per-link steps are desktop only.
            $menu = collect($config['steps'])->firstWhere('id', 'menu');
            $this->assertSame(['#sidebarToggle'], $menu['targets']);
            $this->assertSame('mobile', $menu['media']);
            $this->assertSame('desktop', collect($config['steps'])->firstWhere('id', 'nav-my-work')['media']);
        }
    }

    /**
     * A name containing </script> cannot break out of the JSON script tag.
     */
    public function test_user_names_are_escaped_inside_the_config(): void
    {
        $this->staff->forceFill(['name' => '</script><b>Jamal'])->save();

        $html = $this->html($this->staff->fresh(), route('notifications.index'));

        $this->assertStringNotContainsString('</script><b>', $html);
        $this->assertStringContainsString('Welcome to BROMS, </script><b>Jamal', $this->tourConfig($html)['steps'][0]['title']);
    }

    /**
     * An account whose first name is the system's short name (the demo
     * "BROMS Administrator") is welcomed without repeating the name.
     */
    public function test_welcome_does_not_repeat_the_system_name(): void
    {
        $this->staff->forceFill(['name' => 'BROMS Administrator'])->save();

        $html = $this->html($this->staff->fresh(), route('notifications.index'));

        $this->assertSame('Welcome to BROMS', $this->tourConfig($html)['steps'][0]['title']);
    }

    /**
     * Completing the tour again later keeps the first completion date.
     */
    public function test_complete_tour_saves_the_first_date_only(): void
    {
        $this->actingAs($this->staff)
            ->postJson(route('help.tour.complete'))
            ->assertNoContent();

        $first = $this->staff->fresh()->tour_completed_at;
        $this->assertNotNull($first);

        $this->travel(2)->days();

        $this->actingAs($this->staff->fresh())
            ->postJson(route('help.tour.complete'))
            ->assertNoContent();

        $this->assertTrue($first->equalTo($this->staff->fresh()->tour_completed_at));

        // Only the signed-in account changes.
        $this->assertNull($this->admin->fresh()->tour_completed_at);
    }

    public function test_tour_endpoints_need_a_signed_in_user(): void
    {
        $this->post(route('help.tour.complete'))->assertRedirect(route('login'));
        $this->post(route('help.tour.reset'))->assertRedirect(route('login'));
        $this->get(route('help.tour.complete'))->assertStatus(405);
    }

    public function test_reset_tour_clears_the_date_and_opens_the_dashboard_with_the_tour(): void
    {
        $this->staff->forceFill(['tour_completed_at' => now()])->save();

        $this->actingAs($this->staff->fresh())
            ->post(route('help.tour.reset'))
            ->assertRedirect(route('dashboard', ['tour' => 1]));

        $this->assertNull($this->staff->fresh()->tour_completed_at);
    }

    public function test_account_menu_offers_tour_guide_and_install(): void
    {
        $html = $this->html($this->staff, route('notifications.index'));

        $this->assertMatchesRegularExpression('/<a href="[^"]*" class="user-menu__item" data-tour-start>/', $html);
        $this->assertStringContainsString('Take the tour', $html);
        $this->assertStringContainsString('href="'.route('help.index').'"', $html);
        $this->assertStringContainsString("User's Guide", $html);

        // Hidden until js/pwa.js finds the browser can install.
        $this->assertMatchesRegularExpression('/<li data-pwa-install hidden>\s*<a href="[^"]*#install-the-app"[^>]*data-pwa-install-button>/', $html);
        $this->assertStringContainsString('Install BROMS app', $html);
    }

    public function test_profile_offers_the_tour_again(): void
    {
        $html = $this->html($this->staff, route('profile.show'));

        $this->assertStringContainsString('action="'.route('help.tour.reset').'"', $html);
        $this->assertStringContainsString('Show me the tour again', $html);
    }

    /**
     * Elements with data-tour-step/title/text add page-specific steps.
     */
    public function test_pages_can_add_their_own_steps_with_markup(): void
    {
        // The My Work tab strip adds a step (when it shows more than one tab).
        $html = $this->html($this->staff, route('my-work.tasks'));

        $this->assertMatchesRegularExpression('/data-tour-step\s+data-tour-title="[^"]+"\s+data-tour-text="[^"]+"/', $html);
    }
}
