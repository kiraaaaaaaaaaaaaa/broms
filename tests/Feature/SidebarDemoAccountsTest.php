<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoUserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Sidebar by role on the real demo data (plan Step 16): signed in as each
 * demo account (DatabaseSeeder in Demo mode), every sidebar entry, My Work
 * tab and user-menu link opens without a 403/500, Settings is listed for
 * the administrator only, and the sidebar matches SidebarRoleMatrixTest.
 *
 * Fixtures: the full DatabaseSeeder with demo data forced on.
 */
class SidebarDemoAccountsTest extends TestCase
{
    use RefreshDatabase;

    // Sidebar labels per section, in display order.
    private const HOME = ['Overview', 'My Work', 'Notifications'];

    private const WORK = ['Programs & projects (PAPs)', 'Activities', 'All tasks', 'Calendar', 'Documents'];

    private const SETTINGS = [
        'Fiscal years', 'Offices & divisions', 'Programs', 'Fund sources', 'Task types', 'Review workflows', 'Office calendar',
        'Users', 'Roles & permissions', 'Act-as history', 'Google Drive',
        'System mode',
    ];

    /**
     * Extracts links from $html with $pattern (group 1: href, group 2:
     * label), decoding entities and dropping any #fragment from the URL.
     *
     * @return array<int, array{label: string, url: string}>
     */
    private function links(string $html, string $pattern): array
    {
        preg_match_all($pattern, $html, $matches, PREG_SET_ORDER);

        return array_map(fn (array $m): array => [
            'label' => html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5),
            'url' => strtok(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5), '#'),
        ], $matches);
    }

    /**
     * Covers every DemoUserSeeder account; each sidebar, My Work tab and user-menu link must return 200.
     */
    public function test_every_demo_account_sees_only_links_it_can_open(): void
    {
        // Pin demo data on, whatever SEED_DEMO_DATA the machine's .env sets.
        config(['bro360.seed_demo_data' => 'true']);
        $this->seed(DatabaseSeeder::class);

        $manager = [...self::HOME, ...self::WORK, 'Reports'];
        $expected = [
            'admin@broms.test' => [...$manager, ...self::SETTINGS],
            'sector.head@broms.test' => $manager,
            'division.head@broms.test' => $manager,
            'supervisor@broms.test' => $manager,
            'staff@broms.test' => ['My Work', 'Notifications', ...self::WORK],
            'staff2@broms.test' => ['My Work', 'Notifications', ...self::WORK],
            'reviewer@broms.test' => [...self::HOME, ...self::WORK],
        ];

        $this->assertEqualsCanonicalizing(DemoUserSeeder::emails(), array_keys($expected));

        foreach ($expected as $email => $labels) {
            $user = User::where('email', $email)->firstOrFail();

            $html = $this->actingAs($user)->get(route($user->homeRoute()))->assertOk()->getContent();

            $aside = substr($html, strpos($html, '<aside class="sidebar"'));
            $aside = substr($aside, 0, strpos($aside, '</aside>'));

            $sidebar = $this->links($aside, '/<a href="([^"]+)" class="nav-link[^"]*"[^>]*>.*?<span class="nav-text">([^<]+)<\/span>/s');
            $this->assertSame($labels, array_column($sidebar, 'label'), "Sidebar for {$email}");

            $myWork = $this->actingAs($user)->get(route('my-work.index'))->assertOk()->getContent();
            $tabs = preg_match('/<nav class="mw-hub-tabs".*?<\/nav>/s', $myWork, $nav)
                ? $this->links($nav[0], '/<a href="([^"]+)"[^>]*class="mw-hub-tab[^"]*".*?<span>([^<]+)<\/span>/s')
                : [];

            preg_match('/<div class="user-menu__panel".*?<\/ul>/s', $html, $menu);
            $userMenu = $this->links($menu[0] ?? '', '/<a href="([^"]+)" class="user-menu__item"[^>]*>.*?<span>([^<]+)<\/span>/s');
            $this->assertNotEmpty($userMenu, $email);

            foreach ([...$sidebar, ...$tabs, ...$userMenu] as $link) {
                $status = $this->actingAs($user)->get($link['url'])->getStatusCode();

                $this->assertSame(200, $status, "{$email}: \"{$link['label']}\" ({$link['url']}) returned HTTP {$status}.");
            }
        }
    }
}
