<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;

/**
 * Step 11: the office LAN can be offline, so every script, stylesheet and
 * font comes from public/ (public/vendor for third-party files), never a
 * CDN. Font Awesome ships the solid set only.
 *
 * Fixtures: ReportTestCase (users for the signed-in page requests); the
 * other checks scan files under resources/views and public/.
 */
class SelfHostedAssetsTest extends ReportTestCase
{
    /** <script src> / <link href> pointing at another host. */
    private const EXTERNAL_ASSET = '/<(?:script|link)\b[^>]*\b(?:src|href)\s*=\s*["\']?(?:https?:)?\/\//i';

    /**
     * FullCalendar is loaded once from public/vendor with a ?v= cache buster, and no asset tag points at another host.
     */
    public function test_calendar_page_uses_the_self_hosted_fullcalendar_and_no_cdn(): void
    {
        $html = $this->actingAs($this->staff)->get(route('calendar.index'))->assertOk()->getContent();

        $script = asset('vendor/fullcalendar/index.global.min.js');
        $this->assertStringContainsString($script.'?v='.filemtime(public_path('vendor/fullcalendar/index.global.min.js')), $html);
        $this->assertSame(1, substr_count($html, $script), 'FullCalendar is loaded once.');

        foreach (['cdn.jsdelivr.net', 'unpkg.com', 'cdnjs.cloudflare.com', 'fullcalendar.io', 'fonts.googleapis', 'gstatic.com'] as $cdn) {
            $this->assertStringNotContainsString($cdn, $html, $cdn);
        }

        // Every asset tag on the page points at this app.
        preg_match_all('/<(?:script|link)\b[^>]*\b(?:src|href)\s*=\s*"([^"]+)"/i', $html, $matches);
        foreach ($matches[1] as $url) {
            if (preg_match('#^(?:https?:)?//#i', $url)) {
                $this->assertStringStartsWith(rtrim(config('app.url'), '/').'/', $url, "External asset: {$url}");
            }
        }
    }

    public function test_fullcalendar_6_is_vendored_with_its_licence(): void
    {
        $file = public_path('vendor/fullcalendar/index.global.min.js');

        $this->assertFileExists($file);
        $this->assertFileExists(public_path('vendor/fullcalendar/LICENSE.md'));
        $this->assertMatchesRegularExpression('/FullCalendar Standard Bundle v6\./', (string) file_get_contents($file, length: 200));
    }

    /**
     * Scans every Blade view and the PWA files in public/ for script/link tags to another host.
     */
    public function test_no_view_loads_a_script_or_stylesheet_from_another_host(): void
    {
        $offenders = [];

        foreach (File::allFiles(resource_path('views')) as $file) {
            if (preg_match(self::EXTERNAL_ASSET, $file->getContents())) {
                $offenders[] = $file->getRelativePathname();
            }
        }

        foreach (['offline.html', 'sw.js', 'manifest.webmanifest'] as $name) {
            $path = public_path($name);
            if (is_file($path) && preg_match(self::EXTERNAL_ASSET, (string) file_get_contents($path))) {
                $offenders[] = 'public/'.$name;
            }
        }

        $this->assertSame([], $offenders, 'Self-host these under public/vendor instead of a CDN.');
    }

    /**
     * Only the solid set ships, and no view or script still uses a regular or brands icon.
     */
    public function test_font_awesome_regular_and_brands_sets_are_gone(): void
    {
        foreach ([
            'vendor/fontawesome/css/regular.min.css',
            'vendor/fontawesome/webfonts/fa-regular-400.woff2',
            'vendor/fontawesome/css/brands.min.css',
            'vendor/fontawesome/webfonts/fa-brands-400.woff2',
        ] as $removed) {
            $this->assertFileDoesNotExist(public_path($removed));
        }

        // The solid set stays.
        $this->assertFileExists(public_path('vendor/fontawesome/css/solid.min.css'));
        $this->assertFileExists(public_path('vendor/fontawesome/webfonts/fa-solid-900.woff2'));

        $html = $this->actingAs($this->admin)->get(route('dashboard'))->assertOk()->getContent();
        $this->assertStringNotContainsString('regular.min.css', $html);
        $this->assertStringNotContainsString('brands.min.css', $html);

        // Nothing still asks for a regular or brands glyph.
        $offenders = [];
        $sources = array_merge(File::allFiles(resource_path('views')), File::allFiles(public_path('js')));
        foreach ($sources as $file) {
            if (preg_match('/\bfa-(?:regular|brands)\b|class\s*=\s*["\'][^"\']*\b(?:far|fab)\b/', $file->getContents())) {
                $offenders[] = $file->getRelativePathname();
            }
        }

        $this->assertSame([], $offenders);
    }
}
