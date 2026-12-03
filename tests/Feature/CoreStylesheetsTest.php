<?php

namespace Tests\Feature;

use App\Models\PapActivity;
use Illuminate\Support\Facades\File;

/**
 * CSS consolidation: app.css became base.css -> legacy.css -> components.css
 * (same cascade order), the shell rules live in shell.css, and no page links
 * another module's stylesheet any more.
 *
 * Reads the CSS files under public/css directly and renders a few pages
 * with the ReportTestCase users and PAP-T-001 fixtures.
 */
class CoreStylesheetsTest extends ReportTestCase
{
    /** The core stylesheets, in the order every page must link them. */
    private const CORE = ['css/base.css', 'css/legacy.css', 'css/components.css'];

    /**
     * Asserts the page links each core stylesheet (with its ?v= cache
     * buster) in CORE order and never links the old css/app.css.
     */
    private function assertCoreInOrder(string $html): void
    {
        $last = -1;
        foreach (self::CORE as $file) {
            $pos = strpos($html, asset($file).'?v=');
            $this->assertNotFalse($pos, $file);
            $this->assertGreaterThan($last, $pos, $file.' is out of order');
            $last = $pos;
        }
        $this->assertStringNotContainsString('css/app.css', $html);
    }

    public function test_core_files_exist_and_nothing_links_app_css(): void
    {
        foreach (self::CORE as $file) {
            $this->assertFileExists(public_path($file));
        }
        $this->assertFileDoesNotExist(public_path('css/app.css'));

        foreach (File::allFiles(resource_path('views')) as $view) {
            // (welcome.blade.php's Vite entry resources/css/app.css is a different file.)
            $this->assertDoesNotMatchRegularExpression('#(?<!resources/)css/app\.css#', $view->getContents(), $view->getRelativePathname());
        }
    }

    public function test_layout_and_standalone_pages_load_the_core_files_in_order(): void
    {
        $this->assertCoreInOrder($this->actingAs($this->staff)->get(route('dashboard'))->getContent());

        // Guest pages outside the app layout: the login page and the 404 page.
        auth()->logout();
        $this->assertCoreInOrder($this->get(route('login'))->getContent());
        $this->assertCoreInOrder($this->get('/no-such-page-for-css-test')->assertNotFound()->getContent());
    }

    public function test_shell_rules_live_in_shell_css(): void
    {
        $shell = File::get(public_path('css/shell.css'));
        $core = $this->coreCss();

        foreach (['.sidebar {', '.topbar {', '.nav-link {', '.notification-dropdown {', '.main-area {'] as $selector) {
            $this->assertStringContainsString($selector, $shell, $selector);
            $this->assertDoesNotMatchRegularExpression('/^'.preg_quote($selector, '/').'/m', $core, $selector.' is still in the core files');
        }

        // The skip link is also used by the setup wizard, which has no shell.css.
        $this->assertStringContainsString('.skip-link {', File::get(public_path('css/components.css')));
    }

    public function test_core_and_shell_css_only_use_defined_custom_properties(): void
    {
        // Pruning must not leave a rule pointing at a token whose definition
        // was removed (it would silently fall back to the inherited value).
        $css = $this->coreCss()."\n".File::get(public_path('css/shell.css'));
        $css = preg_replace('#/\*.*?\*/#s', '', $css);

        preg_match_all('/(--[a-z0-9-]+)\s*:/i', $css, $defined);
        preg_match_all('/var\(\s*(--[a-z0-9-]+)\s*\)/i', $css, $used); // no fallback given

        $undefined = array_values(array_diff(array_unique($used[1]), $defined[1]));
        $this->assertSame([], $undefined, 'Custom properties used but never defined: '.implode(', ', $undefined));
    }

    // Old class aliases (for example .btn-primary instead of .btn--primary) were removed from the core CSS.
    public function test_unused_button_aliases_are_gone(): void
    {
        $css = preg_replace('#/\*.*?\*/#s', '', $this->coreCss());
        foreach (['.btn-primary', '.btn-secondary', '.btn-danger', '.btn-sm', '.btn-small', '.x-num'] as $alias) {
            $this->assertDoesNotMatchRegularExpression('/'.preg_quote($alias, '/').'(?![\w-])/', $css, $alias);
        }
    }

    public function test_pages_no_longer_borrow_other_modules_stylesheets(): void
    {
        $activity = PapActivity::query()->where('pap_id', $this->papRod->id)->firstOrFail();

        // Page URL => the other module's stylesheet it used to link.
        $pages = [
            route('activities.index') => 'css/reports.css',
            route('activities.show', $activity) => 'css/reports.css',
            route('paps.show', $this->papRod) => 'css/reports.css',
            route('calendar.index') => 'css/activities-ui.css',
            route('notifications.index') => 'css/documents.css',
        ];

        foreach ($pages as $url => $borrowed) {
            $html = $this->actingAs($this->admin)->get($url)->assertOk()->getContent();
            $this->assertStringNotContainsString($borrowed, $html, $url);
        }

        // What they used to borrow is shared now.
        $components = File::get(public_path('css/components.css'));
        foreach (['.rpt-bar {', '.calendar-page {', '.ntf-item {'] as $selector) {
            $this->assertStringContainsString($selector, $components, $selector);
        }
        $this->assertStringNotContainsString('.ntf-', File::get(public_path('css/documents.css')));
        $this->assertStringNotContainsString('.pm-', File::get(public_path('css/reports.css')));
        $this->assertStringContainsString('.pm-audit {', File::get(public_path('css/pap-monitoring.css')));
    }
}
